/** Where the focus goes when the control that had it is gone. */

import {visibleScreen} from './screen.js';

/**
 * `control` had the focus before a change that may have hidden or disabled it. When the focus is
 * lost with it, it goes back to the control if that is still there, else to the device card
 * around it, else, with the card gone too, to the visible screen, as after the loader's swap:
 * never to <body>, from where a keyboard or screen reader user starts the page over. A focus
 * the reader has moved elsewhere stays there. Null: nothing had it.
 */
export function keepFocus(control) {
	if (!control) {
		return;
	}
	const here = document.activeElement;
	if (here && here !== document.body && here !== control) {
		return;
	}
	const card = control.closest('[data-device-card]');
	const target = [control, card, visibleScreen()].find(element => element && element.getClientRects().length > 0 && !element.disabled);
	if (target) {
		target.focus({preventScroll: true});
	}
}
