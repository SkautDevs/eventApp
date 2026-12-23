/**
 * The second step of the device card on Domů and Profil (templates/_device.twig): shown once
 * the browser has said it is not subscribed, with its button and status line; the subscribe
 * call and its toast; its done line once subscribed; and the re-sync of a subscription whose
 * paired participant changed. The card around it is www/js/shell/install.js's, which hears
 * from here what the step shows (emitPushState()). It still listens for DOMContentLoaded
 * itself: PushToggleTest dispatches that event again to restart it with its fakes in place.
 */

import {emitPushState, onInstallAccepted, onScreenMorphed, onScreenShown} from '../events.js';
import {showToast} from '../shell/toast.js';
import {keepFocus} from '../ui/focus.js';

/** The bytes of a URL-safe base64 string without padding: the VAPID public key's form. */
export function urlB64ToUint8Array(value) {
	const padding = '='.repeat((4 - (value.length % 4)) % 4);
	const base64 = (value + padding).replace(/-/g, '+').replace(/_/g, '/');
	const rawData = atob(base64);
	return Uint8Array.from([...rawData].map(c => c.charCodeAt(0)));
}

/** What a failed subscribe answer (its status and its JSON body, {} when none) proves. */
export function classifyFailure(status, body) {
	return {
		// 502 subscription-rejected: the push service disowned it and the server dropped
		// the row. Nothing else — no network, a 500 — proves anything about it.
		rejected: status === 502 && body.error === 'subscription-rejected',
		// 429 too-many: the address has subscribed a lot just now (a camp behind one NAT);
		// 400 invalid-key: the browser's keys are unusable and a fresh subscription is needed
		tooMany: status === 429,
		invalidKey: status === 400 && body.error === 'invalid-key',
	};
}

const meta = name => (document.querySelector('meta[name="' + name + '"]') || {}).content || '';

// The server takes the paired participant's id from the session, so re-sending the same
// subscription is how it learns about a login or logout (push-identity carries the id). The key remembers what it last heard, per event,
// so this is one POST per change rather than one per page.
const identityKey = () => 'pushIdentity:' + meta('event-base');

// Every line the opt-in can show, in one place.
const TEXT = {
	toast: 'Notifikace zapnuté, jupí!',
	toastWelcome: 'Právě ti přišla uvítací notifikace.',
	off: 'Notifikace jsou vypnuté.',
	denied: 'Notifikace máš v prohlížeči zakázané. Povol je v nastavení stránky a zkus to znovu.',
	enableFailed: 'Notifikace se nepodařilo zapnout. Zkontroluj připojení a zkus to znovu.',
	tooMany: 'Teď si notifikace zapíná moc lidí najednou, zkus to za chvíli.',
	invalidKey: 'Prohlížeč poslal neplatné údaje, zkus notifikace zapnout znovu.',
	preparing: 'Připravuji…',
	ios: 'Na iPhonu zapneš notifikace, až si aplikaci přidáš na plochu.',
};

const supported = () => 'serviceWorker' in navigator && 'PushManager' in window;

// Safari on iOS has PushManager only inside an app added to the home screen. iPadOS
// reports itself as a Mac; the touch points give it away.
const isIos = () => /iPhone|iPad|iPod/.test(navigator.userAgent) || (navigator.platform === 'MacIntel' && navigator.maxTouchPoints > 1);

/**
 * What step two shows: the open step (`card`), its button, its status line (null: none) and
 * its done line (`on`). iOS outside an installed app has no push at all and is told to save
 * the app first, whatever is known. Elsewhere the step waits until the browser has said
 * whether it is subscribed (known), so a subscribed reader never sees it flash; once
 * subscribed only the done line is left, since notifications are turned off only in the
 * browser's own settings.
 */
export function cardState({supported, ios, known, subscribed, status}) {
	if (!supported && ios) {
		return {card: true, button: false, status: TEXT.ios, on: false};
	}
	if (!supported || !known) {
		return {card: false, button: false, status: null, on: false};
	}
	if (subscribed) {
		return {card: false, button: false, status: null, on: true};
	}
	return {card: true, button: true, status, on: false};
}

