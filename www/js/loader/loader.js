/**
 * The screen loader.
 *
 * Switching tabs does not load a document any more: <main> is a stack of screens, a
 * screen is fetched once (with `X-Screen: 1`, which makes the server render it without
 * the shell) and from then on switching is show/hide. Nothing is ever removed, so
 * state is *live* rather than restored — the map's iframe keeps running, the timeline
 * keeps its zoom and its horizontal scroll, a scrolled list stays scrolled. A stale
 * screen whose HTML has changed is *morphed* into the new one rather than replaced, so
 * a background revalidation keeps all of that too.
 *
 * This is an enhancement layer, not a client router. Every link is a real <a href>;
 * with this file absent, or fetch/pushState missing, every tap is the plain navigation
 * it always was. Anything not on the tab bar (the handbook PDF, external links,
 * /admin/notify) and every non-GET (the pairing start, the logout, push
 * subscribe) is deliberately left to the browser: logging in changes both the app bar
 * and the registered marking on every programme, so a full load is the correctness
 * rule there, not laziness. The one exception is the end of a pairing, which is a GET
 * poll answered by JSON: profile/pairing.js then reloads the document itself.
 *
 * startLoader() files the first screen as it was served, so it must run before any
 * other module draws into that screen: a later revalidation compares against this copy.
 *
 * One screen can have several addresses: a tab's data-screen-aliases are the paths of
 * its screen's views (Program's /programy/seznam and /programy/moje, among others). Every map,
 * comparison and fetch here is keyed by the screen (screenOf()), while the history
 * entries carry the real address, and a tab tap returns to the address its screen was
 * last on.
 */

import {emitScreenFreshness, emitScreenHidden, emitScreenLoaded, emitScreenLoading, emitScreenMorphed, emitScreenShown} from '../events.js';
import {armToasts, removeToasts} from '../shell/toast.js';
import {captureFocus, morphChildren, patchAttributes, restoreFocus} from './morph.js';

const root = document.documentElement;
/** The app has six screens; the cap is a backstop, not a feature. */
const CACHE_LIMIT = 8;
/** Older than this and a screen is revalidated in the background when next shown. */
const STALE_AFTER = 5 * 60 * 1000;
/** How long a screen the reader is waiting for may take before the plain navigation takes over. */
const LOAD_TIMEOUT = 8000;

/** LOAD_TIMEOUT, or the browser tests' shorter `window.appLoadTimeout`, read at each fetch. */
function loadTimeout() {
	return typeof window.appLoadTimeout === 'number' ? window.appLoadTimeout : LOAD_TIMEOUT;
}
/** The refresh after an in-place write asks the screen the write was sent from with this: it takes the write's toast (App\Toast\Toasts). */
const LANDING_HEADER = 'X-Write-Landing';

/** <main>, once startLoader() found it. */
let main = null;
/**
 * screen path -> {section, html, fetchedAt, shownAt, scrollTop, pending, checking, search, wanted, started, landed, landedLanding}.
 * `search` is the query the markup on show was served for (`?program=1`, `?fbclid=…`, or ''),
 * `wanted` the query the last visit asked for, and `checking` the query of the revalidation in
 * flight (null for none). A visit whose query differs from `search` revalidates (revalidate()).
 * `started` numbers the revalidations sent, `landed` is the number of the latest one whose
 * answer was taken and `landedLanding` that of the latest write's landing taken (outdated()).
 * `toasted` is the number of the latest check whose toast was put into the screen (placeToast()).
 */
const screens = new Map();
/** The screen on show, always a screen path, never an alias. */
let currentPath = null;
/** alias pathname -> screen path, read off the tabs' data-screen-aliases. */
const aliases = new Map();
/**
 * screen path -> the pathname it was last on. A tab tap goes back to it, so a reader who
 * left the Program screen on Moje finds Moje again; the tab's href stays the screen's.
 */
const lastAddress = new Map();
/** Paths the worker reported as changed before the loader had them (see the messages below). */
const staleOnArrival = new Set();
/**
 * One fetch per screen at a time: a tap on a screen the warm-up is already fetching
 * waits for that fetch instead of inserting the screen twice.
 */
const inflight = new Map();

/**
 * The participating screens, in tab-bar order: Domů first and Profil the last tab,
 * which is what makes a move to the profile count as forward. The order is read
 * off the rendered shell rather than hardcoded, so an event that enables a
 * different set of features gets its own order for free.
 */
