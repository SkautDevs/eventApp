/**
 * The Program screen's arithmetic, with no DOM: the zoom and its anchor, the ruler's
 * density, the now-line, the scroll a landing and a chip need, Moje's marks, the deep
 * links (the sheet's address, a block's on Výběr and the two old Moje hashes), the view each
 * address names, the default view, and the event's day and clock.
 */

/** The path each view has under its screen's; the screen's own path shows defaultView(). */
const VIEW_PATHS = {overview: '/seznam', timeline: '/harmonogram', choice: '/vyber', list: '/moje'};

export function clampZoom(value, min, max) {
	return Math.min(Math.max(value, min), max);
}

/**
 * The scrollLeft that keeps the moment under `anchor` (px from the box's left edge) where
 * it is when the hour goes from `from` to `to` px wide. The anchor's distance into the
 * time axis grows with the scale, so scrollLeft has to grow with it; the stage column is
 * pinned over the axis, so it is not part of it.
 */
export function zoomScroll(scrollLeft, anchor, stageWidth, from, to) {
	let timeX = Math.max(scrollLeft + anchor - stageWidth, 0);
	timeX *= to / from;
	return Math.max(stageWidth + timeX - anchor, 0);
}

/**
 * How much room one hour has to have for its label to be worth drawing, from the widest
 * rendered label: 5px is .tl-tick's own padding before the text, 14px the gap that keeps
 * two labels clearly apart rather than merely not touching. That lands the threshold at
 * 61px for Montserrat and 54px for themix — so both events still label every hour at the
 * 64px step and both thin at the 51px one below it, which is where a label and its
 * neighbour come within 5px of colliding. 64 while nothing has been measured.
 */
export function tickThreshold(widestLabelPx) {
	return widestLabelPx > 0 ? widestLabelPx + 19 : 64;
}

/**
 * Below the threshold only every second hour keeps its text. One step is enough: at the
 * 40px floor that leaves 80px between labels, twice what a label needs, so a third step
 * would thin the axis for no gain.
 */
export function hourStep(hourWidth, reach) {
	return hourWidth >= reach ? '1' : '2';
}

/** The hours from the axis' start to `ms`, as the --now-offset string (four decimals). */
export function nowOffset(ms, axisStartMs) {
	return ((ms - axisStartMs) / 3600000).toFixed(4);
}

/** Whether `ms` is inside [start, end): the start counts, the end does not. */
export function holdsNow(ms, startIso, endIso) {
	const start = Date.parse(startIso);
	const end = Date.parse(endIso);
	return ms >= start && ms < end;
}

/** The scrollLeft that puts now (`offsetHours` into the axis) a third of the way into the visible hours. */
export function landingScroll(offsetHours, hourWidth, clientWidth, stageWidth) {
	return Math.max(offsetHours * hourWidth - (clientWidth - stageWidth) / 3, 0);
}

/** The strip's scrollLeft that brings a chip at `left`, `width` wide, into view; null when it is in view already. */
export function chipScroll(left, width, scrollLeft, clientWidth) {
	const right = left + width;
	if (left < scrollLeft) {
		return left;
	}
	if (right > scrollLeft + clientWidth) {
		return right - clientWidth;
	}
	return null;
}

/**
 * Můj program's marks, one per item ({start, end, day}): 'running' for what is running,
 * 'next' for the next thing to start — only on the day that is today, so a list read the
 * evening before shows nothing — and null for the rest.
 */
export function listMarks(items, ms, todayKey) {
	let next = false;
	return items.map(item => {
		if (holdsNow(ms, item.start, item.end)) {
			return 'running';
		}
		if (Date.parse(item.start) > ms && !next && item.day === todayKey) {
			next = true;
			return 'next';
		}
		return null;
	});
}

/**
 * The deep link into one programme, the open sheet's address: #section-<s>-program-<id> as
 * {section, id}; null for any other hash.
 */
