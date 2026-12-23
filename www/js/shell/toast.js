/**
 * The toast: at most one per screen, so one on show, under the app bar, gone after 6 s or on
 * its close button. The server renders one into a screen after a login or a logout
 * (templates/_toast.twig); this builds the same element for the shell's own, and times either
 * kind.
 */

import {onScreenShown} from '../events.js';
import {visibleScreen} from '../ui/screen.js';

const TOAST_MS = 6000;

// A toast whose close button has the focus takes it along when it goes, and a keyboard or
// screen reader user would be left on <body>: the focus moves to the visible screen,
// the same target the loader focuses after a swap — or, with the programme sheet open
// over it, to the sheet's card, since everything else is inert under the sheet's trap.
function removeToast(toast) {
	if (!toast.parentNode) {
		return;
	}
	const focused = toast.contains(document.activeElement);
	toast.parentNode.removeChild(toast);
	const section = focused ? visibleScreen() : null;
	if (!section) {
		return;
	}
	const dialog = section.querySelector('.sheet.is-open [role="dialog"]');
	(dialog || section).focus({preventScroll: true});
}

function armToast(toast) {
	if (toast.hasAttribute('data-toast-armed')) {
		return;
	}
	toast.setAttribute('data-toast-armed', '');
	setTimeout(() => {
		removeToast(toast);
	}, TOAST_MS);
}

// a server toast starts its time when its screen is on display, not while it waits hidden
export function armToasts() {
	const section = visibleScreen();
	if (section) {
		section.querySelectorAll('[data-toast]').forEach(armToast);
	}
}

/** Shows the shell's own toast on the visible screen, in place of any other: a title and an optional second line, built from text. */
export function showToast(title, line) {
	const section = visibleScreen();
	if (!section) {
		return;
	}
	document.querySelectorAll('[data-toast]').forEach(removeToast);
	const toast = document.createElement('div');
	toast.className = 'toast';
	toast.setAttribute('role', 'status');
	toast.setAttribute('data-toast', '');
	toast.setAttribute('data-key', 'toast');
	const text = document.createElement('p');
	const strong = document.createElement('strong');
	strong.textContent = title;
	text.appendChild(strong);
	if (line) {
		const second = document.createElement('span');
		second.textContent = line;
		text.appendChild(second);
	}
	const close = document.createElement('button');
	close.type = 'button';
	close.className = 'toast-close';
	close.setAttribute('data-toast-close', '');
	close.setAttribute('aria-label', 'Zavřít');
	close.textContent = '✕';
	toast.appendChild(text);
	toast.appendChild(close);
	section.insertBefore(toast, section.firstChild);
	armToast(toast);
}

/** Removes every toast in `root`, so the next one is a new element with its own time. */
export function removeToasts(root = document) {
	root.querySelectorAll('[data-toast]').forEach(removeToast);
}

/** The toast of a write that could not leave: no signal, so nothing was changed. */
export function showOfflineToast() {
	showToast('Akci není možné provést, protože jsi offline.', 'Zkus to znovu až najdeš místo se signálem.');
}

/** The hash shell/write.js lands on Profil with when a login by an address from KissJ got no answer it can read. */
export const LOGIN_FAILED = '#login-failed';

/**
 * The line App\Auth\PairingState has for a login that failed (`linkUnavailable`), said here
 * because the answer was a refusal or an error page and left no outcome on the server. Not
 * over a toast the server rendered: a proxy can lose the answer after the login was made.
 */
function showLoginFailed() {
	const section = visibleScreen();
	if (section && !section.querySelector('[data-toast]')) {
		showToast('Přihlášení se teď nedaří, zkus to prosím později.');
	}
}

document.addEventListener('click', event => {
	const close = event.target.closest ? event.target.closest('[data-toast-close]') : null;
	const toast = close ? close.closest('[data-toast]') : null;
	if (toast) {
		removeToast(toast);
	}
});

// A write tapped with no signal: the worker answered it with this page plus #offline
// (www/sw.js: a redirect for a plain form, `{"next"}` for shell/write.js), and the hash is
// said once and then taken away, so a reload or a shared link does not say it again. The
// loader's state object is passed through. LOGIN_FAILED is said and taken away the same way.
document.addEventListener('DOMContentLoaded', () => {
	const offline = location.hash === '#offline';
	if (offline || location.hash === LOGIN_FAILED) {
		(offline ? showOfflineToast : showLoginFailed)();
		history.replaceState(history.state, '', location.pathname + location.search);
	}
});

document.addEventListener('DOMContentLoaded', armToasts);
onScreenShown(armToasts);
