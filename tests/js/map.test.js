import {emitScreenHidden, emitScreenMorphed, emitScreenShown} from '/js/events.js';
import {accuracyPercent, mayAskAgain, planPosition, quietPlan, setupLocate} from '/js/map/locate.js';
import {centredEmbed, centreScroll, PLACE_ZOOM, placeFromSearch, setupPlace} from '/js/map/place.js';
import {clampZoom, planScroll} from '/js/map/plan.js';
import {mapViewFromPath, mapViewPath, openingView, setupViews} from '/js/map/views.js';
import {assert, test} from './harness.js';

test('clampZoom keeps the plan between 1× and 6× its box', () => {
	assert.equal(clampZoom(0.5), 1);
	assert.equal(clampZoom(9), 6);
	assert.equal(clampZoom(2.5), 2.5);
});

test('planScroll keeps the anchor where it is', () => {
	assert.deepEqual(planScroll(0, 0, 100, 50, 1, 1.4), {left: 40, top: 20});
});

test('planScroll never scrolls past the start', () => {
	assert.deepEqual(planScroll(0, 0, 100, 50, 1.4, 1), {left: 0, top: 0});
});

test("openingView is the plan offline and the path's view otherwise", () => {
	assert.equal(openingView(false, 'google'), 'plan');
	assert.equal(openingView(true, 'plan'), 'plan');
	assert.equal(openingView(true, 'google'), 'google');
	assert.equal(openingView(true, null), 'google');
});

test('mapViewFromPath reads the two addresses', () => {
	assert.equal(mapViewFromPath('/o/mapa', '/o/mapa'), 'google');
	assert.equal(mapViewFromPath('/o/mapa/plan', '/o/mapa'), 'plan');
	assert.equal(mapViewFromPath('/o/nastenka', '/o/mapa'), null);
});

test('mapViewPath is the inverse of mapViewFromPath', () => {
	assert.equal(mapViewPath('google', '/o/mapa'), '/o/mapa');
	assert.equal(mapViewPath('plan', '/o/mapa'), '/o/mapa/plan');
});

test('a pill is a link: a plain click or Space switches the view, a modified click is left to the browser', () => {
	const host = document.createElement('div');
	host.innerHTML =
		'<div data-map-root data-view="google">' +
		'<div role="tablist"><a role="tab" href="#map-test-google" data-map-view="google" aria-current="page">Mapa</a>' +
		'<a role="tab" href="#map-test-plan" data-map-view="plan">Plán</a></div></div>';
	document.body.appendChild(host);
	// after the root's listener: records what it left, then keeps the test page where it is
	const prevented = [];
	const record = event => {
		prevented.push(event.defaultPrevented);
		event.preventDefault();
	};
	document.addEventListener('click', record);
	try {
		const root = host.querySelector('[data-map-root]');
		setupViews(root, {apply() {}, zoom: () => 1});
		const pills = Array.from(root.querySelectorAll('[role="tab"]'));
		// offline the wiring opens on the plan, so the test starts from whichever is shown
		const from = root.dataset.view;
		const [shown, other] = from === 'google' ? pills : pills.reverse();
		const address = location.href;

		other.dispatchEvent(new MouseEvent('click', {bubbles: true, cancelable: true, ctrlKey: true}));
		assert.equal(prevented.pop(), false);
		assert.equal(root.dataset.view, from);

		other.dispatchEvent(new MouseEvent('click', {bubbles: true, cancelable: true}));
		assert.equal(prevented.pop(), true);
		assert.equal(root.dataset.view, other.dataset.mapView);
		assert.equal(other.getAttribute('aria-selected'), 'true');
		assert.equal(other.getAttribute('aria-current'), 'page');
		assert.equal(shown.getAttribute('aria-selected'), 'false');
		assert.equal(shown.hasAttribute('aria-current'), false);
		// a root in no screen has no address of its own to push, and the link was not followed
		assert.equal(location.href, address);

		const space = new KeyboardEvent('keydown', {key: ' ', bubbles: true, cancelable: true});
		shown.dispatchEvent(space);
		assert.equal(space.defaultPrevented, true);
		assert.equal(prevented.pop(), true);
		assert.equal(root.dataset.view, from);
		assert.equal(shown.getAttribute('aria-current'), 'page');
		assert.equal(other.hasAttribute('aria-current'), false);
	} finally {
		document.removeEventListener('click', record);
		host.remove();
	}
});