let order = [];

/**
 * Which navigation is the current one. A fetch takes as long as it takes, and the
 * reader is free to tap on or press Back while it is in flight; whatever resolved
 * last would otherwise win, minutes later if the network is bad enough. Every
 * navigation — a tap, a popstate — takes the next token, and a fetch that comes
 * back holding an old one has been overtaken.
 */
let navigation = 0;
/**
 * The destination the reader last asked for, which is not the same thing as the
 * screen on show while a fetch is in flight. The entry is recorded when they tap
 * rather than when the screen arrives: a tap is a navigation whether or not its
 * fetch wins the race to be shown, so five taps leave five entries to walk back
 * through, and pressing Back while one is loading returns to the screen before it.
 * A second tap on the destination already asked for is not a second navigation.
 */
let wantedPath = null;

function pathOf(href) {
	return new URL(href, location.href).pathname;
}

/** A space-separated data-screen-aliases value as pathnames, resolved against `base`. */
export function parseAliases(value, base) {
	return value
		.split(/\s+/)
		.filter(entry => entry !== '')
		.map(entry => new URL(entry, base).pathname);
}

/** The screen an alias belongs to; anything that is not an alias is its own screen. */
export function resolveScreen(map, pathname) {
	return map.get(pathname) || pathname;
}

/** The screen a pathname shows, over the aliases the tab bar declared. */
export function screenOf(pathname) {
	return resolveScreen(aliases, pathname);
}

/**
 * Whether Domů goes under the first entry, so that Back from a screen the reader landed
 * on from outside the event (a notification, a shared link, a bookmark) stays in the app.
 * Only a fresh navigation counts: a reload or a traversal already has its entries, an
 * entry with state is one the loader wrote before, and a link from inside the event left
 * its own page under this one.
 */
export function shouldInsertHome({screen, home, navigationType, state, referrer, eventUrl}) {
	return screen !== home && navigationType === 'navigate' && (state === null || state === undefined) && !referrer.startsWith(eventUrl);
}

/** Records the current address as the one its screen was last on, when it is that screen's. */
function noteAddress() {
	if (currentPath !== null && screenOf(location.pathname) === currentPath) {
		lastAddress.set(currentPath, location.pathname);
	}
}

// --- fetching ---------------------------------------------------------

/** Parse a fragment response. A <template> never runs a script it is given. */
function parse(html) {
	const holder = document.createElement('template');
	holder.innerHTML = html;

	return holder.content.querySelector('[data-screen]');
}

/**
 * The screen at `path`, fetched for the query `search`. A fetch already in flight for the
 * screen is shared whatever its query: show() revalidates a copy served for another one.
 */
function load(path, search = '') {
	if (inflight.has(path)) {
		return inflight.get(path);
	}
	const pending = fetchScreen(path, search).then(entry => {
		inflight.delete(path);

		return entry;
	});
	inflight.set(path, pending);

	return pending;
}

/** The section in `html` when it is the screen at `path`; anything else throws. */
function sectionOf(html, path) {
	const section = parse(html);
	if (!section) {
		throw new Error('no screen in response');
	}
	// The screen states its own path; one that is not the path asked for
	// is somebody else's screen and must not be filed under this one.
	if (section.dataset.screen !== path) {
		throw new Error('screen is ' + section.dataset.screen);
	}

	return section;
}

/** Whether `section` was rendered for the reader the document `doc` was, or does not say for whom. */
export function sameReader(section, doc = document) {
	const meta = doc.querySelector('meta[name="push-identity"]');

	return section.dataset.reader === undefined || meta === null || section.dataset.reader === meta.content;
}

/**
 * The first copy of a screen. The worker answers with its stored one at once, and that can be
 * from before a login or a logout it never saw (one made while it was installing): shown, it
 * would put a sheet without its button in front of a reader who has logged in, and the fresh
 * copy waits while the sheet is open. So a stored copy rendered for another reader is not
 * shown while the server can give this one's; without a signal it is, and stays due.
 */
