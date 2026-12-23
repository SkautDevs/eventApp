/**
 * The device card, on Domů and Profil (templates/_device.twig): the card itself and its first
 * step, saving the app. www/js/push/index.js draws the second step and says what it shows
 * (onPushState()). Everything is rendered hidden, and the card is shown in one go once both
 * steps are known; it goes when both are finished (deviceCardState()), and when neither has
 * anything to show on this device.
 *
 * Step one is finished in an installed app, and in the tab the app was just installed from.
 * Before that one case decides which paragraph shows (installCase(), first match wins):
 *
 *  - a kept offer: Chrome's own (beforeinstallprompt, once the worker is in), shown only from
 *    the button, since its prompt needs a tap; it wins over every step by hand, so an offer
 *    that arrives late replaces the Android paragraph;
 *  - an in-app browser (Facebook, Instagram, Messenger, Line, LinkedIn) on a phone or tablet,
 *    which cannot install at all: open the page in the browser;
 *  - iOS, which has no offer: Sdílet, then Přidat na plochu;
 *  - Android without an offer: the browser's own menu;
 *  - anything else (a computer): nothing, and the step is left out.
 *
 * An accepted offer finishes the step and goes on to the notifications question
 * (emitInstallAccepted()). A declined one leaves the step out until the next document.
 */

import {emitInstallAccepted, onPushState, onScreenFreshness, onScreenMorphed, onScreenShown} from '../events.js';
import {keepFocus} from '../ui/focus.js';

let deferredPrompt = null;
/** the kept offer's dialog is open: the step stays as it is under it */
let asking = false;
/** the offer was answered: it can be shown only once */
let done = false;
/** installed from this very document, whose display mode stays the tab's */
let installed = false;
/** what step two shows: nothing is known before www/js/push/index.js has said it */
let push = {known: false, open: false, done: false};

/** Whether the page runs as the installed app: iOS's own flag, or the display mode elsewhere. */
export function standalone(nav = navigator, media = window.matchMedia ? query => window.matchMedia(query) : null) {
	return nav.standalone === true || !!(media && media('(display-mode: standalone)').matches);
}

/** iPadOS reports itself as a Mac; the touch points give it away (as in push/index.js). */
export function ios(nav = navigator) {
	return /iPhone|iPad|iPod/.test(nav.userAgent) || (nav.platform === 'MacIntel' && nav.maxTouchPoints > 1);
}

export function android(nav = navigator) {
	return /Android/.test(nav.userAgent);
}

/** The in-app browsers of the social apps, by the markers they add to the user agent. */
export function inApp(nav = navigator) {
	return /FBAN|FBAV|FB_IAB|Instagram|Messenger|Line\/|LinkedInApp/.test(nav.userAgent);
}

/** A phone or a tablet: an in-app marker counts only there. */
export function mobile(nav = navigator) {
	return ios(nav) || /Android|Mobi/.test(nav.userAgent);
}

/** Which paragraph the card shows: 'offer', 'inApp', 'ios' or 'android', or 'none' (the card hidden). */
export function installCase({standalone, offer, ios, android, inApp, mobile}) {
	if (standalone) {
		return 'none';
	}
	if (offer) {
		return 'offer';
	}
	if (inApp && mobile) {
		return 'inApp';
	}
	if (ios) {
		return 'ios';
	}
	if (android) {
		return 'android';
	}
	return 'none';
}

/** What is finished, and whether the whole card is: only an installed app that is subscribed has nothing left to do. */
export function deviceCardState({standalone, subscribed}) {
	return {hidden: standalone && subscribed, installed: standalone, subscribed};
}

const show = (root, selector, shown) => {
	root.querySelectorAll(selector).forEach(el => {
		el.hidden = !shown;
	});
};

function drawDevice() {
	const focused = document.activeElement && document.activeElement.closest('[data-device-card]') ? document.activeElement : null;
	const inInstalled = installed || standalone();
	const choice = done
		? 'none'
		: installCase({
				standalone: inInstalled,
				offer: asking || deferredPrompt !== null,
				ios: ios(),
				android: android(),
				inApp: inApp(),
				mobile: mobile(),
			});
	document.querySelectorAll('[data-device-card]').forEach(card => {
		// an event without push has no second step, and a browser without push cannot take it
		const asks = card.querySelector('[data-push-step]') !== null;
		const state = deviceCardState({standalone: inInstalled, subscribed: !asks || !push.open});
		const something = inInstalled || choice !== 'none' || (asks && (push.open || push.done));
		show(card, '[data-install-step]', choice !== 'none');
		show(card, '[data-install-done]', state.installed);
		card.querySelectorAll('[data-install]').forEach(el => {
			el.hidden = el.dataset.install !== choice;
		});
		card.hidden = state.hidden || !something || (asks && !push.known);
	});
	if (focused && focused.getClientRects().length === 0) {
		keepFocus(focused);
	}
}

/**
 * The app was installed from this page: step one is its done line, which is also said in the
 * document's live region. The line itself is only unhidden, and the card may go with it.
 */
function finishInstall() {
	const news = !installed;
	installed = true;
	drawDevice();
	const live = document.querySelector('[data-screen-live]');
	const line = document.querySelector('[data-install-done]');
	if (news && live && line) {
		live.textContent = line.textContent;
	}
}

async function takeOffer() {
	const offer = deferredPrompt;
	deferredPrompt = null;
	asking = true;
	let accepted = false;
	try {
		await offer.prompt();
		accepted = (await offer.userChoice).outcome === 'accepted';
	} catch (_e) {
		// the browser would not show it: the same as declined
	}
	asking = false;
	done = true;
	if (accepted) {
		finishInstall();
		emitInstallAccepted();
	} else {
		drawDevice();
	}
}

window.addEventListener('beforeinstallprompt', event => {
	event.preventDefault();
	deferredPrompt = event;
	drawDevice();
});
window.addEventListener('appinstalled', () => {
	deferredPrompt = null;
	finishInstall();
});
document.addEventListener('click', event => {
	const button = event.target.closest ? event.target.closest('.install-btn') : null;
	// a kept offer can be shown once: a second tap finds none
	if (button && deferredPrompt !== null) {
		takeOffer();
	}
});

onPushState(state => {
	push = state;
	drawDevice();
});
// a screen inserted or morphed carries the server's hidden card again
document.addEventListener('DOMContentLoaded', drawDevice);
onScreenShown(drawDevice);
onScreenMorphed(drawDevice);
onScreenFreshness(drawDevice);
