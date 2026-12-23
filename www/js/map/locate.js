/**
 * Kde jsem: the reader's own position on the plan, a dot and the circle of its accuracy.
 *
 * - The browser asks for the permission only after the reader's tap. The first fix after a
 *   tap centres the plan on the dot, unless the reader has moved the plan since; a later
 *   fix only moves the dot, and a later tap centres again.
 *   A fix not yet come when the plan was left still centres it when the watch goes on.
 * - The watch lives while the plan is on the screen. Another view, another screen or a
 *   hidden page ends it and takes the dot away, so an old fix is never shown as current;
 *   coming back starts it again, without a tap, only while the permission still holds. A
 *   new document starts without it.
 * - Silence is not taken for a position: a watch that finds nobody in 20 s says so, and one
 *   that goes quiet for 60 s after a fix is asked once more (quietPlan()). Every timer and
 *   every answer still awaited ends with the watch.
 * - The position stays here: it is written to the two elements' style and nowhere else, no
 *   request, no storage, no log.
 *
 * The dot, the circle and the messages are the server's markup, hidden; their `hidden` is the
 * script's (data-morph-keep) and their style and the button's aria-pressed are attributes the
 * server never writes, so a morph leaves all of them alone.
 */

import {onScreenHidden, onScreenShown} from '../events.js';
import {setAttr} from '../ui/dom.js';
import {centreOn} from './place.js';

/** Metres in one degree of longitude on the equator. */
const DEGREE = 111320;

/** GeolocationPositionError.PERMISSION_DENIED */
const DENIED = 1;

/**
 * How long a watch may find nobody before the reader is told, the same while the permission
 * question may still be open, and how long it may be silent after a fix.
 */
const FIRST_FIX = 20000;
const FIRST_FIX_ASKED = 60000;
const NEXT_FIX = 60000;

/**
 * What to do about a watch that says nothing more: `{after, step}`, milliseconds and `say` (no
 * position was found) or `ask` (once more, for a phone lying still has nothing new to report);
 * null for nothing. `heard` is the watch's last answer, `fix`, `error` or null for none yet;
 * `permission` the browser's word on it, `unknown` when it has none and null while it is asked.
 * While the browser says `prompt` the reader may still be at the question, so they get longer,
 * but not for ever: a browser may go on saying it after they have allowed the position.
 */
export function quietPlan(heard, permission) {
	if (heard === 'fix') {
		return {after: NEXT_FIX, step: 'ask'};
	}
	if (heard === 'error') {
		return null;
	}

	return {after: permission === null || permission === 'prompt' ? FIRST_FIX_ASKED : FIRST_FIX, step: 'say'};
}

/**
 * Whether a watch gone silent may be asked about: not when the permission the browser had
 * `granted` in it is a question again, for then the browser would ask without a tap. One that
 * has said `prompt` all along may be asked, since the fixes prove the permission.
 */
export function mayAskAgain(granted, permission) {
	return !(granted && permission === 'prompt');
}

/** The browser's PermissionStatus for the position, or null when it cannot say. */
function permissionStatus() {
	return navigator.permissions ? navigator.permissions.query({name: 'geolocation'}).catch(() => null) : Promise.resolve(null);
}

/** Where (lat, lng) falls on the plan, in percent of its width and height as App\Event\PlanBounds has it; null off the plan. */
export function planPosition(lat, lng, {north, south, west, east}) {
	if (lat < south || lat > north || lng < west || lng > east) {
		return null;
	}

	return {x: ((lng - west) / (east - west)) * 100, y: ((north - lat) / (north - south)) * 100};
}

/** The diameter, in percent of the plan's width, of a circle `metres` in radius. */
export function accuracyPercent(metres, {north, south, west, east}) {
	const latitude = ((north + south) / 2) * (Math.PI / 180);

	return ((2 * metres) / ((east - west) * DEGREE * Math.cos(latitude))) * 100;
}

/**
 * Wires the button of one map root. sync() starts or ends the watch for what is on the screen
 * now; the caller runs it after every view change, and the rest is listened to here.
 */