// The step is drawn from these three by render(), so a screen the loader shows — or
// morphs back to the server's markup — later is simply drawn again. known turns true
// once detectSubscription() has answered, whatever it found.
let subscribed = false;
let status = null;
let known = false;
// a subscribe flow is on its way, a tapped one or the one after an accepted install
let enabling = false;

const stepState = () => cardState({supported: supported(), ios: isIos(), known, subscribed, status});

const render = () => {
	const state = stepState();
	document.querySelectorAll('[data-push-step]').forEach(el => {
		el.hidden = !state.card;
	});
	document.querySelectorAll('.push-enable').forEach(el => {
		el.hidden = !state.button;
	});
	document.querySelectorAll('.push-status').forEach(el => {
		// shown before it is filled, so a screen reader hears the change in the live region
		el.hidden = state.status === null;
		if (state.status !== null && el.textContent !== state.status) {
			el.textContent = state.status;
		}
	});
	document.querySelectorAll('[data-push-on]').forEach(el => {
		el.hidden = !state.on;
	});
	// without push there is nothing to wait for
	emitPushState({known: known || !supported(), open: state.card, done: state.on});
};

const setBusy = busy =>
	document.querySelectorAll('[data-push-toggle]').forEach(el => {
		el.disabled = busy;
	});

const sendSubscription = async subscription => {
	const response = await fetch(meta('event-base') + 'push/subscribe', {
		method: 'POST',
		headers: {'Content-Type': 'application/json'},
		// the session cookie is what binds the subscription to the paired participant
		credentials: 'same-origin',
		body: JSON.stringify(subscription.toJSON()),
	});
	const result = await response.json().catch(() => ({}));
	if (!response.ok || result.saved !== true) {
		throw Object.assign(new Error('push subscribe failed'), classifyFailure(response.status, result));
	}
	try {
		localStorage.setItem(identityKey(), meta('push-identity'));
	} catch (_e) {
		// private mode: the next page simply sends it again
	}
	return result;
};

/** The browser subscribes only through an active worker; on a first visit it may still be installing. */
const READY_TIMEOUT = 10000;
const workerReady = () => {
	let timer = null;
	return Promise.race([
		navigator.serviceWorker.ready,
		new Promise((_resolve, reject) => {
			timer = setTimeout(() => reject(new Error('the worker did not become active')), READY_TIMEOUT);
		}),
	]).finally(() => clearTimeout(timer));
};

/**
 * `tapped` is false when the question follows an accepted install rather than the button. One
 * flow at a time: a second one beside it (an install accepted while a tapped one waits for the
 * network) would share its subscription, and drop it if its own POST failed.
 */
const enablePush = async (tapped = true) => {
	if (enabling) {
		return;
	}
	enabling = true;
	// the tapped button loses the focus when it is disabled, and goes when the step is done
	const button = document.activeElement && document.activeElement.matches('[data-push-toggle]') ? document.activeElement : null;
	setBusy(true);
	try {
		const permission = await Notification.requestPermission();
		if (permission !== 'granted') {
			// "default" without a tap: the browser asked nothing, or the reader closed the question.
			// Nothing is forbidden then, and the step stays as it was, with its button.
			status = tapped || permission === 'denied' ? TEXT.denied : null;
			return;
		}
		let subscription = null;
		try {
			await navigator.serviceWorker.register('sw.js', {scope: meta('event-base')});
			status = TEXT.preparing;
			render();
			const registration = await workerReady();
			subscription = await registration.pushManager.subscribe({
				userVisibleOnly: true,
				applicationServerKey: urlB64ToUint8Array(meta('vapid-public-key')),
			});
			const result = await sendSubscription(subscription);
			subscribed = true;
			status = null;
			// welcome false: saved, but the welcome did not get through — say only what is true
			showToast(TEXT.toast, result.welcome === true ? TEXT.toastWelcome : undefined);
		} catch (e) {
			if (e.tooMany === true) {
				// The browser's subscription is fine and is kept: the next page re-sends it
				// (nothing was remembered as sent), and so does the next tap.
				status = TEXT.tooMany;
				return;
			}
			// Half a subscription is worse than none: the next page would believe it is on.
			// Dropping it here makes the next tap start over, welcome included.
			if (subscription) {
				await subscription.unsubscribe().catch(() => {});
			}
			status = e.invalidKey === true ? TEXT.invalidKey : TEXT.enableFailed;
		}
	} finally {
		enabling = false;
		setBusy(false);
		render();
		keepFocus(button);
	}
};

