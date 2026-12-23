/**
 * The app bar's sun or moon ([data-mode-toggle], _layout.twig): it shows what a tap gives.
 * Only an event with a dark role set has the button; without one nothing here runs. The mode
 * is on the root already: the inline script in <head> set it before first paint, from the same
 * storage key. The key is global rather than per event, because dark is a property of the
 * reader's eyes, not of which event they are looking at.
 *
 * Automatic is the default: with nothing stored the page follows the device, live. A tap stores
 * the mode it gives, except that a tap back to the device's own mode removes the key. Nothing
 * else ends a choice: a stored light or dark holds even while the device is in the same mode,
 * across loads too, since the device may be in it only for the evening, and iOS is known to
 * flip the reported mode for an app going to the background. A load removes only a value that
 * is neither. A page that comes back from the back-forward cache reads the key again, as
 * another page may have changed it in the meantime.
 * It imports nothing from the loader, which does nothing on pages it cannot drive.
 */

const KEY = 'obrokColorMode';

const LABELS = {light: 'Přepnout na světlý vzhled', dark: 'Přepnout na tmavý vzhled'};

const ICONS = {light: 'fa-sun', dark: 'fa-moon'};

const opposite = mode => (mode === 'dark' ? 'light' : 'dark');

/** The mode a stored choice puts on the root; anything but 'light' and 'dark' follows the device. */
export function resolveMode(choice, prefersDark) {
	if (choice === 'light' || choice === 'dark') {
		return choice;
	}

	return prefersDark ? 'dark' : 'light';
}

/** What a tap on a page in `mode` stores: the other mode, or null when that is the device's own. */
export function nextChoice(mode, deviceDark) {
	const next = opposite(mode);

	return next === resolveMode(null, deviceDark) ? null : next;
}

/** Whether a stored value is no choice at all: one that no tap ever writes. */
export function unknown(choice) {
	return choice !== null && choice !== 'light' && choice !== 'dark';
}

function start(button) {
	const root = document.documentElement;
	const meta = document.querySelector('meta[name=theme-color]');
	const icon = button.querySelector('i');
	const device = window.matchMedia ? window.matchMedia('(prefers-color-scheme: dark)') : null;
	const deviceDark = () => device !== null && device.matches;
	// the choice the storage refused, which then lasts as long as the page does
	let unsaved;

	const stored = () => {
		if (unsaved !== undefined) {
			return unsaved;
		}
		try {
			return localStorage.getItem(KEY);
		} catch (_e) {
			return null;
		}
	};

	const store = choice => {
		try {
			if (choice === null) {
				localStorage.removeItem(KEY);
			} else {
				localStorage.setItem(KEY, choice);
			}
			unsaved = undefined;
		} catch (_e) {
			unsaved = choice;
		}
	};

	const show = mode => {
		const next = opposite(mode);
		root.setAttribute('data-mode', mode);
		if (meta) {
			meta.setAttribute('content', meta.getAttribute('data-' + mode));
		}
		icon.classList.remove(ICONS[mode]);
		icon.classList.add(ICONS[next]);
		button.setAttribute('aria-label', LABELS[next]);
	};

	const follow = () => show(resolveMode(stored(), deviceDark()));

	if (unknown(stored())) {
		store(null);
	}
	follow();
	button.hidden = false;

	button.addEventListener('click', () => {
		const mode = root.getAttribute('data-mode');
		store(nextChoice(mode, deviceDark()));
		show(opposite(mode));
	});
	window.addEventListener('pageshow', event => {
		if (event.persisted) {
			follow();
		}
	});
	if (device !== null) {
		if (device.addEventListener) {
			device.addEventListener('change', follow);
		} else {
			// Safari before 14
			device.addListener(follow);
		}
	}
}

const button = document.querySelector('[data-mode-toggle]');
if (button) {
	start(button);
}
