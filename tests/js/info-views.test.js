import {emitScreenMorphed} from '/js/events.js';
import {draftKey, setupDraft} from '/js/inbox/index.js';
import {infoViewFromPath, infoViewPath, setupViews} from '/js/info/views.js';
import {assert, test} from './harness.js';

test('infoViewFromPath reads the three addresses of Nástěnka', () => {
	assert.equal(infoViewFromPath('/x/nastenka', '/x/nastenka'), 'news');
	assert.equal(infoViewFromPath('/x/nastenka/rozcestnik', '/x/nastenka'), 'links');
	assert.equal(infoViewFromPath('/x/nastenka/zpravy', '/x/nastenka'), 'inbox');
	assert.equal(infoViewFromPath('/x/mapa', '/x/nastenka'), null);
	assert.equal(infoViewFromPath('/x/zpravy', '/x/nastenka'), null, "the form's first address is gone");
	assert.equal(infoViewFromPath('/x/nastenka/jinam', '/x/nastenka'), null);
	assert.equal(infoViewFromPath('/x/nastenka', ''), null, 'a root in no screen');
});

test('infoViewPath is the inverse of infoViewFromPath', () => {
	assert.equal(infoViewPath('news', '/x/nastenka'), '/x/nastenka');
	assert.equal(infoViewPath('links', '/x/nastenka'), '/x/nastenka/rozcestnik');
	assert.equal(infoViewPath('inbox', '/x/nastenka'), '/x/nastenka/zpravy');
	['news', 'links', 'inbox'].forEach(view => {
		assert.equal(infoViewFromPath(infoViewPath(view, '/x/nastenka'), '/x/nastenka'), view);
	});
});

/** Nástěnka's panes and pills, in a screen whose path is `screen`, root on `view`. */
function nastenka(screen, view, views = ['news', 'links', 'inbox']) {
	const host = document.createElement('div');
	host.innerHTML =
		'<section data-screen="' +
		screen +
		'"><div class="infoview" data-info-root data-info-ready="1" data-view="' +
		view +
		'">' +
		views.map(name => '<div id="info-test-' + name + '" role="tabpanel"></div>').join('') +
		'<div role="tablist">' +
		views.map(name => '<a role="tab" href="#info-test-' + name + '" data-info-view="' + name + '">' + name + '</a>').join('') +
		'</div></div></section>';
	document.body.appendChild(host);

	return host;
}

test('a pill is a link: a plain click or Space switches the view, a modified click is left to the browser', () => {
	// a root in no screen of this page's path: nothing is pushed, the view switches all the same
	const host = nastenka('', 'news');
	// after the root's listener: records what it left, then keeps the test page where it is
	const prevented = [];
	const record = event => {
		prevented.push(event.defaultPrevented);
		event.preventDefault();
	};
	document.addEventListener('click', record);
	try {
		const root = host.querySelector('[data-info-root]');
		setupViews(root);
		const [news, links, inbox] = Array.from(root.querySelectorAll('[role="tab"]'));
		assert.equal(news.getAttribute('aria-selected'), 'true');
		assert.equal(news.getAttribute('aria-current'), 'page');
		assert.equal(news.tabIndex, 0);
		assert.equal(inbox.tabIndex, -1, 'the roving tabindex is put on at wiring');
		const address = location.href;

		inbox.dispatchEvent(new MouseEvent('click', {bubbles: true, cancelable: true, metaKey: true}));
		assert.equal(prevented.pop(), false);
		assert.equal(root.dataset.view, 'news');

		inbox.dispatchEvent(new MouseEvent('click', {bubbles: true, cancelable: true}));
		assert.equal(prevented.pop(), true);
		assert.equal(root.dataset.view, 'inbox');
		assert.equal(inbox.getAttribute('aria-selected'), 'true');
		assert.equal(inbox.getAttribute('aria-current'), 'page');
		assert.equal(inbox.tabIndex, 0);
		assert.equal(news.getAttribute('aria-selected'), 'false');
		assert.equal(news.hasAttribute('aria-current'), false);
		assert.equal(news.tabIndex, -1);
		assert.equal(location.href, address, 'a root in no screen has no address to push');

		const space = new KeyboardEvent('keydown', {key: ' ', bubbles: true, cancelable: true});
		news.dispatchEvent(space);
		assert.equal(space.defaultPrevented, true);
		assert.equal(prevented.pop(), true);
		assert.equal(root.dataset.view, 'news');

		const arrow = new KeyboardEvent('keydown', {key: 'ArrowRight', bubbles: true, cancelable: true});
		news.dispatchEvent(arrow);
		assert.equal(arrow.defaultPrevented, true);
		assert.equal(root.dataset.view, 'links');
		assert.equal(document.activeElement, links, 'the focus follows the arrow');

		links.dispatchEvent(new KeyboardEvent('keydown', {key: 'End', bubbles: true, cancelable: true}));
		assert.equal(root.dataset.view, 'inbox');
		assert.equal(document.activeElement, inbox);
	} finally {
		document.removeEventListener('click', record);
		host.remove();
	}
});

