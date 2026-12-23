import {SCREEN_FRESHNESS} from '/js/events.js';
import {outdated, parseAliases, placeToast, resolveScreen, sameReader, shouldInsertHome, syncFreshness} from '/js/loader/loader.js';
import {assert, test} from './harness.js';

const section = attributes => {
	const element = document.createElement('section');
	for (const [name, value] of Object.entries(attributes)) {
		element.setAttribute(name, value);
	}
	return element;
};

const reports = (from, fresh) => {
	let count = 0;
	from.addEventListener(SCREEN_FRESHNESS, () => {
		count++;
	});
	syncFreshness(from, fresh);
	return count;
};

test('syncFreshness reports a new data-fetched-at and writes it', () => {
	const from = section({'data-fetched-at': '2027-05-20T10:00:00+02:00'});
	assert.equal(reports(from, section({'data-fetched-at': '2027-05-20T10:05:00+02:00'})), 1);
	assert.equal(from.getAttribute('data-fetched-at'), '2027-05-20T10:05:00+02:00');
});

test('syncFreshness reports a data-stale the server stopped sending and removes it', () => {
	const from = section({'data-fetched-at': '2027-05-20T10:00:00+02:00', 'data-stale': '1'});
	assert.equal(reports(from, section({'data-fetched-at': '2027-05-20T10:00:00+02:00'})), 1);
	assert.ok(!from.hasAttribute('data-stale'));
});

test('syncFreshness reports a data-stale the server started sending', () => {
	const from = section({'data-fetched-at': '2027-05-20T10:00:00+02:00'});
	assert.equal(reports(from, section({'data-fetched-at': '2027-05-20T10:00:00+02:00', 'data-stale': '1'})), 1);
	assert.equal(from.getAttribute('data-stale'), '1');
});

test('syncFreshness reports one change when both attributes differ', () => {
	const from = section({'data-fetched-at': '2027-05-20T10:00:00+02:00'});
	assert.equal(reports(from, section({'data-fetched-at': '2027-05-20T10:05:00+02:00', 'data-stale': '1'})), 1);
});

test('syncFreshness reports nothing when both attributes are equal', () => {
	const attributes = {'data-fetched-at': '2027-05-20T10:00:00+02:00', 'data-stale': '1'};
	assert.equal(reports(section(attributes), section(attributes)), 0);
	assert.equal(reports(section({}), section({})), 0);
});

test('syncFreshness reports a bubbling event', () => {
	const box = document.createElement('div');
	const from = section({'data-fetched-at': 'a'});
	box.appendChild(from);
	let seen = null;
	box.addEventListener(SCREEN_FRESHNESS, event => {
		seen = event.target;
	});
	syncFreshness(from, section({'data-fetched-at': 'b'}));
	assert.ok(seen === from);
});

test('parseAliases reads the space-separated paths', () => {
	assert.deepEqual(parseAliases('/k/programy/seznam  /k/programy/moje', 'http://x/k/'), ['/k/programy/seznam', '/k/programy/moje']);
	assert.deepEqual(parseAliases('', 'http://x/k/'), []);
});

test('resolveScreen maps an alias to its screen and anything else to itself', () => {
	const map = new Map([['/k/programy/moje', '/k/programy']]);
	assert.equal(resolveScreen(map, '/k/programy/moje'), '/k/programy');
	assert.equal(resolveScreen(map, '/k/nastenka'), '/k/nastenka');
});

test('shouldInsertHome only on a fresh navigation from outside the event to another screen', () => {
	const base = {screen: '/k/nastenka', home: '/k/', navigationType: 'navigate', state: null, referrer: '', eventUrl: 'http://x/k/'};
	assert.ok(shouldInsertHome(base));
	assert.ok(!shouldInsertHome({...base, screen: '/k/'}));
	assert.ok(!shouldInsertHome({...base, navigationType: 'reload'}));
	assert.ok(!shouldInsertHome({...base, navigationType: 'back_forward'}));
	assert.ok(!shouldInsertHome({...base, state: {screen: '/k/nastenka'}}));
	assert.ok(!shouldInsertHome({...base, referrer: 'http://x/k/programy'}));
	assert.ok(shouldInsertHome({...base, referrer: 'http://x/other/'}));
});

test('outdated drops an answer older than one already taken, a landing only for a newer landing', () => {
	// nothing taken yet
	assert.ok(!outdated(1, false, {landed: 0, landedLanding: 0}));
	// a plain check older than any answer taken is old markup
	assert.ok(outdated(4, false, {landed: 5, landedLanding: 0}));
	assert.ok(!outdated(6, false, {landed: 5, landedLanding: 0}));
	// a landing older than a plain check still carries its toast, which the server gave away
	assert.ok(!outdated(5, true, {landed: 6, landedLanding: 0}));
	// but write B's landing (6) taken before write A's (5): A's markup would undo B, and B's toast is the one to show
	assert.ok(outdated(5, true, {landed: 6, landedLanding: 6}));
	assert.ok(!outdated(7, true, {landed: 6, landedLanding: 6}));
});

const screenWith = title => {
	const element = document.createElement('section');
	element.innerHTML = '<div class="pg"><p>x</p>' + (title === null ? '' : '<div data-toast data-key="toast"><strong>' + title + '</strong></div>') + '</div>';
	return element;
};

const entryOn = title => {
	const element = screenWith(title);
	element.hidden = true;
	return {section: element, toasted: 0};
};

test('placeToast takes the toast out of the answer and puts it where it sat, in place of the toast on show', () => {
	const entry = entryOn('shown');
	const fresh = screenWith('new');
	placeToast(entry, fresh, 5);
	assert.equal(fresh.querySelector('[data-toast]'), null);
	assert.equal(entry.section.querySelectorAll('[data-toast]').length, 1);
	assert.equal(entry.section.querySelector('.pg').lastElementChild.textContent, 'new');
	assert.equal(entry.toasted, 5);
});

test('placeToast drops the toast of an older check than the one already put in', () => {
	const entry = entryOn(null);
	placeToast(entry, screenWith('newer'), 6);
	const older = screenWith('older');
	placeToast(entry, older, 4);
	assert.equal(older.querySelector('[data-toast]'), null);
	assert.equal(entry.section.querySelector('[data-toast]').textContent, 'newer');
	placeToast(entry, screenWith(null), 7);
	assert.equal(entry.section.querySelector('[data-toast]').textContent, 'newer');
	assert.equal(entry.toasted, 6);
});

test('sameReader compares the reader a screen was rendered for with the document it is shown in', () => {
	const page = document.implementation.createHTMLDocument('');
	page.head.innerHTML = '<meta name="push-identity" content="7">';
	const section = reader => {
		const element = document.createElement('section');
		if (reader !== undefined) {
			element.dataset.reader = reader;
		}
		return element;
	};
	assert.equal(sameReader(section('7'), page), true);
	assert.equal(sameReader(section(''), page), false, 'a copy from before the login');
	assert.equal(sameReader(section('8'), page), false);
	assert.equal(sameReader(section(undefined), page), true, 'a copy that does not say, from before this release');
	page.head.innerHTML = '';
	assert.equal(sameReader(section(''), page), true, 'a document that does not say');
});