function fetchScreen(path, search) {
	// lie-fi: a fetch that never ends would leave the tap hanging for minutes
	const controller = window.AbortController ? new AbortController() : null;
	const timer = controller
		? setTimeout(() => {
				controller.abort();
			}, loadTimeout())
		: null;

	// the worker keys a fragment with a query by its exact address (www/sw.js, cacheKey())
	const ask = cache =>
		fetch(path + search, {headers: {'X-Screen': '1'}, credentials: 'same-origin', cache, signal: controller ? controller.signal : undefined}).then(response => {
			// A non-200 is never a screen: a 404 and a 500 both answer with the
			// whole error page, shell and all, and injecting that into a <section>
			// would leave an app bar inside the app. Anything but a 200 falls
			// through to the plain navigation below, which shows the reader the
			// error page the server actually meant to send.
			if (!response.ok) {
				throw new Error(String(response.status));
			}
			// A redirect answered something other than what was asked for — a
			// login wall, a canonical URL, another screen entirely — and its
			// markup would be cached under this path and shown for it from then
			// on. The browser follows it where the reader can see it.
			if (response.redirected) {
				throw new Error('redirected');
			}

			return response.text().then(html => ({section: sectionOf(html, path), stored: response.headers.get('X-From-Cache') === '1'}));
		});

	return ask('default')
		.then(first => {
			if (!first.stored || sameReader(first.section)) {
				return {section: first.section, due: false};
			}

			return ask('no-cache').then(
				second => ({section: second.section, due: second.stored}),
				() => ({section: first.section, due: true}),
			);
		})
		.then(({section, due}) => {
			clearTimeout(timer);
			// the worker may already have said this copy is old
			const old = staleOnArrival.delete(path) || due;
			// insert hidden; showing it, and only then wiring it, is show()'s job —
			// measuring inside a hidden subtree returns 0
			section.hidden = true;
			main.appendChild(section);
			const entry = {
				section: section,
				html: section.innerHTML,
				fetchedAt: old ? 0 : Date.now(),
				shownAt: 0,
				scrollTop: 0,
				pending: null,
				checking: null,
				search: search,
				wanted: search,
				started: 0,
				landed: 0,
				landedLanding: 0,
				toasted: 0,
			};
			screens.set(path, entry);

			return entry;
		})
		.catch(() => {
			clearTimeout(timer);
			// an error page, a redirect to somewhere else, no network, a deadline: fall back to
			// the plain navigation, which is always still correct
			return null;
		});
}

/** The screens of the tab order not loaded yet, in that order: what the warm-up (warmup.js) fetches. */
export function missingScreens() {
	return order.filter(path => !screens.has(path));
}

/** Fetch a screen and insert it hidden; a promise of whether it arrived. */
export function preload(path) {
	return load(path).then(entry => entry !== null);
}

// --- freshness --------------------------------------------------------

/**
 * The data timestamp is the section's own, and the section's attributes are not part
 * of the innerHTML a revalidation compares, nor does patchAttributes() remove one the
 * fresh markup no longer has. So both are carried over here: an unchanged screen still
 * learns when its data was last confirmed, and a morphed one drops a data-stale the
 * server stopped sending.
 */
export function syncFreshness(section, fresh) {
	let changed = false;
	['data-fetched-at', 'data-stale'].forEach(name => {
		const value = fresh.getAttribute(name);
		if (value === null) {
			if (section.hasAttribute(name)) {
				section.removeAttribute(name);
				changed = true;
			}
		} else if (section.getAttribute(name) !== value) {
			section.setAttribute(name, value);
			changed = true;
		}
	});
	// the unchanged path announces nothing else, and the network banner (shell/netstate.js)
	// still has to learn the new time
	if (changed) {
		emitScreenFreshness(section);
	}
}

/** A screen the reader is in the middle of — the sheet open, a field focused — must not be pulled out from under them. */
function busy(section) {
	if (section.querySelector('.sheet.is-open')) {
		return true;
	}
	const focused = document.activeElement;

	return !!(focused && section.contains(focused) && /^(INPUT|TEXTAREA|SELECT)$/.test(focused.tagName));
}

/** Applies the held morph, unless the reader is busy in the screen; `force` applies it all the same. */
function applyPending(entry, force = false) {
	// a morph held for an address the reader has since left is not this visit's copy
	if (entry.pending && entry.pending.search !== entry.wanted) {
		entry.pending = null;
	}
	if (!entry.pending || (!force && busy(entry.section))) {
		return;
	}
	const fresh = entry.pending;
	entry.pending = null;
	const focus = captureFocus(entry.section);
	patchAttributes(entry.section, fresh.section);
	syncFreshness(entry.section, fresh.section);
	morphChildren(entry.section, fresh.section);
	restoreFocus(focus);
	entry.html = fresh.html;
	entry.search = fresh.search;
	// The screen's own script puts back what it, and not the server, owns: which
	// view is on show, which page it is on, the hour scale. Dispatched
	// synchronously, in this same task: the fresh markup names the server's page
	// as the active one, and a layout performed between the two would hide the
	// page the reader is on — taking its scroll position with it.
	emitScreenMorphed(entry.section);
	if (!entry.section.hidden) {
		dressShell(entry.section);
	}
}