test('the wiring reads the view from the address, not from the markup', () => {
	// a copy stored for the other address: the screen's own path is Notifikace
	const host = nastenka(location.pathname, 'inbox');
	try {
		const root = host.querySelector('[data-info-root]');
		setupViews(root);
		assert.equal(root.dataset.view, 'news');
		assert.equal(root.querySelector('[data-info-view="news"]').getAttribute('aria-current'), 'page');
	} finally {
		host.remove();
	}
});

test('a pill tap pushes its address once and keeps the query; the view on show pushes nothing', () => {
	const address = location.href;
	const screen = location.pathname;
	const host = nastenka(screen, 'news');
	history.replaceState(history.state, '', screen + '?x=1');
	const length = history.length;
	try {
		const root = host.querySelector('[data-info-root]');
		setupViews(root);
		const inbox = root.querySelector('[data-info-view="inbox"]');

		inbox.dispatchEvent(new MouseEvent('click', {bubbles: true, cancelable: true}));
		assert.equal(location.pathname, screen + '/zpravy');
		assert.equal(location.search, '?x=1');
		assert.deepEqual(history.state, {screen, infoView: 'inbox'});
		assert.equal(history.length, length + 1);

		inbox.dispatchEvent(new MouseEvent('click', {bubbles: true, cancelable: true}));
		assert.equal(history.length, length + 1, 'the view on show pushes nothing');
	} finally {
		history.replaceState(null, '', address);
		host.remove();
	}
});

test('an event without the inbox has two views, walked the same way', () => {
	const host = nastenka('', 'news', ['news', 'links']);
	try {
		const root = host.querySelector('[data-info-root]');
		setupViews(root);
		const [news, links] = Array.from(root.querySelectorAll('[role="tab"]'));
		news.dispatchEvent(new KeyboardEvent('keydown', {key: 'ArrowLeft', bubbles: true, cancelable: true}));
		assert.equal(root.dataset.view, 'links');
		assert.equal(links.getAttribute('aria-current'), 'page');
	} finally {
		host.remove();
	}
});

test('each view keeps its own scroll offset; one not seen yet starts at its top', () => {
	const host = nastenka('', 'news');
	host.style.height = '5000px';
	try {
		const root = host.querySelector('[data-info-root]');
		setupViews(root);
		const [news, links] = Array.from(root.querySelectorAll('[role="tab"]'));
		window.scrollTo(0, 700);
		links.click();
		assert.equal(window.scrollY, 0);
		window.scrollTo(0, 300);
		news.click();
		assert.equal(window.scrollY, 700);
		news.click();
		assert.equal(window.scrollY, 700, 'the view on show does not move');
		links.click();
		assert.equal(window.scrollY, 300);
	} finally {
		host.remove();
		window.scrollTo(0, 0);
	}
});

test('a morph puts back the view the reader is on', () => {
	const host = nastenka('', 'news');
	try {
		const root = host.querySelector('[data-info-root]');
		setupViews(root);
		const inbox = root.querySelector('[data-info-view="inbox"]');
		inbox.click();
		// what a morph of a pill it replaced leaves: the server's state
		inbox.setAttribute('aria-selected', 'false');
		inbox.removeAttribute('aria-current');
		emitScreenMorphed(host);
		assert.equal(root.dataset.view, 'inbox');
		assert.equal(inbox.getAttribute('aria-selected'), 'true');
		assert.equal(inbox.getAttribute('aria-current'), 'page');
	} finally {
		host.remove();
	}
});

