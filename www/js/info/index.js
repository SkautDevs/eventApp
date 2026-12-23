/**
 * Nástěnka: each [data-info-root] is wired once (data-info-ready), at evaluation for the
 * document's own screen and on screen:shown for one the loader inserted, the warm-up's
 * hidden copy included. The Zprávy view's form and its draft are inbox/index.js's.
 */

import {onScreenShown} from '../events.js';
import {setupViews} from './views.js';

function init(root) {
	if (root.dataset.infoReady === '1') {
		return;
	}
	root.dataset.infoReady = '1';
	setupViews(root);
}

function initAll(scope) {
	scope.querySelectorAll('[data-info-root]').forEach(init);
}

initAll(document);
onScreenShown(initAll);
