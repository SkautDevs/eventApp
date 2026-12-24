import {emitScreenShown} from '/js/events.js';
import {galleryIndex} from '/js/programs/gallery.js';
import {init} from '/js/programs/index.js';
import {
	blockTarget,
	chipScroll,
	clampZoom,
	defaultView,
	denPage,
	formatDay,
	formatNow,
	hashTarget,
	holdsNow,
	hourStep,
	landingScroll,
	legacyTarget,
	listMarks,
	nowOffset,
	tickThreshold,
	viewFromPath,
	viewPath,
	zoomScroll,
} from '/js/programs/maths.js';
import {assert, test} from './harness.js';

test('clampZoom keeps the hour between the bounds', () => {
	assert.equal(clampZoom(10, 40, 160), 40);
	assert.equal(clampZoom(200, 40, 160), 160);
	assert.equal(clampZoom(80, 40, 160), 80);
});

test('zoomScroll keeps the moment under the anchor where it is', () => {
	assert.equal(zoomScroll(0, 200, 96, 80, 100), Math.max(96 + (Math.max(0 + 200 - 96, 0) * 100) / 80 - 200, 0));
	assert.equal(zoomScroll(0, 200, 96, 80, 100), 26);
	// an anchor over the stage column is at the axis' start, and the scroll never goes negative
	assert.equal(zoomScroll(0, 50, 96, 80, 100), 46);
	assert.equal(zoomScroll(0, 200, 96, 100, 10), 0);
});

test('tickThreshold is the widest label plus 19, or 64 when nothing measured', () => {
	assert.equal(tickThreshold(45), 64);
	assert.equal(tickThreshold(0), 64);
	assert.equal(tickThreshold(42.5), 61.5);
});

test('hourStep labels every hour from the threshold up, every second one below it', () => {
	assert.equal(hourStep(64, 64), '1');
	assert.equal(hourStep(63.9, 64), '2');
});

test('nowOffset is the hours into the axis, to four decimals', () => {
	const start = Date.parse('2026-09-17T08:00:00+02:00');
	assert.equal(nowOffset(start + 90 * 60000, start), '1.5000');
	assert.equal(nowOffset(start + 60000, start), '0.0167');
});

test('holdsNow includes the start and excludes the end', () => {
	const start = '2026-09-17T08:00:00+02:00';
	const end = '2026-09-17T09:00:00+02:00';
	assert.equal(holdsNow(Date.parse(start), start, end), true);
	assert.equal(holdsNow(Date.parse(end) - 1, start, end), true);
	assert.equal(holdsNow(Date.parse(end), start, end), false);
	assert.equal(holdsNow(Date.parse(start), undefined, undefined), false);
});

test('landingScroll puts now a third of the way into the visible hours', () => {
	assert.equal(landingScroll(3, 80, 412, 96), Math.max(240 - (412 - 96) / 3, 0));
	assert.equal(landingScroll(0.5, 80, 412, 96), 0);
});

test('chipScroll brings the chip into the strip, and says null when it is already there', () => {
	assert.equal(chipScroll(10, 50, 40, 200), 10);
	assert.equal(chipScroll(220, 50, 40, 200), 70);
	assert.equal(chipScroll(60, 50, 40, 200), null);
});

test('listMarks marks what runs and the next start of today only', () => {
	const ms = Date.parse('2026-09-17T10:00:00+02:00');
	const today = 'day-20260917';
	const items = [
		{start: '2026-09-17T09:00:00+02:00', end: '2026-09-17T11:00:00+02:00', day: today},
		{start: '2026-09-17T08:00:00+02:00', end: '2026-09-17T09:00:00+02:00', day: today},
		{start: '2026-09-17T12:00:00+02:00', end: '2026-09-17T13:00:00+02:00', day: today},
		{start: '2026-09-17T14:00:00+02:00', end: '2026-09-17T15:00:00+02:00', day: today},
		{start: '2026-09-18T09:00:00+02:00', end: '2026-09-18T10:00:00+02:00', day: 'day-20260918'},
	];
	assert.deepEqual(listMarks(items, ms, today), ['running', null, 'next', null, null]);
	// the evening before, nothing is next
	assert.deepEqual(listMarks(items.slice(4), ms, today), [null]);
});