/**
 * Whether the answer to check number `number` is older markup than the screen already took:
 * a plain check's when any later check's answer was taken (`landed`). A write's landing
 * carries that write's toast, which the server has given away, so it is dropped only when a
 * later write's landing was taken (`landedLanding`): that one's markup is newer and its toast
 * is the one to show, while a plain check taken since carries no toast at all.
 */
export function outdated(number, landing, {landed, landedLanding}) {
	return number < (landing ? landedLanding : landed);
}

/**
 * Takes the toast out of `fresh`, the answer to check `number`, and puts it into the screen where
 * it sat, in place of the screen's own toast, unless the screen already took one from a later
 * check (`toasted`). Toasts are left out of the markup compared and morphed (morph.js), so a toast
 * stays its full 6 s whatever answer comes next, and one whose markup is dropped is said all the
 * same, since the server has given it away. A hidden screen's toast is armed when it is shown.
 */
export function placeToast(entry, fresh, number) {
	const toast = fresh.querySelector('[data-toast]');
	if (toast === null) {
		return;
	}
	const path = [];
	for (let node = toast.parentElement; node !== fresh; node = node.parentElement) {
		path.unshift(Array.prototype.indexOf.call(node.parentElement.children, node));
	}
	const index = Array.prototype.indexOf.call(toast.parentElement.children, toast);
	fresh.querySelectorAll('[data-toast]').forEach(element => {
		element.remove();
	});
	if (number <= entry.toasted) {
		return;
	}
	entry.toasted = number;
	removeToasts(entry.section);
	let parent = entry.section;
	path.forEach(child => {
		parent = parent.children[child] || parent;
	});
	parent.insertBefore(document.importNode(toast, true), parent.children[index] || null);
	if (entry.section.hidden === false) {
		armToasts();
	}
}

/**
 * Stale-while-revalidate: the cached screen is shown at once, always, and only a
 * screen whose HTML has actually changed is morphed into the new one — an
 * unchanged one is not touched at all, so it can neither flicker nor lose state.
 *
 * `search` is the query the screen is wanted for: the visit's, or for a background check
 * the last visit's. A copy served for another query (a first screen opened as
 * `profil?program=1` or with a `?fbclid=`, then visited by its tab; or the other way round,
 * Back to that entry) is checked at once, whatever its age, against `path + search`; the
 * screen is never removed for it. Until the answer lands the copy stays on show, and a
 * failed fetch leaves it there. An answer for a query no longer wanted is dropped.
 */
function revalidate(path, entry, search = entry.wanted) {
	check(path, entry, search, {}).catch(() => {
		// a background check that failed leaves the copy on show, as it is
	});
}

/**
 * One revalidation of `path` for `search`, a promise that settles once its answer is taken:
 * morphed in, found unchanged, held while the reader is busy in the screen or while the
 * screen is hidden (show() applies it), or dropped as no longer wanted or older than an answer
 * already taken. It rejects when the answer is no copy of this screen from the server (a
 * failed fetch, a non-200, a redirect, the worker's own copy). `now` skips the five-minute
 * gate and a check already in flight, `force` morphs a busy screen too, and `landing` makes
 * the fetch the landing of an in-place write (LANDING_HEADER), dropped as older only by a
 * newer landing (outdated()). Any answer from the server brings its toast (placeToast()). It
 * resolves with no value.
 */
