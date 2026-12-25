/**
 * Writes replace their history entry. A form carrying data-write (the register,
 * unregister and swap in a programme's sheet, Profil's pairing start and logout) is sent here with
 * `X-Write: 1`; the server answers `{"next": "<address>"}` (App\Http\WriteResponse) where a
 * plain form would get a redirect, and the page lands there with location.replace(): Back
 * then goes to what was under the entry the write was sent from, never to a page from
 * before the write. The worker still sees the POST and purges its stored pages first.
 *
 * A register, unregister or swap is answered `{"next", "ok"}` and lands nowhere: with `ok` the
 * footer switches to the form that undoes it at once, without it the same form comes back
 * fresh, and either way the loader refreshes every screen in place (refreshAll()), the
 * sheet staying open and the toast arriving with the refreshed screen. Only a refresh that
 * fails, or a page without the loader, lands on `next` as any other write does.
 *
 * Without JavaScript, or without fetch, the form posts as it always did. The button is
 * disabled and marked busy while the write is on its way, so a double tap sends it once. Any
 * other answer (a 403 refusal page, a 5xx) is sent again as the plain form, so the reader sees the
 * server's own page, except for a form with data-write-once (the login by an address from
 * KissJ, whose token works once): that one is never sent again, and the page lands on the
 * address the attribute names, with LOGIN_FAILED, which shell/toast.js turns into the line
 * that the login failed. The same form stays where it is, with the offline toast, when the
 * worker knew the phone to be offline and did not even try (`sent: false`): its page is
 * stored nowhere and its token still works. A fetch that rejects (no worker and no network) changed nothing, so
 * the button comes back with the offline toast.
 *
 * Event order: shell/confirm.js stops a data-confirm button's first tap at click, so only
 * the confirming tap reaches submit, and the Program root's own submit listener (the
 * `pohled` field, programs/deeplink.js) runs before this one on the document.
 */

import {refreshAll} from '../loader/loader.js';
import {LOGIN_FAILED, removeToasts, showOfflineToast} from './toast.js';

/** A programme sheet's hash, as programs/maths.js's hashTarget() reads it. */
const PROGRAMME_HASH = /^#section-\d+-program-\d+$/;

/** The register, unregister and swap routes (program-register, program-unregister, program-swap). */
const PROGRAMME_WRITE = /\/programy\/\d+\/(prihlasit|odhlasit|vymenit)$/;

/** The answer's `next` resolved against `base`, when it is a string on `origin`; else null. */
export function nextOf(body, origin, base) {
	if (!body || typeof body.next !== 'string') {
		return null;
	}
	let url;
	try {
		url = new URL(body.next, base);
	} catch {
		return null;
	}

	return url.origin === origin ? url.href : null;
}

/** Whether `next` has a hash and is `current` apart from both hashes: location.replace() would not load it. */
export function sameDocument(next, current) {
	const to = new URL(next);
	const from = new URL(current);
	if (to.hash === '') {
		return false;
	}
	to.hash = '';
	from.hash = '';

	return to.href === from.href;
}

/**
 * The state the reloaded entry keeps. A `next` naming a programme lands on the sheet's own
 * entry, which keeps its pgOverlay: the sheet reopens on it without another push. Any
 * other `next` (#offline, a plain address) shows no sheet, so the entry stops being one.
 */
export function reloadState(next, state) {
	if (!state || PROGRAMME_HASH.test(new URL(next).hash)) {
		return state;
	}

	const kept = {};
	for (const key of Object.keys(state)) {
		if (key !== 'pgOverlay') {
			kept[key] = state[key];
		}
	}

	return kept;
}

/**
 * Lands on `next` in place of the current entry. A hash-only difference is a fragment
 * navigation for location.replace(), which would leave the stale page up: that one is
 * written onto the entry and reloaded.
 */
export function follow(next) {
	if (sameDocument(next, location.href)) {
		history.replaceState(reloadState(next, history.state), '', next);
		location.reload();

		return;
	}
	location.replace(next);
}

/** Whether `form` is a register, an unregister or a swap in a programme's sheet. */
export function isProgrammeWrite(form) {
	return PROGRAMME_WRITE.test(new URL(form.action, location.href).pathname);
}

/** Whether `form` takes its programme (a register, a swap) rather than leaves it. */
function takes(form) {
	return !/\/odhlasit$/.test(form.getAttribute('action'));
}

/**
 * Puts the other footer form of `template` (the sheet's `template[data-pg-sheet-forms]`, which
 * templates/_sheet_form.twig renders, as it renders every footer) in place of `form`, an
 * unregister for a register or a swap (whose line and ids go with it) and a register for an
 * unregister, an open programme's `add` and `remove` likewise, posting to its verb of the same programme. Returns the form now in place; the refresh's morph, which matches it by its
 * data-key, then finds it as the server has it.
 */
export function switchForm(form, template) {
	return placeForm(form, template, !takes(form));
}

/**
 * Puts a fresh copy of the same footer form from `template` in place of `form`, without what a
 * tap left on it. A swap's ids and line are the programme's own, so the template has none: it
 * stays, and its button, which asks no question, is only enabled again.
 */