test('placeFromSearch takes only a plain positive id', () => {
	assert.equal(placeFromSearch('?misto=7'), 7);
	assert.equal(placeFromSearch('?x=1&misto=12'), 12);
	assert.equal(placeFromSearch(''), null);
	assert.equal(placeFromSearch('?misto=007'), null);
	assert.equal(placeFromSearch('?misto=abc'), null);
	assert.equal(placeFromSearch('?misto=1234567890'), null);
});

test('centredEmbed matches the server', () => {
	assert.equal(centredEmbed('https://x/embed?mid=a', '50.340847', '15.935361'), 'https://x/embed?mid=a&ll=50.340847,15.935361&z=18');
	assert.equal(centredEmbed('https://x/embed', '1.000000', '2.000000'), 'https://x/embed?ll=1.000000,2.000000&z=18');
});

test('centreScroll centres and stays inside the canvas', () => {
	assert.deepEqual(centreScroll(500, 400, 200, 100, 1000, 800), {left: 400, top: 350});
	assert.deepEqual(centreScroll(10, 10, 200, 100, 1000, 800), {left: 0, top: 0});
	assert.deepEqual(centreScroll(995, 795, 200, 100, 1000, 800), {left: 800, top: 700});
	assert.deepEqual(centreScroll(50, 50, 200, 100, 150, 80), {left: 0, top: 0});
});

test('a place opens the plan at 250 %', () => {
	assert.equal(PLACE_ZOOM, 2.5);
});

test('setupViews tells onView every view it sets, a re-assert on a morph included', () => {
	const host = document.createElement('div');
	host.innerHTML = '<div data-map-root data-view="plan"></div>';
	document.body.appendChild(host);
	try {
		const seen = [];
		setupViews(host.firstChild, {apply() {}, zoom: () => 1}, view => seen.push(view));
		assert.deepEqual(seen, ['plan']);
		emitScreenMorphed(host);
		assert.deepEqual(seen, ['plan', 'plan']);
	} finally {
		host.remove();
	}
});

test('an address of Místa without misto hides every marker and puts the iframe back on its embed', () => {
	const host = document.createElement('div');
	host.innerHTML =
		'<section data-screen="' +
		location.pathname +
		'"><div data-map-root data-view="google">' +
		'<iframe data-embed="about:blank" src="about:blank?ll=1.000000,2.000000&amp;z=18"></iframe>' +
		'<div data-plan><div data-plan-canvas><span data-place="3" hidden></span><span data-place="4"></span></div></div>' +
		'</div></section>';
	document.body.appendChild(host);
	try {
		const root = host.querySelector('[data-map-root]');
		setupPlace(root, {apply() {}, zoom: () => 1}).sync();
		assert.deepEqual(
			Array.from(root.querySelectorAll('[data-place]'), marker => marker.hidden),
			[true, true],
		);
		assert.equal(root.querySelector('iframe').getAttribute('src'), 'about:blank');
	} finally {
		host.remove();
	}
});

test('a place on a plan whose image has not loaded is centred once it loads, not before', async () => {
	const host = document.createElement('div');
	host.innerHTML =
		'<section data-screen="' +
		location.pathname +
		'"><div data-map-root data-view="plan">' +
		'<div data-plan style="width: 100px; height: 100px; overflow: auto">' +
		'<div data-plan-canvas style="position: relative; width: 250px">' +
		'<img data-plan-img alt="" style="display: block; width: 100%">' +
		'<span data-place="5" style="position: absolute; left: 80%; top: 80%; width: 10px; height: 10px"></span>' +
		'</div></div></div></section>';
	document.body.appendChild(host);
	const address = location.href;
	history.replaceState(history.state, '', location.pathname + '?misto=5');
	try {
		const root = host.querySelector('[data-map-root]');
		const img = root.querySelector('[data-plan-img]');
		const box = root.querySelector('[data-plan]');
		const zooms = [];
		const place = setupPlace(root, {apply: zoom => zooms.push(zoom), restore() {}, zoom: () => 1});
		// an image without a src is complete, with no height: a marker's top would read 0
		assert.equal(img.complete, true);
		assert.equal(img.naturalHeight, 0);

		place.sync();
		assert.deepEqual(zooms, [PLACE_ZOOM]);
		assert.deepEqual([box.scrollLeft, box.scrollTop], [0, 0], 'no centring before the image loads');

		// registered after place.js's own listener, so it runs once that one has centred
		const loaded = new Promise((resolve, reject) => {
			img.addEventListener('load', resolve, {once: true});
			img.addEventListener('error', () => reject(new Error('the test image did not load')), {once: true});
		});
		img.src = 'data:image/gif;base64,R0lGODlhAQABAIAAAAAAAP///yH5BAEAAAAALAAAAAABAAEAAAIBRAA7';
		await loaded;
		// no key was set before the load, or the load's sync would have skipped the centring
		assert.ok(box.scrollLeft > 100 && box.scrollTop > 100, 'centred on the marker: ' + box.scrollLeft + ',' + box.scrollTop);

		// the key is set now: the same place is not centred again
		box.scrollLeft = 0;
		box.scrollTop = 0;
		place.sync();
		assert.deepEqual([box.scrollLeft, box.scrollTop], [0, 0], 'centred once per place');
	} finally {
		history.replaceState(history.state, '', address);
		host.remove();
	}
});