function check(path, entry, search, {now = false, force = false, landing = false}) {
	entry.wanted = search;
	const mismatch = search !== entry.search;
	if (!now && (entry.checking === search || (!mismatch && Date.now() - entry.fetchedAt < STALE_AFTER))) {
		return Promise.resolve();
	}
	entry.checking = search;
	entry.started += 1;
	const number = entry.started;
	const settle = () => {
		if (entry.checking === search) {
			entry.checking = null;
		}
	};
	const headers = {'X-Screen': '1'};
	if (landing) {
		headers[LANDING_HEADER] = '1';
	}
	// a landing is waited for by a disabled button, so it may not hang
	const controller = landing && window.AbortController ? new AbortController() : null;
	const timer = controller
		? setTimeout(() => {
				controller.abort();
			}, loadTimeout())
		: null;
	// no-cache: the worker answers this from the network (www/sw.js); its cached copy
	// is what the reader is already looking at
	return fetch(path + search, {
		headers: headers,
		credentials: 'same-origin',
		cache: 'no-cache',
		signal: controller ? controller.signal : undefined,
	})
		.then(response => {
			// the same two rules as load(): a non-200 and a redirect are both
			// something other than this screen. A revalidation that finds one
			// simply leaves the cached screen alone — it runs in the background,
			// behind a reader who asked for nothing, so it may not navigate.
			// An answer the worker took from its own cache (no network) is not a
			// confirmation of anything: taking it as one would stamp the screen fresh
			// and skip the real check for five minutes after the signal comes back.
			return response.ok && !response.redirected && response.headers.get('X-From-Cache') !== '1' ? response.text() : null;
		})
		.then(
			html => {
				clearTimeout(timer);
				settle();
				const fresh = html === null ? null : parse(html);
				const usable = fresh !== null && fresh.dataset.screen === path;
				if (usable) {
					placeToast(entry, fresh, number);
				}
				// the reader has asked for another query since: that check, not this one, decides;
				// and an answer older than one already taken would put older markup back
				if (search !== entry.wanted || outdated(number, landing, entry)) {
					return;
				}
				if (usable === false) {
					throw new Error('no fresh copy of ' + path);
				}
				entry.landed = Math.max(entry.landed, number);
				if (landing) {
					entry.landedLanding = Math.max(entry.landedLanding, number);
				}
				entry.fetchedAt = Date.now();
				const freshHtml = fresh.innerHTML;
				if (freshHtml === entry.html) {
					// the markup on show is this query's too
					entry.search = search;
					// a held older morph must not re-apply over this newer, identical fetch
					entry.pending = null;
					syncFreshness(entry.section, fresh);
					return;
				}
				// if the reader is busy in it, the morph waits for the next time it is shown, and
				// a hidden screen is morphed when it is shown, after the swap, as show() applies it;
				// `search` becomes the screen's when the morph is applied
				entry.pending = {section: fresh, html: freshHtml, search: search};
				if (!entry.section.hidden) {
					applyPending(entry, force);
				}
			},
			error => {
				clearTimeout(timer);
				settle();
				throw error;
			},
		);
}

/**
 * After a write made in place (shell/write.js): every screen held is checked again now, since
 * the write may change any of them (Program's marks, Domů's next programmes). `landing` is the
 * screen the write was sent from: its fetch is the write's landing, which takes the write's
 * toast (LANDING_HEADER), and `force` morphs it as soon as its answer lands, even under the
 * open sheet the write was sent from. It is that screen's fetch, never the one on show, so a
 * reader who left for another screen meanwhile finds the toast when they come back (a hidden
 * screen keeps its morph for its next show). The other screens are checked without either:
 * one that cannot be fetched now is left due, so its next show checks it. A screen still on
 * its first fetch, begun before the write, is checked again when it lands. The promise settles
 * with the landing screen, as check() does: it rejects when that screen could not be fetched,
 * is not held, or the loader is not running. A landing dropped because the screen is wanted
 * for another query meanwhile still says its toast (placeToast()).
 */
export function refreshAll({force, landing}) {
	const target = main === null ? undefined : screens.get(landing);
	if (target === undefined) {
		return Promise.reject(new Error('no screen ' + landing + ' to land on'));
	}
	inflight.forEach((_, path) => {
		staleOnArrival.add(path);
	});
	let settled = null;
	screens.forEach((entry, path) => {
		entry.fetchedAt = 0;
		if (entry === target) {
			settled = check(path, entry, entry.wanted, {now: true, force: force, landing: true});
		} else {
			check(path, entry, entry.wanted, {now: true}).catch(() => {
				// left due: show() checks it again
			});
		}
	});

	return settled;
}

// --- showing ----------------------------------------------------------