test('hashTarget reads the section deep link and nothing else', () => {
	assert.deepEqual(hashTarget('#section-2-program-7'), {section: 2, id: 7});
	assert.equal(hashTarget('#muj-program-7'), null);
	assert.equal(hashTarget('#den-20260916'), null);
	assert.equal(hashTarget(''), null);
});

test('blockTarget reads the hash of a block on Výběr and nothing else', () => {
	assert.equal(blockTarget('#blok-202705200900'), 'blok-202705200900');
	assert.equal(blockTarget('#blok-'), null);
	assert.equal(blockTarget('#blok-202705200900x'), null);
	assert.equal(blockTarget('#section-2-program-7'), null);
	assert.equal(blockTarget(''), null);
});

test('denPage reads an eight-digit den and nothing else', () => {
	assert.equal(denPage('?den=20260917'), 'page-20260917');
	assert.equal(denPage('?x=1&den=20260917'), 'page-20260917');
	assert.equal(denPage(''), null);
	assert.equal(denPage('?den='), null);
	assert.equal(denPage('?den=2026091'), null);
	assert.equal(denPage('?den=page-20260917'), null);
	assert.equal(denPage('?den%5B%5D=20260917'), null);
});

test('legacyTarget reads the two old Moje hashes', () => {
	assert.deepEqual(legacyTarget('#muj-program'), {id: null});
	assert.deepEqual(legacyTarget('#muj-program-7'), {id: 7});
	assert.equal(legacyTarget('#section-2-program-7'), null);
});

test('viewFromPath reads the four view addresses of one screen, and no view off the bare one', () => {
	assert.equal(viewFromPath('/k/programy/seznam', '/k/programy'), 'overview');
	assert.equal(viewFromPath('/k/programy/harmonogram', '/k/programy'), 'timeline');
	assert.equal(viewFromPath('/k/programy/vyber', '/k/programy'), 'choice');
	assert.equal(viewFromPath('/k/programy/moje', '/k/programy'), 'list');
	assert.equal(viewFromPath('/k/programy', '/k/programy'), null);
	assert.equal(viewFromPath('/k/programy/prehled', '/k/programy'), null);
	assert.equal(viewFromPath('/k/mapa', '/k/programy'), null);
	assert.equal(viewFromPath('/seznam', ''), null);
});

test('defaultView is the choice until the event starts, then the timeline', () => {
	const start = '2027-05-19T00:00:00+02:00';
	const at = Date.parse(start);
	assert.equal(defaultView(at - 1, start, true), 'choice');
	assert.equal(defaultView(at, start, true), 'timeline');
	assert.equal(defaultView(at + 86400000, start, true), 'timeline');
	assert.equal(defaultView(at - 1, start, false), 'timeline');
	// an event without dates
	assert.equal(defaultView(at, null, true), 'timeline');
	assert.equal(defaultView(at, undefined, true), 'timeline');
});

test('viewPath is its inverse', () => {
	assert.equal(viewPath('overview', '/k/programy'), '/k/programy/seznam');
	assert.equal(viewPath('timeline', '/k/programy'), '/k/programy/harmonogram');
	assert.equal(viewPath('choice', '/k/programy'), '/k/programy/vyber');
	assert.equal(viewPath('list', '/k/programy'), '/k/programy/moje');
	['overview', 'timeline', 'choice', 'list'].forEach(view => {
		assert.equal(viewFromPath(viewPath(view, '/k/programy'), '/k/programy'), view);
	});
});