const BOUNDS = {north: 50, south: 49, west: 15, east: 16};

test('planPosition is the share of the plan, its edges inside, and null outside', () => {
	assert.deepEqual(planPosition(49.5, 15.5, BOUNDS), {x: 50, y: 50});
	assert.deepEqual(planPosition(50, 15, BOUNDS), {x: 0, y: 0});
	assert.deepEqual(planPosition(49, 16, BOUNDS), {x: 100, y: 100});
	assert.equal(planPosition(50.001, 15.5, BOUNDS), null);
	assert.equal(planPosition(48.999, 15.5, BOUNDS), null);
	assert.equal(planPosition(49.5, 16.001, BOUNDS), null);
	assert.equal(planPosition(49.5, 14.999, BOUNDS), null);
});

test("accuracyPercent is the circle's diameter in percent of the plan's width", () => {
	const percent = accuracyPercent(35.78, {north: 50.005, south: 49.995, west: 15, east: 15.01});
	assert.ok(Math.abs(percent - 10) < 0.1, String(percent));
});

/** Runs fn(root, geo) on a wired plan of BOUNDS, with the browser's geolocation, permission and visibility faked. */
async function withLocate(fn) {
	const host = document.createElement('div');
	host.innerHTML =
		'<section data-screen="/x/mapa"><div data-map-root data-view="plan">' +
		'<div data-plan data-north="50" data-south="49" data-west="15" data-east="16" style="width: 100px; height: 100px; overflow: auto">' +
		'<div data-plan-canvas style="position: relative; width: 400px; height: 400px">' +
		'<span data-plan-me-accuracy style="position: absolute" hidden></span>' +
		'<span data-plan-me style="position: absolute; width: 10px; height: 10px; margin: -5px 0 0 -5px" hidden></span></div></div>' +
		'<p data-plan-locate-status><span data-locate-says="outside" hidden></span><span data-locate-says="denied" hidden></span>' +
		'<span data-locate-says="failed" hidden></span></p><button data-plan-locate></button></div></section>';
	document.body.appendChild(host);
	const geo = {
		live: new Map(),
		started: 0,
		permission: 'granted',
		visibility: 'visible',
		watchPosition(ok, fail, options) {
			geo.started += 1;
			geo.options = options;
			geo.live.set(geo.started, {ok, fail});
			return geo.started;
		},
		clearWatch(id) {
			geo.live.delete(id);
		},
		questions: [],
		getCurrentPosition(ok, fail, options) {
			geo.questions.push({ok, fail, options});
		},
		timers: new Map(),
		/** The delays being waited for, and what runs once `ms` of them has passed. */
		waiting: () => Array.from(geo.timers.values(), timer => timer.ms),
		pass(ms) {
			Array.from(geo.timers).forEach(([id, timer]) => {
				if (timer.ms === ms) {
					geo.timers.delete(id);
					timer.fn();
				}
			});
		},
		status: new EventTarget(),
		allow(state) {
			geo.permission = state;
			geo.status.dispatchEvent(new Event('change'));
		},
		fix(latitude, longitude, accuracy = 10) {
			geo.live.forEach(watch => {
				watch.ok({coords: {latitude, longitude, accuracy}});
			});
		},
		error(code) {
			geo.live.forEach(watch => {
				watch.fail({code});
			});
		},
		show(state) {
			geo.visibility = state;
			document.dispatchEvent(new Event('visibilitychange'));
		},
	};
	const fakes = [
		[navigator, 'geolocation', () => geo],
		[navigator, 'permissions', () => ({query: () => Promise.resolve(geo.status)})],
		[window, 'isSecureContext', () => true],
		[document, 'visibilityState', () => geo.visibility],
	];
	Object.defineProperty(geo.status, 'state', {get: () => geo.permission});
	// the two long waits are the test's to pass; every shorter one is the browser's
	const {setTimeout: realSet, clearTimeout: realClear} = window;
	window.setTimeout = (fn, ms, ...args) => {
		if (!(ms >= 20000)) {
			return realSet.call(window, fn, ms, ...args);
		}
		const id = 'fake' + geo.timers.size + Math.random();
		geo.timers.set(id, {fn, ms});
		return id;
	};
	window.clearTimeout = id => {
		if (!geo.timers.delete(id)) {
			realClear.call(window, id);
		}
	};
	const originals = fakes.map(([target, name]) => Object.getOwnPropertyDescriptor(target, name));
	fakes.forEach(([target, name, get]) => {
		Object.defineProperty(target, name, {configurable: true, get});
	});
	try {
		await fn(host.querySelector('[data-map-root]'), geo, host);
	} finally {
		window.setTimeout = realSet;
		window.clearTimeout = realClear;
		host.remove();
		fakes.forEach(([target, name], i) => {
			delete target[name];
			if (originals[i]) {
				Object.defineProperty(target, name, originals[i]);
			}
		});
	}
}