function dressShell(section) {
	document.title = section.dataset.docTitle || document.title;
	// A swap changes the document title and the app bar, and no screen reader
	// announces either on its own — a soft navigation is silent where a real one
	// speaks. The shell's one live region gets the screen's name here. Only here,
	// i.e. only on a swap: the first screen is server-rendered and this never runs
	// for it, so a cold load announces nothing on top of the page it just read out.
	const live = document.querySelector('[data-screen-live]');
	if (live) {
		live.textContent = section.dataset.title || '';
	}
	const title = document.querySelector('.appbar-title');
	if (title) {
		title.textContent = section.dataset.title || '';
	}
	const tab = section.dataset.tab || '';
	document.body.className = 'screen-' + (tab !== '' ? tab : 'other');
	document.querySelectorAll('.tabbar .tab').forEach(link => {
		const active = screenOf(pathOf(link.href)) === currentPath;
		link.classList.toggle('is-active', active);
		// The fill is pixels and .is-active is a class name; aria-current is the
		// only thing that names the current tab to a screen reader. The server
		// writes it on the screen it renders, so a swap that toggled the class
		// alone would leave it on the tab the reader has just left — being told
		// the wrong tab is worse than being told none.
		if (active) {
			link.setAttribute('aria-current', 'page');
		} else {
			link.removeAttribute('aria-current');
		}
	});
}

function evict() {
	if (screens.size <= CACHE_LIMIT) {
		return;
	}
	let stalest = null;
	let stalestPath = null;
	screens.forEach((entry, path) => {
		if (path !== currentPath && (stalest === null || entry.shownAt < stalest.shownAt)) {
			stalest = entry;
			stalestPath = path;
		}
	});
	if (stalestPath !== null) {
		stalest.section.remove();
		screens.delete(stalestPath);
	}
}

/**
 * Screens slide by tab order — right along the bar means in from the right. The
 * View Transitions API does it; where it is missing, or the reader asked for
 * reduced motion, the swap is instant. There is no JS animation fallback, and
 * deliberately no swipe gesture: the timeline is itself a horizontally scrolling
 * surface, where a horizontal drag means "scroll the hours".
 */
function transition(swap, back) {
	const reduced = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
	if (!document.startViewTransition || reduced) {
		swap();

		return;
	}
	root.dataset.nav = back ? 'back' : 'forward';
	const done = () => {
		delete root.dataset.nav;
	};
	document.startViewTransition(swap).finished.then(done, done);
}

/** Shows the screen at `path` for the query `search`, revalidating a copy served for another one. */
function show(path, entry, search = entry.wanted) {
	if (path === currentPath) {
		return;
	}
	// before the swap: a morph held for another query is dropped there, not applied
	entry.wanted = search;
	const from = order.indexOf(currentPath);
	const to = order.indexOf(path);
	// popstate gets the reverse direction for free: the order comparison is the
	// same one, and coming back reverses which side is bigger
	const back = from >= 0 && to >= 0 && to < from;

	transition(() => {
		const leaving = screens.get(currentPath);
		if (leaving) {
			leaving.scrollTop = window.scrollY;
			leaving.section.hidden = true;
			// a screen's own dialogs must not outlive it (programs/sheet.js)
			emitScreenHidden(leaving.section);
		}
		entry.section.hidden = false;
		entry.shownAt = Date.now();
		currentPath = path;
		noteAddress();
		dressShell(entry.section);
		window.scrollTo(0, entry.scrollTop || 0);
		// A morph deferred from last time lands here rather than a few lines up,
		// for the same reason the wiring does: the screen's own script measures
		// after one, and every measurement inside a hidden subtree returns 0.
		applyPending(entry);
		// a keyboard or screen-reader user lands in the new screen instead of
		// carrying on reading the old one; before the wiring, so a dialog the
		// wiring opens (a deep link) keeps the focus it takes
		entry.section.focus({preventScroll: true});
		// insert -> show -> init, in that order and inside the transition's own
		// update, so the snapshot the browser animates is the wired screen
		emitScreenShown(entry.section);
	}, back);

	evict();
	revalidate(path, entry, search);
}

/**
 * Shows `screen`, fetching it first if it is not here yet. With `push` the entry is
 * written for `url`, the address the reader asked for (the screen itself, or one of its
 * aliases); a second tap on the destination already asked for writes none. A screen that
 * cannot be fetched falls back to a plain load of `url`, or with `url` null (an entry
 * already written for the address, hash and all) to a reload of the current entry.
 */