/** Only a browser that granted the permission can hold a subscription: any other is known at once not to be subscribed. */
const mayBeSubscribed = () => supported() && typeof Notification !== 'undefined' && Notification.permission === 'granted';

// Whether this browser is already subscribed. Whatever it finds — or if it fails — the
// step is known afterwards: open when not subscribed, the done line when subscribed.
const detectSubscription = async () => {
	try {
		if (!mayBeSubscribed()) {
			return;
		}
		const registration = await navigator.serviceWorker.getRegistration(meta('event-base'));
		if (registration && (await registration.pushManager.getSubscription())) {
			subscribed = true;
			status = null;
		}
	} finally {
		known = true;
		render();
	}
};

const syncIdentity = async () => {
	if (!supported() || !meta('vapid-public-key')) {
		return;
	}
	let last = null;
	try {
		last = localStorage.getItem(identityKey());
	} catch (_e) {
		// unreadable: treat as unknown and send
	}
	if (last === meta('push-identity')) {
		return;
	}
	const registration = await navigator.serviceWorker.getRegistration(meta('event-base'));
	const subscription = registration && (await registration.pushManager.getSubscription());
	if (!subscription) {
		return;
	}
	try {
		await sendSubscription(subscription);
	} catch (e) {
		// Only the push service's refusal proves the subscription dead; a network error
		// or a 500 proves nothing, and dropping a working one over it would be worse.
		if (e.rejected === true) {
			await subscription.unsubscribe().catch(() => {});
			try {
				localStorage.removeItem(identityKey());
			} catch (_e) {
				// private mode: nothing was stored
			}
			subscribed = false;
			status = TEXT.off;
			render();
		}
	}
};

// The button has no inline handler (the CSP allows no inline script): it is bound
// here, on the first document and on every screen the loader shows or morphs later. The
// WeakSet keeps a button that is shown twice from getting two listeners.
const boundToggles = new WeakSet();
const bindPushToggles = scope => {
	(scope && scope.querySelectorAll ? scope : document).querySelectorAll('[data-push-toggle]').forEach(button => {
		if (boundToggles.has(button)) {
			return;
		}
		boundToggles.add(button);
		button.addEventListener('click', () => {
			if (!subscribed) {
				enablePush();
			}
		});
	});
};

document.addEventListener('DOMContentLoaded', () => {
	bindPushToggles(document);
	// a start (or PushToggleTest's restart) begins unknown where the browser may be subscribed:
	// the card waits for the answer. Anywhere else it is drawn whole at once.
	known = !mayBeSubscribed();
	render();
	// the browser is asked first, since the card waits for its answer and a re-sync can take as
	// long as a weak signal lets it. A re-sync that finds the subscription dead lets go of it
	// and opens the step again. A flow tapped in the meantime sends the subscription itself.
	detectSubscription()
		.then(() => (subscribed && !enabling ? syncIdentity() : null))
		.catch(() => {});
});
// an accepted install goes straight on to the question, where the step still offers it
onInstallAccepted(() => {
	if (stepState().button) {
		enablePush(false);
	}
});
// the morph writes the server's hidden back; render() puts the state back
onScreenShown(target => {
	bindPushToggles(target);
	render();
});
onScreenMorphed(target => {
	bindPushToggles(target);
	render();
});
