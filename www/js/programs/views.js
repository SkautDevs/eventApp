/**
 * The views, Seznam, Harmonogram, Výběr (only on an event with blocks) and Moje, behind one
 * tab strip. The view is the address: each has a path under the screen's own (maths.js),
 * and the screen's own path shows the default, which changes at the event's start. A pill
 * pushes its address, so every tap is one Back; Back (popstate), a show of the screen
 * (screen:shown) and the wiring read the view from the address again.
 */

import {now} from '../ui/clock.js';
import {setAttr} from '../ui/dom.js';
import {markSelected} from '../ui/tabs.js';
import {isList} from './daylist.js';
import {defaultView, viewFromPath, viewPath} from './maths.js';

/** The views that scroll the window: the two lists and Výběr. Harmonogram is one screenful. */
const scrolls = view => isList(view) || view === 'choice';

export function setup(ctx) {
	const {root} = ctx;

	ctx.viewTabs = () => Array.from(root.querySelectorAll('[data-pg-view]'));

	/** The event's Výběr: absent, pill and container, when the event has no blocks. */
	const hasChoice = () => root.querySelector('.view-choice') !== null;

	/**
	 * The view the screen's own path shows now. The copy on show may have been stored before
	 * the event's start, so the phone's clock may end the server's Výběr; it never brings
	 * back one the server has ended.
	 */
	const currentDefault = () => defaultView(now(), root.dataset.eventStart, root.dataset.defaultView === 'choice' && hasChoice());

	/** `view`, or the default in place of a Výběr this event does not have. */
	const available = view => (view === 'choice' && !hasChoice() ? currentDefault() : view);

	/** The view the address on show stands for; null for an address of another screen. */
	ctx.addressView = () => {
		const view = viewFromPath(location.pathname, ctx.screen);
		if (view !== null) {
			return available(view);
		}

		return ctx.screen && location.pathname === ctx.screen ? currentDefault() : null;
	};

	ctx.showView = asked => {
		const view = available(asked);
		// each list's offset, and Výběr's, is remembered as the reader leaves it (daylist.js)
		const was = ctx.view;
		if (scrolls(was) && view !== was) {
			ctx.leaveList(was);
		}
		ctx.view = view;
		if (root.dataset.view !== view) {
			root.dataset.view = view;
		}
		ctx.viewTabs().forEach(tab => {
			const shown = tab.dataset.pgView === view;
			// roving tabindex: only the selected tab is in the tab order
			markSelected(tab, shown, false);
			if (shown) {
				setAttr(tab, 'aria-current', 'page');
			} else if (tab.hasAttribute('aria-current')) {
				tab.removeAttribute('aria-current');
			}
		});
		if (view === 'timeline' && ctx.pageKey) {
			// the strip was hidden with its view and measured nothing while it was;
			// now it can bring the current chip round
			ctx.markChip('timeline', ctx.pageKey);
		}
		if (scrolls(view)) {
			// The saved offset is only written when the reader leaves the list, so
			// it is older than where they are as soon as they scroll again. It is
			// therefore restored on a genuine switch into the list and nowhere
			// else: showView() also runs after a background morph, with the
			// reader sitting in the list — and possibly on another screen
			// entirely, whose scroll it would be the one to move.
			ctx.enterList(view, view !== was);
		}
	};

	/**
	 * A pill's choice (a tap or an arrow key), or a gap's: the view's address is pushed and
	 * the view shown, so Back returns to the view before. The push comes first: the browser
	 * saves the window's scroll on the entry it leaves as it stands then. The view the address
	 * already stands for pushes nothing, the default on the screen's own path included.
	 * The loader learns the new address on the next click (loader.js, noteAddress()).
	 */
	ctx.selectView = view => {
		if (ctx.screen && ctx.addressView() !== view) {
			history.pushState({screen: ctx.screen, pgView: view}, '', viewPath(view, ctx.screen));
		}
		ctx.showView(view);
	};

	/** The view the address stands for, then the programme its hash names. */
	ctx.syncFromUrl = () => {
		const view = ctx.addressView();
		if (view !== null) {
			ctx.showView(view);
		}
		ctx.fromHash();
	};

	// Back or Forward between two views of this screen: the loader keeps the screen up
	// (show() returns early for the current one), and this switches the view. Registered
	// before the sheet's listener, which closes whatever the entry left open.
	window.addEventListener('popstate', () => {
		if (!document.contains(root) || root.closest('[data-screen][hidden]')) {
			return;
		}
		const view = ctx.addressView();
		if (view !== null) {
			ctx.showView(view);
		}
	});
}