export function setupLocate(root) {
	const button = () => root.querySelector('[data-plan-locate]');
	if (!button()) {
		return {sync() {}};
	}
	// without them no tap could ever find the reader, so the button is not offered
	if (!navigator.geolocation || !window.isSecureContext) {
		const sync = () => {
			button().hidden = true;
		};
		sync();
		return {sync};
	}

	// the reader asked for it, and the browser has not refused
	let wanted = false;
	// watchPosition()'s id, null while nothing is watched
	let watch = null;
	// counts the watches, so an answer that arrives late for an ended one is dropped
	let turn = 0;
	// the watch's last answer, the browser's word on the permission and the wait they set (quietPlan())
	let heard = null;
	let permission = null;
	// the browser has said `granted` during this watch
	let granted = false;
	let timer = null;
	// the PermissionStatus listened to while the watch lives
	let asked = null;
	// counts the fixes, so a renewed question's failure is dropped when a fix has come since
	let fixes = 0;
	// a dot is on the plan
	let placed = false;
	// the next fix centres the plan
	let centre = false;

	function onShow() {
		return document.visibilityState === 'visible' && document.contains(root) && !root.closest('[data-screen][hidden]') && root.dataset.view === 'plan';
	}

	function setHidden(el, hidden) {
		if (el.hidden !== hidden) {
			el.hidden = hidden;
		}
	}

	/** Shows the message `key`, or none for null; the one on show is not written again, so it is read once. */
	function say(key) {
		root.querySelectorAll('[data-locate-says]').forEach(el => {
			setHidden(el, el.dataset.locateSays !== key);
		});
	}

	function press() {
		setAttr(button(), 'aria-pressed', String(wanted));
	}

	function dot() {
		return root.querySelector('[data-plan-me]');
	}

	/** Puts the dot and its circle at `at`, or takes them away for null. */
	function place(at, diameter) {
		placed = at !== null;
		[dot(), root.querySelector('[data-plan-me-accuracy]')].forEach(el => {
			if (at !== null) {
				el.style.left = at.x + '%';
				el.style.top = at.y + '%';
			}
			setHidden(el, at === null);
		});
		if (at !== null) {
			root.querySelector('[data-plan-me-accuracy]').style.width = diameter + '%';
		}
	}

	/** Waits for as long as the silence may last from now. */
	function wait() {
		clearTimeout(timer);
		const plan = quietPlan(heard, permission);
		timer = plan === null ? null : setTimeout(plan.step === 'ask' ? askAgain : lost, plan.after);
	}

	function fixed({coords}) {
		heard = 'fix';
		fixes += 1;
		wait();
		const edges = root.querySelector('[data-plan]').dataset;
		const bounds = {north: Number(edges.north), south: Number(edges.south), west: Number(edges.west), east: Number(edges.east)};
		const at = planPosition(coords.latitude, coords.longitude, bounds);
		place(at, accuracyPercent(coords.accuracy, bounds));
		say(at === null ? 'outside' : null);
		// an image not loaded yet has no height to centre in: its load does it
		if (at === null || (centre && centreOn(root, dot()))) {
			centre = false;
		}
	}

	/** No position: no dot, and the reader is told. The watch goes on and may find them yet. */
	function lost() {
		place(null);
		say('failed');
	}

	function failed(error) {
		if (error.code === DENIED) {
			wanted = false;
			stop();
			place(null);
			press();
			say('denied');
			return;
		}
		heard = 'error';
		wait();
		lost();
	}

	/** `answer`, taken only while the watch it was asked for lives. */
	function current(answer) {
		const mine = turn;
		return value => {
			if (mine === turn) {
				answer(value);
			}
		};
	}

	function askAgain() {
		if (!mayAskAgain(granted, asked ? asked.state : 'unknown')) {
			lost();
			return;
		}
		const before = fixes;
		const failedStill = error => {
			if (before === fixes) {
				failed(error);
			}
		};
		navigator.geolocation.getCurrentPosition(current(fixed), current(failedStill), {enableHighAccuracy: true, maximumAge: 0, timeout: 20000});
	}

	/** Takes the browser's word on the permission. All but `prompt` starts the wait for a first fix anew; under that one the wait from the watch's start goes on. */
	function hearPermission() {
		permission = asked ? asked.state : 'unknown';
		granted = granted || permission === 'granted';
		if (heard === null && permission !== 'prompt') {
			wait();
		}
	}

	function start() {
		turn += 1;
		heard = null;
		permission = null;
		granted = false;
		watch = navigator.geolocation.watchPosition(current(fixed), current(failed), {enableHighAccuracy: true});
		wait();
		permissionStatus().then(
			current(status => {
				asked = status;
				if (status) {
					status.addEventListener('change', hearPermission);
				}
				hearPermission();
			}),
		);
	}

	function stop() {
		turn += 1;
		clearTimeout(timer);
		timer = null;
		if (asked) {
			asked.removeEventListener('change', hearPermission);
			asked = null;
		}
		if (watch !== null) {
			navigator.geolocation.clearWatch(watch);
			watch = null;
		}
	}

	/** Ends the watch and takes away what it showed. A first fix still awaited centres the plan when it comes after all. */
	function pause() {
		stop();
		place(null);
		say(null);
	}

	/** Watches again without a tap, only when the browser says it will not ask; otherwise the reader taps again. */
	function resume() {
		turn += 1;
		permissionStatus().then(
			current(status => {
				if (status && status.state === 'granted') {
					start();
					return;
				}
				wanted = false;
				press();
			}),
		);
	}

	function sync() {
		press();
		const shown = onShow();
		if (!wanted) {
			// a refusal is said until the reader leaves the plan
			if (!shown) {
				say(null);
			}
			return;
		}
		if (!shown) {
			pause();
		} else if (watch === null) {
			resume();
		}
	}

	root.addEventListener('click', event => {
		if (!event.target.closest('[data-plan-locate]')) {
			return;
		}
		wanted = true;
		press();
		if (placed) {
			centreOn(root, dot());
			return;
		}
		centre = true;
		const failing = root.querySelector('[data-locate-says="failed"]:not([hidden])') !== null;
		if (watch === null || failing) {
			stop();
			say(null);
			start();
		}
	});

	// load does not bubble, so this listens on the way down
	root.addEventListener(
		'load',
		event => {
			if (placed && centre && event.target.matches('[data-plan-img]') && centreOn(root, dot())) {
				centre = false;
			}
		},
		true,
	);

	// a reader who moves the plan while the first fix is awaited is not pulled away from it
	['pointerdown', 'wheel', 'keydown'].forEach(type => {
		root.addEventListener(
			type,
			event => {
				if (event.target.closest('[data-plan]')) {
					centre = false;
				}
			},
			{passive: true},
		);
	});

	const ofRoot = target => {
		if (target.contains && target.contains(root)) {
			sync();
		}
	};
	onScreenShown(ofRoot);
	onScreenHidden(ofRoot);
	document.addEventListener('visibilitychange', sync);
	press();

	return {sync};
}