const settled = () => new Promise(resolve => setTimeout(resolve, 0));
const dot = root => root.querySelector('[data-plan-me]');
const said = root => Array.from(root.querySelectorAll('[data-locate-says]:not([hidden])'), el => el.dataset.locateSays);

test('nothing is watched before a tap; the first fix centres, a later one only moves the dot, a later tap centres again', () =>
	withLocate((root, geo) => {
		const button = root.querySelector('[data-plan-locate]');
		const box = root.querySelector('[data-plan]');
		setupLocate(root).sync();
		assert.equal(geo.started, 0);
		assert.equal(button.getAttribute('aria-pressed'), 'false');

		button.click();
		assert.equal(geo.started, 1);
		assert.deepEqual(geo.options, {enableHighAccuracy: true});
		assert.equal(button.getAttribute('aria-pressed'), 'true');
		geo.fix(49.5, 15.5);
		assert.equal(dot(root).hidden, false);
		assert.equal(root.querySelector('[data-plan-me-accuracy]').hidden, false);
		assert.deepEqual([box.scrollLeft, box.scrollTop], [150, 150]);

		geo.fix(49.25, 15.75);
		assert.deepEqual([dot(root).style.left, dot(root).style.top], ['75%', '75%']);
		assert.deepEqual([box.scrollLeft, box.scrollTop], [150, 150]);
		button.click();
		assert.equal(geo.started, 1, 'the same watch');
		assert.deepEqual([box.scrollLeft, box.scrollTop], [250, 250]);
	}));

test('a reader who pans before the first fix is not pulled back', () =>
	withLocate((root, geo) => {
		setupLocate(root);
		root.querySelector('[data-plan-locate]').click();
		root.querySelector('[data-plan-canvas]').dispatchEvent(new PointerEvent('pointerdown', {bubbles: true}));
		geo.fix(49.5, 15.5);
		assert.equal(dot(root).hidden, false);
		assert.equal(root.querySelector('[data-plan]').scrollLeft, 0);
	}));

test('an old fix goes when the reader leaves the plan or the watch fails, and the status says why', () =>
	withLocate((root, geo) => {
		setupLocate(root);
		const button = root.querySelector('[data-plan-locate]');
		button.click();
		geo.fix(49.5, 15.5);
		assert.deepEqual(said(root), []);
		geo.fix(51, 15.5);
		assert.deepEqual([dot(root).hidden, said(root)], [true, ['outside']]);
		geo.fix(49.5, 15.5);
		assert.deepEqual([dot(root).hidden, said(root)], [false, []]);
		geo.error(2);
		assert.deepEqual([dot(root).hidden, said(root)], [true, ['failed']]);
		assert.equal(geo.live.size, 1, 'the watch may recover');
		button.click();
		assert.deepEqual([geo.live.size, geo.started, said(root)], [1, 2, []], 'a tap after a failure tries anew');
		geo.error(1);
		assert.deepEqual([geo.live.size, said(root), button.getAttribute('aria-pressed')], [0, ['denied'], 'false']);
	}));