export function hashTarget(hash) {
	const matches = hash.match(/^#section-(\d+)-program-(\d+)$/);
	if (matches) {
		return {section: Number(matches[1]), id: Number(matches[2])};
	}
	return null;
}

/** The key of the block on Výběr that `hash` names, `#blok-<YmdHi>`; null for any other hash. */
export function blockTarget(hash) {
	const matches = hash.match(/^#(blok-\d+)$/);

	return matches ? matches[1] : null;
}

/**
 * The timeline page a Harmonogram chip's address names: `?den=20260917` as "page-20260917",
 * the page's key (the server's ShowAction reads the same query); null when the query has no
 * eight-digit `den`.
 */
export function denPage(search) {
	const den = new URLSearchParams(search).get('den');

	return den !== null && /^\d{8}$/.test(den) ? 'page-' + den : null;
}

/**
 * The two old Moje hashes, which still land on Moje: #muj-program (where a login from the
 * list's own form landed) as {id: null}, #muj-program-<id> (Domů's card, before the sheet had
 * an address) as {id}; null for any other hash.
 */
export function legacyTarget(hash) {
	if (hash === '#muj-program') {
		return {id: null};
	}
	const matches = hash.match(/^#muj-program-(\d+)$/);
	if (matches) {
		return {id: Number(matches[1])};
	}
	return null;
}

/**
 * The view the address `pathname` names on the Program screen `screen` (VIEW_PATHS); null
 * for the screen's own path, which names none (defaultView() decides), for any other path,
 * and for a root that is in no screen.
 */
export function viewFromPath(pathname, screen) {
	if (!screen) {
		return null;
	}
	const view = Object.keys(VIEW_PATHS).find(key => screen + VIEW_PATHS[key] === pathname);

	return view === undefined ? null : view;
}

/** The address of `view` on the Program screen `screen`, the inverse of viewFromPath(). */
export function viewPath(view, screen) {
	// a string only for one of the views: an inherited key (toString) is a function
	const path = VIEW_PATHS[view];

	return screen + (typeof path === 'string' ? path : '');
}

/**
 * The view the screen's own path shows at `nowMs`: Výběr until the event starts
 * (`startIso`, the first day at 00:00 in Prague; none for an event without dates) when the
 * event has blocks to choose from, else Harmonogram. App\Module\Programs\DefaultView is
 * the same rule on the server's clock.
 */
export function defaultView(nowMs, startIso, hasChoice) {
	return hasChoice && startIso && nowMs < Date.parse(startIso) ? 'choice' : 'timeline';
}

let dayFormat = null;

/**
 * "20260917" for the event's calendar day of `ms`, matching the day keys. Built from the
 * parts rather than from a locale's printed order, which no locale promises to keep.
 */
export function formatDay(ms) {
	try {
		dayFormat = dayFormat || new Intl.DateTimeFormat('en-US', {timeZone: 'Europe/Prague', year: 'numeric', month: '2-digit', day: '2-digit'});
		const parts = {};
		dayFormat.formatToParts(ms).forEach(part => {
			parts[part.type] = part.value;
		});
		return parts.year + parts.month + parts.day;
	} catch (_e) {
		const d = new Date(ms);
		return String(d.getFullYear()) + String(d.getMonth() + 1).padStart(2, '0') + String(d.getDate()).padStart(2, '0');
	}
}

let nowFormat = null;

/** "14:05", the now-line's label, on the event's clock. */
export function formatNow(ms) {
	try {
		nowFormat = nowFormat || new Intl.DateTimeFormat('cs-CZ', {timeZone: 'Europe/Prague', hour: '2-digit', minute: '2-digit', hour12: false});
		return nowFormat.format(ms);
	} catch (_e) {
		// no Intl time zone support: the phone's own clock is the best there is
		const d = new Date(ms);
		return String(d.getHours()).padStart(2, '0') + ':' + String(d.getMinutes()).padStart(2, '0');
	}
}