test("a morph that finds another view's address keeps each view's scroll offset", () => {
	const address = location.href;
	const screen = location.pathname;
	const host = nastenka(screen, 'news');
	host.style.height = '5000px';
	try {
		const root = host.querySelector('[data-info-root]');
		setupViews(root);
		window.scrollTo(0, 700);
		// the screen is shown again on another view's address, and its held morph comes first
		history.replaceState(history.state, '', screen + '/rozcestnik');
		emitScreenMorphed(host);
		assert.equal(root.dataset.view, 'links');
		assert.equal(window.scrollY, 0, 'a view not seen yet starts at its top');
		window.scrollTo(0, 300);
		history.replaceState(history.state, '', screen);
		emitScreenMorphed(host);
		assert.equal(root.dataset.view, 'news');
		assert.equal(window.scrollY, 700);
		emitScreenMorphed(host);
		assert.equal(window.scrollY, 700, 'a morph of the view on show does not move it');
	} finally {
		history.replaceState(null, '', address);
		host.remove();
		window.scrollTo(0, 0);
	}
});

/** A Storage stand-in over a Map. */
function memoryStorage() {
	const items = new Map();
	return {
		items,
		getItem: key => (items.has(key) ? items.get(key) : null),
		setItem: (key, value) => items.set(key, String(value)),
		removeItem: key => items.delete(key),
	};
}

function formRoot(body) {
	const host = document.createElement('div');
	host.innerHTML =
		'<div data-info-root><form data-inbox-form>' +
		'<input type="radio" name="kind" value="help"><input type="radio" name="kind" value="idea">' +
		'<textarea name="body">' +
		body +
		'</textarea><input type="text" name="contact"></form></div>';
	document.body.appendChild(host);

	return host;
}

test("setupDraft fills an empty form with its owner's draft and saves what is typed", () => {
	const storage = memoryStorage();
	const key = draftKey('/o/');
	storage.setItem(key, JSON.stringify({owner: '7', kind: 'idea', body: 'Rozepsané', contact: 'k@example.cz'}));
	const host = formRoot('');
	try {
		const form = host.querySelector('form');
		setupDraft(host.firstChild, storage, key, '7');
		assert.equal(form.elements.body.value, 'Rozepsané');
		assert.equal(form.elements.contact.value, 'k@example.cz');
		assert.equal(form.querySelector('input[value="idea"]').checked, true);

		form.elements.body.value = 'Jiný text';
		form.elements.body.dispatchEvent(new Event('input', {bubbles: true}));
		assert.equal(JSON.parse(storage.getItem(key)).body, 'Jiný text');
	} finally {
		host.remove();
	}
});

test('setupDraft leaves the echo of a refused send as the server rendered it', () => {
	const storage = memoryStorage();
	const key = draftKey('/o/');
	storage.setItem(key, JSON.stringify({owner: '7', kind: 'idea', body: 'Starý koncept', contact: ''}));
	const host = formRoot('Odmítnutý text');
	try {
		setupDraft(host.firstChild, storage, key, '7');
		assert.equal(host.querySelector('textarea').value, 'Odmítnutý text');
	} finally {
		host.remove();
	}
});

test('setupDraft puts back no draft of another reader', () => {
	const storage = memoryStorage();
	const key = draftKey('/o/');
	storage.setItem(key, JSON.stringify({owner: '8', kind: 'idea', body: 'Cizí', contact: ''}));
	const host = formRoot('');
	try {
		setupDraft(host.firstChild, storage, key, '7');
		assert.equal(host.querySelector('textarea').value, '');
	} finally {
		host.remove();
	}
});

test("the echo of a refused send is the reader's once wired: the server's writes no longer reach it", () => {
	const host = document.createElement('div');
	host.innerHTML =
		'<div data-info-root><form data-inbox-form>' +
		'<input type="radio" name="kind" value="help" checked><input type="radio" name="kind" value="idea">' +
		'<textarea name="body">Odmítnutý text</textarea><input type="text" name="contact" value="k@example.cz"></form></div>';
	document.body.appendChild(host);
	try {
		// no storage at all: the echo is kept all the same
		setupDraft(host.firstChild, null, draftKey('/o/'), '7');
		// what a background morph to an empty form writes: the text node, the attributes
		const form = host.querySelector('form');
		form.elements.body.textContent = '';
		form.elements.contact.setAttribute('value', '');
		form.querySelector('input[value="help"]').removeAttribute('checked');
		assert.equal(form.elements.body.value, 'Odmítnutý text');
		assert.equal(form.elements.contact.value, 'k@example.cz');
		assert.equal(form.querySelector('input[value="help"]').checked, true);
	} finally {
		host.remove();
	}
});