export function renewForm(form, template) {
	if (/\/vymenit$/.test(form.getAttribute('action'))) {
		setButtons(form, false);

		return form;
	}

	return placeForm(form, template, takes(form));
}

function placeForm(form, template, register) {
	const [take, leave] = /^(add|remove)$/.test(form.getAttribute('data-key')) ? ['add', 'remove'] : ['register', 'unregister'];
	const fresh = document.importNode(template.content.querySelector('form[data-key="' + (register ? take : leave) + '"]'), true);
	fresh.setAttribute('action', form.getAttribute('action').replace(/\/(prihlasit|odhlasit|vymenit)$/, register ? '/prihlasit' : '/odhlasit'));
	form.replaceWith(fresh);

	return fresh;
}

/**
 * The answer to a register, unregister or swap, in place. `ok`: the footer switches to the
 * other form and the programme's cards take or lose the registered look at once (the ones a
 * swap gave up lose it with the refresh); otherwise the same form comes back, without the
 * flag of a confirmed unregister. Either way
 * the button stays disabled, without the busy ring and marked data-write-pending, until the
 * refresh is in: a tap before it would meet the morph (a question asked and then wiped while
 * its flag stays, a write sent from a form the morph replaces). The refresh fetches the
 * screen the write was sent from as its landing, which brings the toast; the toasts on show
 * go first, so the new one is armed for its own 6 s. The focus, lost when the busy button was
 * disabled, goes to the sheet's card and then to the button.
 */
function answerInPlace(form, ok) {
	const screen = form.closest('[data-screen]');
	const root = form.closest('[data-pg-root]');
	const id = form.closest('[data-pg-detail]').getAttribute('data-pg-detail');
	const template = root.querySelector('template[data-pg-sheet-forms]');
	if (ok) {
		const registered = takes(form);
		root.querySelectorAll('.tl-card[data-pg-open="' + id + '"], .pl-item[data-pg-open="' + id + '"]').forEach(element => {
			element.classList.toggle('is-registered', registered);
		});
	}
	const button = (ok ? switchForm(form, template) : renewForm(form, template)).querySelector('button');
	button.disabled = true;
	button.setAttribute('data-write-pending', '');
	removeToasts();
	const refocus = () => {
		const card = root.querySelector('.sheet.is-open [data-pg-sheet-card]');
		const here = document.activeElement;
		if (!card || (here && here !== document.body && here !== card)) {
			return;
		}
		const ready = root.querySelector('[data-pg-detail="' + id + '"].is-open .sheet-footer button:not([disabled])');
		(ready || card).focus({preventScroll: true});
	};
	refocus();

	return refreshAll({force: true, landing: screen.dataset.screen}).then(() => {
		button.disabled = false;
		button.removeAttribute('data-write-pending');
		refocus();
	});
}

/** A button is busy while it is disabled and carries aria-busy="true" (shell.css draws the ring). */
export function setButtons(form, disabled) {
	form.querySelectorAll('button').forEach(button => {
		button.disabled = disabled;
		if (disabled) {
			button.setAttribute('aria-busy', 'true');
		} else {
			button.removeAttribute('aria-busy');
		}
	});
}

document.addEventListener('submit', event => {
	const form = event.target.closest ? event.target.closest('form[data-write]') : null;
	if (!form || event.defaultPrevented || !window.fetch) {
		return;
	}
	event.preventDefault();
	setButtons(form, true);
	fetch(form.action, {
		method: 'POST',
		body: new URLSearchParams(new FormData(form)),
		headers: {'X-Write': '1', Accept: 'application/json'},
		credentials: 'same-origin',
	})
		.then(response => (response.status === 200 ? response.json().catch(() => null) : null))
		.then(
			body => {
				const next = nextOf(body, location.origin, location.href);
				const once = form.getAttribute('data-write-once');
				if (next !== null && once !== null && body.sent === false) {
					setButtons(form, false);
					showOfflineToast();

					return;
				}
				if (next === null) {
					if (once === null) {
						// a refusal page, a server error: the plain form shows the server's own answer
						form.submit();
					} else {
						follow(new URL(once, document.baseURI).href + LOGIN_FAILED);
					}

					return;
				}
				if (isProgrammeWrite(form) && typeof body.ok === 'boolean') {
					// a throw inside it falls back too
					Promise.resolve(body.ok)
						.then(ok => answerInPlace(form, ok))
						.catch(() => {
							// no loader, or the screen could not be fetched: the plain landing is still right
							follow(next);
						});

					return;
				}
				follow(next);
			},
			() => {
				// never reached the server, nor a worker to answer for it: nothing changed
				setButtons(form, false);
				showOfflineToast();
			},
		);
});

// a page restored from the back-forward cache keeps a busy button
window.addEventListener('pageshow', () => {
	document.querySelectorAll('[data-write] button[aria-busy="true"], [data-write] button[data-write-pending]').forEach(button => {
		button.disabled = false;
		button.removeAttribute('aria-busy');
		button.removeAttribute('data-write-pending');
	});
});
