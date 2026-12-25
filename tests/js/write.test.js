import {refreshAll} from '/js/loader/loader.js';
import {isProgrammeWrite, nextOf, reloadState, renewForm, sameDocument, setButtons, switchForm} from '/js/shell/write.js';
import {assert, test} from './harness.js';

const holder = html => {
	const div = document.createElement('div');
	div.innerHTML = html;
	return div;
};

const form = action => holder('<form method="post" action="' + action + '"></form>').firstChild;

test('nextOf takes a same-origin next and nothing else', () => {
	assert.equal(nextOf({next: '/k/programy/moje#section-1-program-5'}, 'http://x', 'http://x/k/'), 'http://x/k/programy/moje#section-1-program-5');
	assert.equal(nextOf({next: 'https://evil.example/'}, 'http://x', 'http://x/k/'), null);
	assert.equal(nextOf({next: 5}, 'http://x', 'http://x/k/'), null);
	assert.equal(nextOf(null, 'http://x', 'http://x/k/'), null);
});

test('sameDocument is a hash-only difference with a hash in next', () => {
	assert.ok(sameDocument('http://x/k/programy#section-1-program-1', 'http://x/k/programy#section-1-program-1'));
	assert.ok(sameDocument('http://x/k/programy/moje#offline', 'http://x/k/programy/moje#section-1-program-5'));
	assert.ok(!sameDocument('http://x/k/profil', 'http://x/k/profil'));
	assert.ok(!sameDocument('http://x/k/programy/moje#a', 'http://x/k/programy#a'));
});

test('reloadState keeps the sheet entry for a programme next and drops it otherwise', () => {
	const sheet = {screen: '/k/programy', pgOverlay: true};
	assert.deepEqual(reloadState('http://x/k/programy#section-1-program-1', sheet), sheet);
	assert.deepEqual(reloadState('http://x/k/programy/moje#offline', sheet), {screen: '/k/programy'});
	assert.deepEqual(reloadState('http://x/k/profil#offline', {screen: '/k/profil'}), {screen: '/k/profil'});
	assert.equal(reloadState('http://x/k/profil#offline', null), null);
});

test('isProgrammeWrite is a register, an unregister or a swap and no other write', () => {
	assert.ok(isProgrammeWrite(form('/korbo26/programy/1/prihlasit')));
	assert.ok(isProgrammeWrite(form('/korbo26/programy/1/odhlasit')));
	assert.ok(isProgrammeWrite(form('/x/programy/11/vymenit')));
	assert.ok(!isProgrammeWrite(form('/korbo26/profil/odpojit')));
	assert.ok(!isProgrammeWrite(form('/korbo26/profil/odhlasit-zarizeni')));
	assert.ok(!isProgrammeWrite(form('/korbo26/zpravy/odeslat')));
	assert.ok(!isProgrammeWrite(form('/korbo26/profil/propojit')));
});

test('switchForm puts the other form from the template in place of the footer form', () => {
	const box = holder(
		'<form action="/k/programy/7/prihlasit" data-key="register"><button>R</button></form>' +
			'<template><form action="" data-key="register"><button>R</button></form><form action="" data-key="unregister"><button>U</button></form></template>',
	);
	const template = box.querySelector('template');

	const unregister = switchForm(box.firstChild, template);
	assert.equal(box.firstChild, unregister);
	assert.equal(unregister.getAttribute('data-key'), 'unregister');
	assert.equal(unregister.getAttribute('action'), '/k/programy/7/odhlasit');
	assert.equal(unregister.textContent, 'U');

	const register = switchForm(unregister, template);
	assert.equal(box.firstChild, register);
	assert.equal(register.getAttribute('data-key'), 'register');
	assert.equal(register.getAttribute('action'), '/k/programy/7/prihlasit');
	// the template keeps both forms for the next switch
	assert.equal(template.content.querySelectorAll('form').length, 2);
});

const swapBox = () =>
	holder(
		'<form action="/k/programy/11/vymenit" data-key="swap"><p>L</p><input type="hidden" name="misto[]" value="10"><button>S</button></form>' +
			'<template><form action="" data-key="register"><button>R</button></form><form action="" data-key="unregister"><button>U</button></form></template>',
	);

test('switchForm makes a swap the unregister form, its warning gone', () => {
	const box = swapBox();

	const unregister = switchForm(box.firstChild, box.querySelector('template'));
	assert.equal(box.firstChild, unregister);
	assert.equal(unregister.getAttribute('data-key'), 'unregister');
	assert.equal(unregister.getAttribute('action'), '/k/programy/11/odhlasit');
	assert.equal(box.querySelectorAll('p, input').length, 0);
});

test('switchForm and renewForm keep to the forms of an open programme', () => {
	const box = holder(
		'<form action="/k/programy/30/prihlasit" data-key="add"><button>A</button></form>' +
			'<template><form action="" data-key="register"><button>R</button></form><form action="" data-key="unregister"><button>U</button></form>' +
			'<form action="" data-key="add"><button>A</button></form><form action="" data-key="remove"><button>D</button></form></template>',
	);
	const template = box.querySelector('template');

	const remove = switchForm(box.firstChild, template);
	assert.equal(remove.getAttribute('data-key'), 'remove');
	assert.equal(remove.getAttribute('action'), '/k/programy/30/odhlasit');

	const refused = renewForm(remove, template);
	assert.equal(refused.getAttribute('data-key'), 'remove');
	assert.equal(refused.getAttribute('action'), '/k/programy/30/odhlasit');

	const add = switchForm(refused, template);
	assert.equal(add.getAttribute('data-key'), 'add');
	assert.equal(add.getAttribute('action'), '/k/programy/30/prihlasit');
});

test('renewForm leaves a refused swap in place, with its ids and its button back', () => {
	const box = swapBox();
	const swap = box.firstChild;
	setButtons(swap, true);

	assert.equal(renewForm(swap, box.querySelector('template')), swap);
	assert.equal(box.firstChild, swap);
	assert.equal(swap.getAttribute('action'), '/k/programy/11/vymenit');
	assert.equal(swap.querySelector('input').value, '10');
	assert.ok(!swap.querySelector('button').disabled);
	assert.ok(!swap.querySelector('button').hasAttribute('aria-busy'));
});

test('refreshAll rejects when the loader is not running', () =>
	refreshAll({force: true, landing: '/k/programy'}).then(
		() => {
			throw new Error('expected a rejection');
		},
		error => {
			assert.ok(error instanceof Error);
		},
	));