test('a view whose container is missing falls back to the default', () => {
	const host = document.createElement('div');
	host.innerHTML =
		'<div data-pg-root data-view="choice" data-default-view="timeline" data-pg-event="none">' +
		'<div role="tablist"><a role="tab" href="#pg-test-timeline" data-pg-view="timeline">Harmonogram</a></div></div>';
	document.body.appendChild(host);
	try {
		const root = host.querySelector('[data-pg-root]');
		init(root);
		assert.equal(root.dataset.view, 'timeline');
		assert.equal(root.querySelector('[data-pg-view="timeline"]').getAttribute('aria-selected'), 'true');
	} finally {
		host.remove();
	}
});

test('formatDay and formatNow read the Prague day and clock, not UTC', () => {
	// 23:30 UTC on the 17th is 01:30 on the 18th in Prague
	const ms = Date.parse('2026-09-17T23:30:00Z');
	assert.equal(formatDay(ms), '20260918');
	assert.equal(formatNow(ms), '01:30');
});

test('two Program screens in one page do not share their state', () => {
	const tree = slug =>
		'<div data-pg-root data-view="timeline" data-pg-event="' +
		slug +
		'">' +
		'<div role="tablist"><a role="tab" href="#pg-test-overview" data-pg-view="overview">Seznam</a>' +
		'<a role="tab" href="#pg-test-timeline" data-pg-view="timeline">Harmonogram</a></div></div>';
	const host = document.createElement('div');
	host.innerHTML = tree('first') + tree('second');
	document.body.appendChild(host);
	try {
		const [first, second] = host.querySelectorAll('[data-pg-root]');
		init(first);
		init(second);
		assert.equal(first.dataset.pgReady, '1');
		assert.equal(second.dataset.pgReady, '1');
		const address = location.href;
		first.querySelector('[data-pg-view="overview"]').click();
		assert.equal(first.dataset.view, 'overview');
		assert.equal(second.dataset.view, 'timeline');
		assert.equal(second.querySelector('[data-pg-view="timeline"]').getAttribute('aria-selected'), 'true');
		// the shown view's pill is the current page, and only that one
		assert.equal(first.querySelector('[data-pg-view="overview"]').getAttribute('aria-current'), 'page');
		assert.equal(first.querySelector('[data-pg-view="timeline"]').hasAttribute('aria-current'), false);
		assert.equal(second.querySelector('[data-pg-view="timeline"]').getAttribute('aria-current'), 'page');
		// a root in no screen has no address of its own to push, and the link was not followed
		assert.equal(location.href, address);
	} finally {
		host.remove();
	}
});

test('a plain click or Space on a link acts, a modified click is left to the browser', () => {
	const host = document.createElement('div');
	host.innerHTML =
		'<div data-pg-root data-view="timeline" data-pg-event="links">' +
		'<div role="tablist"><a role="tab" href="#pg-test-overview" data-pg-view="overview">Seznam</a>' +
		'<a role="tab" href="#pg-test-timeline" data-pg-view="timeline">Harmonogram</a></div></div>';
	document.body.appendChild(host);
	// after the root's listener: records what it left, then keeps the test page where it is
	const prevented = [];
	const record = event => {
		prevented.push(event.defaultPrevented);
		event.preventDefault();
	};
	document.addEventListener('click', record);
	try {
		const root = host.querySelector('[data-pg-root]');
		init(root);
		const overview = root.querySelector('[data-pg-view="overview"]');
		const timeline = root.querySelector('[data-pg-view="timeline"]');

		overview.dispatchEvent(new MouseEvent('click', {bubbles: true, cancelable: true, ctrlKey: true}));
		assert.equal(prevented.pop(), false);
		assert.equal(root.dataset.view, 'timeline');

		overview.dispatchEvent(new MouseEvent('click', {bubbles: true, cancelable: true}));
		assert.equal(prevented.pop(), true);
		assert.equal(root.dataset.view, 'overview');

		const space = new KeyboardEvent('keydown', {key: ' ', bubbles: true, cancelable: true});
		timeline.dispatchEvent(space);
		assert.equal(space.defaultPrevented, true);
		assert.equal(prevented.pop(), true);
		assert.equal(root.dataset.view, 'timeline');
	} finally {
		document.removeEventListener('click', record);
		host.remove();
	}
});