function go(screen, push, url = screen) {
	const token = ++navigation;
	if (push && (screen !== wantedPath || url !== location.pathname)) {
		history.pushState({screen: screen}, '', url);
	}
	wantedPath = screen;
	// The query this visit is for: none for a tab (its address is a pathname), the entry's
	// own on Back. A screen whose markup was served for another one is revalidated by show().
	const search = url === null ? location.search : new URL(url, location.href).search;
	const entry = screens.get(screen);
	if (entry) {
		// an earlier tap may still be loading; this one is not, so the bar goes
		emitScreenLoaded();
		show(screen, entry, search);

		return;
	}
	// the loading bar (shell/progress.js): only for a fetch the reader is waiting for,
	// never for a background revalidation
	emitScreenLoading();
	load(screen, search).then(loaded => {
		// An overtaken screen that did arrive is kept: it is a warm cache entry
		// either way, and the next visit to it is then instant. It is only not
		// shown, and not pushed, because the reader is somewhere else now.
		if (token !== navigation) {
			return;
		}
		emitScreenLoaded();
		if (!loaded) {
			// The fallback throws the whole app away — the cache, the map's live
			// iframe, the timeline's zoom — so it may only fire for the
			// navigation the reader is actually waiting for.
			if (url === null) {
				location.reload();
			} else {
				location.href = url;
			}

			return;
		}
		show(screen, loaded, search);
	});
}

// --- the worker's messages ---------------------------------------------

/**
 * The service worker (www/sw.js) knows two things the loader does not: that the copy
 * of a screen it served differs from the server's (screen-updated), and that a push
 * has just arrived (news-updated). Either way the cached screen is marked stale and,
 * if it is the one on show, revalidated now; the morph does the rest. A screen not
 * shown yet is revalidated by show() the next time it is.
 */
function refreshNow(entry, path) {
	entry.fetchedAt = 0;
	if (path === currentPath) {
		revalidate(path, entry);
	}
}

function listenToTheWorker() {
	if (!('serviceWorker' in navigator)) {
		return;
	}
	navigator.serviceWorker.addEventListener('message', event => {
		const data = event.data || {};
		if (data.type === 'screen-updated' && typeof data.path === 'string') {
			const entry = screens.get(data.path);
			if (entry) {
				refreshNow(entry, data.path);
			} else {
				// still in flight: load() files it as stale when it lands
				staleOnArrival.add(data.path);
			}
		} else if (data.type === 'news-updated') {
			screens.forEach((candidate, path) => {
				const tab = candidate.section.dataset.tab;
				if (tab === 'info' || tab === 'homepage' || (tab === 'programs' && typeof data.programme === 'number')) {
					refreshNow(candidate, path);
				}
			});
		}
	});
	// messages wait in a queue until this is called (or onmessage is set)
	navigator.serviceWorker.startMessages();
}

// --- links ------------------------------------------------------------

function onClick(event) {
	// first, before anything returns: a screen's own handler may have just pushed an
	// address of this screen (a view pill), and the click is the moment to learn it
	noteAddress();
	if (event.defaultPrevented || event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) {
		return;
	}
	const link = event.target.closest ? event.target.closest('a[href]') : null;
	if (!link || link.target === '_blank' || link.hasAttribute('download') || link.origin !== location.origin) {
		return;
	}
	// The skip link names the path the document was first served for; after a swap that
	// is another screen, and following it would throw the live app away. Its job is to
	// move to the content: the visible screen takes the focus, nothing navigates.
	if (link.classList.contains('skip-link')) {
		event.preventDefault();
		const shown = screens.get(currentPath);
		if (shown) {
			shown.section.focus();
		}

		return;
	}
	const url = new URL(link.href);
	const screen = screenOf(url.pathname);
	const isTab = link.matches('.tabbar .tab');
	if (screen === currentPath && url.search === '' && url.hash === '') {
		event.preventDefault();
		// The tab you are already on, or the very address you are on: a native app does
		// not reload the screen, it scrolls it back to the top. A plain navigation here
		// would throw the live app away.
		if (isTab || url.pathname === location.pathname) {
			const still = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
			window.scrollTo({top: 0, behavior: still ? 'auto' : 'smooth'});

			return;
		}
		// Another address of this screen (a link to Seznam while on Moje): the entry is
		// pushed and announced as Back would announce it, and the screen's own popstate
		// listener switches the view.
		history.pushState({screen: currentPath}, '', url.pathname);
		window.dispatchEvent(new PopStateEvent('popstate', {state: history.state}));

		return;
	}
	// A deep link the page marks for it (the homepage's next-programme card, a sheet's pin
	// to its place) stays in the app: the entry is pushed with its query and its hash, the
	// screen is fetched or revalidated for that query, and it reads the address itself —
	// on its first wiring when it is new, on screen:shown when it is already here. Nothing
	// dispatches a hashchange for it. A screen that cannot be fetched reloads that pushed
	// entry, so the plain load keeps the address, query, hash and all.
	if (link.hasAttribute('data-deep-link') && (url.hash !== '' || url.search !== '') && screen !== currentPath && order.indexOf(screen) >= 0) {
		event.preventDefault();
		history.pushState({screen: screen}, '', url.pathname + url.search + url.hash);
		wantedPath = screen;
		go(screen, false, null);

		return;
	}
	// same screen with a hash or a query string, a link with a query string or a hash to
	// another screen, or a destination that is not a screen: all of those stay exactly
	// what they were
	if (screen === currentPath || url.search !== '' || url.hash !== '' || order.indexOf(screen) < 0) {
		return;
	}
	event.preventDefault();
	// a tab goes back to the address its screen was left on; any other link to its own
	go(screen, true, isTab ? lastAddress.get(screen) || url.pathname : url.pathname);
}