test('the watch runs only while the plan is on the screen, and resumes only with the permission still granted', () =>
	withLocate(async (root, geo, host) => {
		const locate = setupLocate(root);
		root.querySelector('[data-plan-locate]').click();
		geo.fix(49.5, 15.5);

		geo.show('hidden');
		assert.deepEqual([geo.live.size, dot(root).hidden], [0, true], 'the page hidden');
		geo.show('visible');
		await settled();
		assert.equal(geo.live.size, 1);

		root.dataset.view = 'google';
		locate.sync();
		assert.equal(geo.live.size, 0, 'the other view');
		root.dataset.view = 'plan';
		locate.sync();
		await settled();
		assert.equal(geo.live.size, 1);

		const section = host.firstChild;
		section.hidden = true;
		emitScreenHidden(section);
		assert.equal(geo.live.size, 0, 'another screen');
		section.hidden = false;
		emitScreenShown(section);
		// hidden again before the browser has said whether the permission still holds
		section.hidden = true;
		emitScreenHidden(section);
		await settled();
		assert.equal(geo.live.size, 0);

		geo.permission = 'prompt';
		section.hidden = false;
		emitScreenShown(section);
		await settled();
		assert.equal(geo.live.size, 0, 'the browser would ask, and nobody tapped');
		assert.equal(root.querySelector('[data-plan-locate]').getAttribute('aria-pressed'), 'false');
	}));

test('a page that is no secure context does not offer the button', () =>
	withLocate(root => {
		Object.defineProperty(window, 'isSecureContext', {configurable: true, get: () => false});
		setupLocate(root).sync();
		assert.equal(root.querySelector('[data-plan-locate]').hidden, true);
	}));

test('quietPlan: a silent start is said after 20 s, silence after a fix is asked about after 60 s', () => {
	assert.deepEqual(quietPlan(null, 'granted'), {after: 20000, step: 'say'});
	assert.deepEqual(quietPlan(null, 'unknown'), {after: 20000, step: 'say'});
	assert.deepEqual(quietPlan(null, 'prompt'), {after: 60000, step: 'say'}, 'the reader is still being asked, or the browser never says otherwise');
	assert.deepEqual(quietPlan(null, null), {after: 60000, step: 'say'}, 'the browser has not said yet');
	assert.deepEqual(quietPlan('fix', 'prompt'), {after: 60000, step: 'ask'});
	assert.deepEqual(quietPlan('fix', null), {after: 60000, step: 'ask'});
	assert.equal(quietPlan('error', 'granted'), null, 'the message is on show already');
});

test('mayAskAgain: not once a permission the browser had given is a question again', () => {
	assert.equal(mayAskAgain(true, 'granted'), true);
	assert.equal(mayAskAgain(true, 'prompt'), false);
	assert.equal(mayAskAgain(false, 'prompt'), true, 'it said prompt all along, and the fixes prove the permission');
	assert.equal(mayAskAgain(false, 'unknown'), true);
});

test('a watch that finds nobody in 20 s says so, and its first fix still counts', () =>
	withLocate(async (root, geo) => {
		setupLocate(root);
		root.querySelector('[data-plan-locate]').click();
		await settled();
		assert.deepEqual(geo.waiting(), [20000]);
		geo.pass(20000);
		assert.deepEqual([said(root), geo.live.size, geo.waiting()], [['failed'], 1, []]);
		geo.fix(49.5, 15.5);
		assert.deepEqual([said(root), dot(root).hidden, geo.waiting()], [[], false, [60000]]);
	}));

test("the 20 s wait for the reader's answer to the permission question", () =>
	withLocate(async (root, geo) => {
		geo.permission = 'prompt';
		setupLocate(root);
		root.querySelector('[data-plan-locate]').click();
		await settled();
		assert.deepEqual([geo.started, geo.waiting()], [1, [60000]]);
		geo.allow('granted');
		assert.deepEqual(geo.waiting(), [20000]);
	}));

test('a browser that says prompt for ever still says after 60 s from the start that it found nobody', () =>
	withLocate(async (root, geo) => {
		geo.permission = 'prompt';
		setupLocate(root);
		root.querySelector('[data-plan-locate]').click();
		assert.deepEqual(geo.waiting(), [60000], 'from the start of the watch');
		const [first] = geo.timers.keys();
		await settled();
		assert.deepEqual(Array.from(geo.timers.keys()), [first], 'the word prompt does not start it anew');
		geo.pass(60000);
		assert.deepEqual([said(root), geo.live.size, geo.waiting()], [['failed'], 1, []]);
		geo.fix(49.5, 15.5);
		assert.deepEqual([said(root), dot(root).hidden], [[], false]);
		geo.pass(60000);
		assert.equal(geo.questions.length, 1, 'its fixes prove the permission');
	}));