test('a day chip is a link: a plain click or Space switches the page, a modified click is left to the browser', () => {
	const host = document.createElement('div');
	host.innerHTML =
		'<div data-pg-root data-view="timeline" data-pg-event="chips">' +
		'<div class="days" data-pg-days="timeline">' +
		'<a class="day-chip" href="?den=20260916" data-key="page-20260916" data-pg-page="page-20260916" data-pg-kind="timeline" aria-current="true">st</a>' +
		'<a class="day-chip" href="?den=20260917" data-key="page-20260917" data-pg-page="page-20260917" data-pg-kind="timeline" aria-current="false">čt</a></div>' +
		'<section class="tl-page is-active" data-pg-panel="timeline" data-key="page-20260916"></section>' +
		'<section class="tl-page" data-pg-panel="timeline" data-key="page-20260917"></section></div>';
	document.body.appendChild(host);
	const prevented = [];
	const record = event => {
		prevented.push(event.defaultPrevented);
		event.preventDefault();
	};
	document.addEventListener('click', record);
	try {
		const root = host.querySelector('[data-pg-root]');
		init(root);
		const [first, second] = root.querySelectorAll('.day-chip');
		const [one, two] = root.querySelectorAll('.tl-page');
		const address = location.href;

		second.dispatchEvent(new MouseEvent('click', {bubbles: true, cancelable: true, metaKey: true}));
		assert.equal(prevented.pop(), false);
		assert.equal(two.classList.contains('is-active'), false);

		second.dispatchEvent(new MouseEvent('click', {bubbles: true, cancelable: true}));
		assert.equal(prevented.pop(), true);
		assert.equal(two.classList.contains('is-active'), true);
		assert.equal(one.classList.contains('is-active'), false);
		assert.equal(second.getAttribute('aria-current'), 'true');
		// the chip switched the page without a URL change
		assert.equal(location.href, address);

		const space = new KeyboardEvent('keydown', {key: ' ', bubbles: true, cancelable: true});
		first.dispatchEvent(space);
		assert.equal(space.defaultPrevented, true);
		assert.equal(prevented.pop(), true);
		assert.equal(one.classList.contains('is-active'), true);
		assert.equal(first.getAttribute('aria-current'), 'true');
	} finally {
		document.removeEventListener('click', record);
		host.remove();
	}
});

test('the now mark skips a gap', () => {
	const clock = window.pgClock;
	window.pgClock = () => Date.parse('2027-05-20T10:00:00+02:00');
	const item = (key, classes, start, end) =>
		`<article class="${classes}" data-key="${key}" data-start="2027-05-20T${start}:00+02:00" data-end="2027-05-20T${end}:00+02:00"></article>`;
	const host = document.createElement('div');
	host.innerHTML =
		'<div data-pg-root data-view="list" data-pg-event="gaps"><div class="view view-list"><section class="pl-day" data-key="day-20270520">' +
		item('gap-blok-1', 'pl-item pl-gap', '09:00', '12:00') +
		item('1', 'pl-item', '09:30', '10:30') +
		item('gap-blok-2', 'pl-item pl-gap', '12:30', '14:00') +
		item('2', 'pl-item', '15:00', '16:00') +
		'</section></div></div>';
	document.body.appendChild(host);
	try {
		init(host.querySelector('[data-pg-root]'));
		assert.deepEqual(
			Array.from(host.querySelectorAll('.pl-item')).map(row => row.getAttribute('data-now')),
			[null, 'running', null, 'next'],
		);
	} finally {
		window.pgClock = clock;
		host.remove();
	}
});