// Back is a navigation like any other, so it takes the next token too — which is
// what stops a tap still in flight from undoing it once its fetch lands.
function onPopstate() {
	const screen = screenOf(location.pathname);
	if (order.indexOf(screen) < 0) {
		location.reload();

		return;
	}
	// the current screen returns early in show(); its own popstate listener reads the
	// address. A screen that cannot be fetched falls back to a plain load of the address
	// Back landed on, without its hash, which a same-document hash change would not reload.
	go(screen, false, location.pathname + location.search);
	noteAddress();
}

/**
 * Files the first screen as it was served, writes its history entry and wires the
 * worker's messages, the links and Back. Returns false, having done nothing, on a page
 * it does not drive: no <main> or no screen in it, a page that is no screen of the app
 * (data-standalone: the login address, whose token must reach no history entry or fetch of
 * ours), or no fetch, pushState or Map; every tap there stays the plain navigation it
 * always was.
 */
export function startLoader() {
	const found = document.querySelector('main');
	const first = found && found.querySelector('[data-screen]');
	if (!found || !first || first.hasAttribute('data-standalone') || !window.fetch || !window.history.pushState || !window.Map) {
		return false;
	}
	main = found;

	document.querySelectorAll('.tabbar .tab').forEach(tab => {
		const screen = pathOf(tab.href);
		order.push(screen);
		parseAliases(tab.dataset.screenAliases || '', document.baseURI).forEach(alias => {
			aliases.set(alias, screen);
		});
	});
	order = order.filter((path, i) => order.indexOf(path) === i);

	// filed under the screen it names, which on an alias route is not the address
	currentPath = first.dataset.screen || screenOf(location.pathname);
	screens.set(currentPath, {
		section: first,
		html: first.innerHTML,
		fetchedAt: Date.now(),
		shownAt: Date.now(),
		scrollTop: 0,
		pending: null,
		checking: null,
		search: location.search,
		wanted: location.search,
		started: 0,
		landed: 0,
		landedLanding: 0,
		toasted: 0,
	});

	// Domů underneath: Back from a screen opened from outside the event lands on Domů,
	// which onPopstate() then fetches like any other screen. Otherwise the entry keeps
	// whatever state it has (a reloaded sheet's pgOverlay) and gains its screen.
	const home = order[0];
	const base = document.querySelector('meta[name="event-base"]');
	const timing = performance.getEntriesByType ? performance.getEntriesByType('navigation')[0] : undefined;
	const insert =
		home !== undefined &&
		shouldInsertHome({
			screen: currentPath,
			home: home,
			navigationType: timing ? timing.type : undefined,
			state: history.state,
			referrer: document.referrer,
			eventUrl: location.origin + (base ? base.getAttribute('content') : '/'),
		});
	if (insert) {
		const address = location.href;
		history.replaceState({screen: home}, '', home);
		history.pushState({screen: currentPath}, '', address);
	} else {
		history.replaceState({...history.state, screen: currentPath}, '');
	}
	wantedPath = currentPath;
	noteAddress();

	listenToTheWorker();
	document.addEventListener('click', onClick);
	window.addEventListener('popstate', onPopstate);

	return true;
}