test('a permission that ended is not asked for again without a tap', () =>
	withLocate(async (root, geo) => {
		setupLocate(root);
		root.querySelector('[data-plan-locate]').click();
		await settled();
		geo.fix(49.5, 15.5);
		geo.allow('prompt');
		geo.pass(60000);
		assert.deepEqual([geo.questions.length, dot(root).hidden, said(root), geo.live.size], [0, true, ['failed'], 1]);
		geo.fix(49.5, 15.5);
		assert.deepEqual([dot(root).hidden, said(root)], [false, []]);
	}));

test('a browser that cannot say anything about the permission starts the 20 s at once', () =>
	withLocate(async (root, geo) => {
		Object.defineProperty(navigator, 'permissions', {configurable: true, get: () => undefined});
		setupLocate(root);
		root.querySelector('[data-plan-locate]').click();
		await settled();
		assert.deepEqual(geo.waiting(), [20000]);
	}));

test('fixes that stop are asked about once: a fix keeps the dot, a failure takes it away', () =>
	withLocate(async (root, geo) => {
		setupLocate(root);
		const button = root.querySelector('[data-plan-locate]');
		button.click();
		geo.fix(49.5, 15.5);
		await settled();
		assert.deepEqual(geo.waiting(), [60000], 'the permission said later does not start the 20 s');
		geo.pass(60000);
		assert.equal(geo.questions.length, 1);
		assert.deepEqual(geo.questions[0].options, {enableHighAccuracy: true, maximumAge: 0, timeout: 20000});
		assert.deepEqual([dot(root).hidden, geo.waiting()], [false, []]);
		geo.questions[0].ok({coords: {latitude: 49.5, longitude: 15.5, accuracy: 10}});
		assert.deepEqual([dot(root).hidden, said(root), geo.waiting()], [false, [], [60000]]);

		geo.pass(60000);
		geo.questions[1].fail({code: 3});
		assert.deepEqual([dot(root).hidden, root.querySelector('[data-plan-me-accuracy]').hidden, said(root)], [true, true, ['failed']]);
		assert.deepEqual([geo.live.size, geo.waiting()], [1, []]);
		geo.fix(49.5, 15.5);
		assert.deepEqual([dot(root).hidden, said(root)], [false, []]);

		// the watch speaks before the question does: the older failure is not taken
		geo.pass(60000);
		geo.fix(49.5, 15.6);
		geo.questions[2].fail({code: 3});
		assert.deepEqual([dot(root).hidden, said(root)], [false, []]);

		geo.pass(60000);
		geo.questions[3].fail({code: 1});
		assert.deepEqual([dot(root).hidden, said(root), geo.live.size, button.getAttribute('aria-pressed')], [true, ['denied'], 0, 'false']);
	}));

test('nothing outlives the watch: no timer, no late answer, no late permission', () =>
	withLocate(async (root, geo) => {
		const locate = setupLocate(root);
		const button = root.querySelector('[data-plan-locate]');
		const leave = () => {
			root.dataset.view = 'google';
			locate.sync();
		};
		button.click();
		geo.fix(49.5, 15.5);
		geo.pass(60000);
		const [question] = geo.questions;
		const late = Array.from(geo.live.values())[0];
		leave();
		question.ok({coords: {latitude: 49.5, longitude: 15.5, accuracy: 10}});
		late.ok({coords: {latitude: 49.5, longitude: 15.5, accuracy: 10}});
		question.fail({code: 3});
		late.fail({code: 1});
		await settled();
		assert.deepEqual([dot(root).hidden, said(root), geo.waiting(), geo.live.size], [true, [], [], 0]);
		assert.equal(button.getAttribute('aria-pressed'), 'true', 'a late refusal is not taken either');

		root.dataset.view = 'plan';
		locate.sync();
		await settled();
		assert.deepEqual(geo.waiting(), [20000]);
		leave();
		assert.deepEqual(geo.waiting(), []);

		geo.permission = 'prompt';
		root.dataset.view = 'plan';
		button.click();
		await settled();
		leave();
		geo.allow('granted');
		assert.deepEqual([geo.waiting(), geo.live.size], [[], 0]);
	}));