/** A Program screen with a gap on Moje and two folded blocks on Výběr, on the test page's own address. */
function gapScreen(screen) {
	const block = key => `<details class="vb-block" id="${key}" data-key="${key}"><summary>${key}</summary><p>x</p></details>`;
	const host = document.createElement('section');
	host.dataset.screen = screen;
	host.innerHTML =
		'<div data-pg-root data-view="list" data-pg-event="gaps">' +
		'<div class="view view-choice">' +
		block('blok-202705200900') +
		block('blok-202705201230') +
		'</div><div class="view view-list"><section class="pl-day" data-key="day-20270520"><article class="pl-item pl-gap">' +
		`<a class="pl-open" href="${screen}/vyber#blok-202705201230" data-pg-block="blok-202705201230">Vybrat program</a></article></section></div></div>`;
	document.body.appendChild(host);

	return host;
}

const openBlocks = host => Array.from(host.querySelectorAll('.vb-block[open]')).map(block => block.id);

test('a block hash opens that block on Výběr once', () => {
	const address = location.href;
	const screen = location.pathname;
	const host = gapScreen(screen);
	history.replaceState(history.state, '', screen + '/vyber#blok-202705200900');
	try {
		init(host.querySelector('[data-pg-root]'));
		assert.equal(host.querySelector('[data-pg-root]').dataset.view, 'choice');
		assert.deepEqual(openBlocks(host), ['blok-202705200900']);
		assert.equal(location.pathname + location.hash, screen + '/vyber', 'the hash is used up');

		host.querySelector('.vb-block').open = false;
		emitScreenShown(host);
		assert.deepEqual(openBlocks(host), [], 'a block the reader folded stays folded');

		history.replaceState(history.state, '', screen + '/moje#blok-202705200900');
		emitScreenShown(host);
		assert.deepEqual(openBlocks(host), []);
	} finally {
		history.replaceState(null, '', address);
		host.remove();
	}
});

test('a gap leads to its block: a plain click or Space opens it on Výběr, a modified click is left to the browser', () => {
	const address = location.href;
	const screen = location.pathname;
	const host = gapScreen(screen);
	history.replaceState(history.state, '', screen + '/moje');
	const prevented = [];
	const record = event => {
		prevented.push(event.defaultPrevented);
		event.preventDefault();
	};
	document.addEventListener('click', record);
	try {
		const root = host.querySelector('[data-pg-root]');
		init(root);
		const link = root.querySelector('a[data-pg-block]');
		const length = history.length;

		link.dispatchEvent(new MouseEvent('click', {bubbles: true, cancelable: true, ctrlKey: true}));
		assert.equal(prevented.pop(), false);
		assert.equal(root.dataset.view, 'list');

		link.dispatchEvent(new MouseEvent('click', {bubbles: true, cancelable: true}));
		assert.equal(prevented.pop(), true);
		assert.equal(root.dataset.view, 'choice');
		assert.equal(location.pathname + location.hash, screen + '/vyber');
		assert.deepEqual(history.state, {screen, pgView: 'choice'});
		assert.equal(history.length, length + 1);
		assert.deepEqual(openBlocks(host), ['blok-202705201230']);
		assert.equal(document.activeElement, host.querySelector('#blok-202705201230 > summary'));

		const space = new KeyboardEvent('keydown', {key: ' ', bubbles: true, cancelable: true});
		link.dispatchEvent(space);
		assert.equal(space.defaultPrevented, true);
		assert.equal(prevented.pop(), true);
	} finally {
		document.removeEventListener('click', record);
		history.replaceState(null, '', address);
		host.remove();
	}
});

test('galleryIndex follows the strip and stays in range', () => {
	assert.equal(galleryIndex(0, 300, 3), 0);
	assert.equal(galleryIndex(149, 300, 3), 0);
	assert.equal(galleryIndex(151, 300, 3), 1);
	assert.equal(galleryIndex(900, 300, 3), 2);
	assert.equal(galleryIndex(-20, 300, 3), 0);
	assert.equal(galleryIndex(50, 0, 3), 0);
});
