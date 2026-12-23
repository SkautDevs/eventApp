import {nextChoice, resolveMode, unknown} from '/js/shell/mode.js';
import {assert, test} from './harness.js';

test('resolveMode: a stored light or dark is the mode, whatever the system prefers', () => {
	assert.equal(resolveMode('light', true), 'light');
	assert.equal(resolveMode('dark', false), 'dark');
});

test('resolveMode: without a choice, or with an unknown one, the device decides', () => {
	for (const choice of [null, 'system', '']) {
		assert.equal(resolveMode(choice, true), 'dark');
		assert.equal(resolveMode(choice, false), 'light');
	}
});

test("nextChoice: the opposite mode, or null when that is the device's own", () => {
	assert.equal(nextChoice('light', false), 'dark');
	assert.equal(nextChoice('dark', false), null);
	assert.equal(nextChoice('dark', true), 'light');
	assert.equal(nextChoice('light', true), null);
});

test('unknown: only a stored value that is neither light nor dark is no choice', () => {
	assert.equal(unknown('system'), true);
	assert.equal(unknown(''), true);
	assert.equal(unknown('light'), false);
	assert.equal(unknown('dark'), false);
	assert.equal(unknown(null), false);
});
