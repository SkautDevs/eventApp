/**
 * The event's service worker: its push notifications, and the offline copy of the app.
 *
 * One worker per event, at scope /<slug>/ — registered on every page by www/js/shell/worker.js,
 * and again by www/js/push/ when notifications are turned on (register() is idempotent).
 * What it keeps comes from the server: /<slug>/precache.json lists the screens and the
 * content-hashed asset URLs (App\Http\Precache), so this file never changes when an
 * asset does. Each list version gets a cache of its own, eventapp-<slug>-<version>, and
 * a version replaces the one before it in one of two ways. A new sw.js goes the
 * browser's way: install fills the new cache, activate drops the others. A new list
 * version under an unchanged sw.js — the usual deploy — never reaches install, because
 * the browser reinstalls a worker only when its script changes; the version check that
 * runs after the first page from the network (checkVersion()) picks it up instead. The
 * photos the reader has seen are kept apart, in eventapp-<slug>-img, which no version owns
 * (photo()).
 *
 * Rollback: a sw.js with only the push and notificationclick handlers plus an activate
 * that deletes every PREFIX cache (docs/deployment.md).
 */

const SCOPE = self.registration.scope;
const BASE = new URL(SCOPE).pathname;
const SLUG = BASE.split('/')[1];
const PREFIX = 'eventapp-' + SLUG + '-';
/**
 * This event's caches: PREFIX and an 8-hex version, nothing longer. PREFIX alone is a
 * prefix of another event's caches too (ab-26 and ab-26-27), whose caches this worker
 * must never adopt or delete. A slug is [a-z0-9-], nothing a regex reads specially.
 * IMAGES never matches it ('img' is not 8 hex), so adopt(), purgeHtml() and
 * newestComplete() never touch the photos.
 */
const MINE = new RegExp('^' + PREFIX + '[0-9a-f]{8}$');
/**
 * The photos the reader has seen — a programme's gallery and its rows' thumbnails — kept
 * for offline in a cache of their own: no list version owns them, so a deploy keeps them,
 * and a photo is no page, so a write's purge keeps them too.
 */
const IMAGES = PREFIX + 'img';
/** How many photos IMAGES keeps; past it the oldest go (trimImages()). */
const IMAGE_CAP = 200;
/** How long a page may take before the cached copy is shown instead. */
const NETWORK_TIMEOUT = 3000;

/** The cache this worker fills and reads; found again after the browser restarts the worker. */
let cacheName = null;

/** Whether this worker has asked the server for the list version yet (once per lifetime). */
let versionChecked = false;

/**
 * How many purges this worker has run. A page or fragment whose request started before a
 * purge was rendered for the identity before it, so every HTML write captures the count
 * when its request starts and is dropped if a purge has happened since (unpurged()). One
 * case stays open: a login during the very first install is a POST the not-yet-active
 * worker never sees, so nothing is purged and install stores what it fetched. The next page
 * from the network (reconcile()), login or logout repairs it, and until then the loader asks
 * the server for a fragment whose data-reader is not the page's.
 */
let purges = 0;

/** Whether no purge has run since `generation` was read off `purges`. */
function unpurged(generation) {
	return generation === purges;
}

/**
 * The newest of this event's caches that is complete, or null. fill() writes the stored
 * list last, so a cache without it is still filling — or was abandoned when the browser
 * killed a worker mid-fill — and must never be adopted.
 */
function newestComplete() {
	return caches.keys().then(keys => {
		// keys() lists caches in creation order: newest first means from the end
		const mine = keys.filter(key => MINE.test(key)).reverse();
		return mine.reduce((found, key) => found.then(name => name || caches.open(key)
			.then(cache => cache.match(SCOPE + 'precache.json'))
			.then(stored => (stored ? key : null))), Promise.resolve(null));
	});
}

function currentCache() {
	if (cacheName !== null) {
		return caches.open(cacheName);
	}
	return newestComplete().then(name => {
		if (name === null) {
			return null;
		}
		cacheName = name;
		return caches.open(cacheName);
	});
}

function match(key) {
	return currentCache().then(cache => (cache ? cache.match(key, {ignoreVary: true}) : undefined));
}

function put(key, response) {
	return currentCache().then(cache => (cache ? cache.put(key, response) : undefined));
}

/** put() for a page or fragment whose request started at purge count `generation`. */
function putHtml(generation, key, response) {
	return currentCache().then(cache => (cache && unpurged(generation) ? cache.put(key, response) : undefined));
}

/** Only a whole, same-origin, unredirected answer is worth keeping. */
function storable(response) {
	return response.ok && response.type === 'basic' && !response.redirected;
}

/**
 * A page or fragment that carries a toast (the server's X-Toast, App\Toast\Toasts::HEADER,
 * set by Toasts::mark()): said once, so never stored, or the offline copy would say it
 * again every time.
 */
function toasted(response) {
	return response.headers.get('X-Toast') === '1';
}

/**
 * The full document and the X-Screen fragment share a URL and differ only by a request
 * header, and the Cache API keys on the URL. So the worker never uses the request as the
 * key: the fragment's key carries a query of its own. The query exists in the cache only;
 * no page links to it, and the loader's "a URL with a query is not a screen" stays true.
 */
function cacheKey(request) {
	const url = new URL(request.url);
	if (request.headers.get('X-Screen') === '1') url.searchParams.set('x-screen', '1');
	return new Request(url.href);   // key only — the network request is the original
}

/**
 * The stored list's aliases: a screen's other addresses (Program's /programy/moje, Místa's
 * /mapa/plan), each mapped to its tab's address (App\Http\Precache). {} without a stored
 * list, or with one from before the list had aliases.
 */
function aliasesOf() {
	return currentCache()
		.then(cache => cache && cache.match(SCOPE + 'precache.json'))
		.then(stored => (stored ? stored.json() : null))
		.then(list => (list && list.aliases && typeof list.aliases === 'object' ? list.aliases : {}));
}

/**
 * The key of the screen a page or fragment shows, for every address: an alias resolved to
 * its tab's address, any other path as it is, and the query dropped either way — /programy/moje
 * and /programy?den=… both show the stored /programy. A fragment's key carries x-screen=1,
 * as in cacheKey(). For an address that is a screen's own, without a query, it is the
 * same key as cacheKey()'s.
 */
function screenKey(request, aliases) {
	const url = new URL(request.url);
	url.search = '';
	// own keys only, and no ES2022 Object.hasOwn: the worker runs on Safari before 15.4 too
	if (Object.keys(aliases).includes(url.pathname) && typeof aliases[url.pathname] === 'string') {
		url.pathname = aliases[url.pathname];
	}
	if (request.headers.get('X-Screen') === '1') url.searchParams.set('x-screen', '1');
	return new Request(url.href);
}

/**
 * A screen's page and its fragment, fetched with the reader's cookie and stored under their
 * keys. X-Worker-Fill says it is the worker asking, not the reader looking, so the server
 * leaves a pending toast for the reader's own next page (App\Toast\Toasts::take()).
 */
function storeBoth(cache, url) {
	const generation = purges;
	const requests = [new Request(url, {headers: {'X-Worker-Fill': '1'}}), new Request(url, {headers: {'X-Screen': '1', 'X-Worker-Fill': '1'}})];
	return Promise.all(requests.map(request => fetch(request).then(response => {
		if (!storable(response)) {
			throw new Error(request.url + ' answered ' + response.status);
		}
		// rendered for the identity before a purge: dropped, the next refill() fetches it again;
		// one carrying a toast (a session found gone while it rendered) the same
		return unpurged(generation) && !toasted(response) ? cache.put(cacheKey(request), response) : null;
	})));
}

/** Two copies of one screen, compared without the attributes that change on every request. */
function sameScreen(a, b) {
	// \s, not a space: the templates put each attribute of the section on a line of its own
	const strip = html => html.replace(/\sdata-fetched-at="[^"]*"|\sdata-stale="1"/g, '');
	return strip(a) === strip(b);
}

function tell(clientId, message) {
	if (!clientId) {
		return Promise.resolve();
	}
	return self.clients.get(clientId).then(client => {
		if (client) {
			client.postMessage(message);
		}
	});
}

/** The server's precache list; `cache` is the fetch's cache mode. */
function fetchList(cache) {
	return fetch(SCOPE + 'precache.json', {cache}).then(response => {
		if (!response.ok) {
			throw new Error('precache.json answered ' + response.status);
		}
		return response.json();
	});
}

/**
 * Fills the cache `name` from `list`: every document (page and fragment) and every asset,
 * or the fill fails and the half-filled cache is deleted. The stored list goes in only
 * once they are all there — it is the completion marker newestComplete() looks for, and
 * what refill() later reads. Optional entries follow; they may fail.
 */
function fill(name, list) {
	return caches.open(name).then(cache => cache.match(SCOPE + 'precache.json').then(complete => {
		// Same version, same content: a cache that already holds its list is complete, and it
		// may be the one the active worker serves (a new sw.js, unchanged assets), so it is
		// neither refetched nor — on a failed request — deleted.
		if (complete) {
			return null;
		}
		return Promise.all([
			...list.documents.map(url => storeBoth(cache, url)),
			cache.addAll(list.assets),
		])
			// written last: a cache holding its list is a complete one
			.then(() => cache.put(SCOPE + 'precache.json', new Response(JSON.stringify(list), {headers: {'Content-Type': 'application/json'}})))
			// one by one, and a failure ignored: a large PDF must not hold the shell hostage
			.then(() => list.optional.reduce((done, url) => done.then(() => fetch(url)
				.then(response => (storable(response) ? cache.put(cacheKey(new Request(url)), response) : null))
				.catch(() => null)), Promise.resolve()))
			// a cache another fill of this version completed meanwhile is that fill's good copy
			// — possibly the only one left — so only a cache still without its marker goes
			.catch(e => cache.match(SCOPE + 'precache.json')
				.then(marker => (marker ? null : caches.delete(name)))
				.then(() => { throw e; }));
	}));
}

/** Whether `name` still exists and holds its completion marker, read through a fresh handle. */
function isComplete(name) {
	return caches.has(name).then(exists => (exists
		? caches.open(name).then(cache => cache.match(SCOPE + 'precache.json')).then(marker => Boolean(marker))
		: false));
}

/**
 * Makes `name` the cache this worker uses and drops every other cache of this event — only
 * once `name` is confirmed to exist and be complete. Two fills of one version (a new worker's
 * install and an old worker's checkVersion()) could delete it under the other's handle; then
 * adopting it would have deleted the last good copy too, /offline included. Resolves true
 * when it adopted.
 */
function adopt(name) {
	if (name === null) {
		// nothing complete was found: that is no reason to delete what is there, which may
		// be a cache another worker is still filling
		return Promise.resolve(false);
	}
	return isComplete(name).then(complete => {
		if (!complete) {
			return false;
		}
		cacheName = name;
		return caches.keys()
			.then(keys => Promise.all(keys.filter(key => MINE.test(key) && key !== cacheName).map(key => caches.delete(key))))
			.then(() => true);
	});
}

/** Informational: nothing reloads, a reader in the middle of the timeline is not interrupted. */
function announce() {
	return self.clients.matchAll({type: 'window'})
		.then(list => list.forEach(client => client.postMessage({type: 'sw-activated', version: cacheName && cacheName.slice(PREFIX.length)})));
}

/**
 * Whether a newer worker has taken over from this one. A replaced worker's late check must
 * neither fill nor adopt: it would delete the new worker's cache. self.serviceWorker is
 * missing in older engines, and there the check proceeds.
 */
function superseded() {
	return Boolean(self.serviceWorker && self.registration.active !== self.serviceWorker);
}

/**
 * A deploy changes the list's version but not this file, so the browser never installs
 * again; this does what install would. Once per worker lifetime, after a page came from
 * the network: a different version on the server is filled into a cache of its own,
 * adopted, and announced. Any failure leaves the current cache as it is.
 */
function checkVersion() {
	if (versionChecked) {
		return Promise.resolve();
	}
	// a worker on its way in fills this version itself; two fills of one cache is how the
	// offline copy was lost. Not marked as checked: the next page may try again.
	if (self.registration.installing || self.registration.waiting) {
		return Promise.resolve();
	}
	versionChecked = true;
	return Promise.all([
		// past the HTTP cache: a conditional request, 304 when nothing changed
		fetchList('no-cache'),
		currentCache().then(cache => cache && cache.match(SCOPE + 'precache.json')).then(stored => (stored ? stored.json() : null)),
	])
		.then(([fresh, stored]) => {
			if (stored !== null && stored.version === fresh.version) {
				return null;
			}
			const name = PREFIX + fresh.version;
			if (superseded()) {
				return null;
			}
			return fill(name, fresh).then(() => (superseded() ? null : adopt(name).then(adopted => (adopted ? announce() : null))));
		})
		.catch(() => null);
}

// --- install and activate ---------------------------------------------------

self.addEventListener('install', event => {
	// a failure fails the install; the browser tries again on the next page
	event.waitUntil(fetchList('no-store')
		.then(list => fill(PREFIX + list.version, list)
			.then(() => isComplete(PREFIX + list.version))
			.then(complete => {
				if (!complete) {
					// deleted under this fill by another one: fail, the browser retries later
					throw new Error('the precache was lost while it filled');
				}
				cacheName = PREFIX + list.version;
			}))
		.then(() => self.skipWaiting()));
});

self.addEventListener('activate', event => {
	event.waitUntil((cacheName !== null ? Promise.resolve(cacheName) : newestComplete())
		.then(name => adopt(name))
		.then(adopted => {
			if (!adopted) {
				// the name install filled is gone or incomplete: currentCache() must look for
				// the newest complete cache rather than open an empty one under that name
				cacheName = null;
			}
		})
		.then(() => self.clients.claim())
		.then(announce));
});

// --- fetch -------------------------------------------------------------------

self.addEventListener('fetch', event => {
	const request = event.request;
	const url = new URL(request.url);
	// a photo: the provider's, cross-origin, or one of the event's demo files
	if (request.method === 'GET' && request.destination === 'image' && (url.origin !== self.location.origin || url.pathname.startsWith('/events/' + SLUG + '/demo/'))) {
		event.respondWith(photo(event, url));
		return;
	}
	if (url.origin !== self.location.origin) {
		return;   // every other cross-origin request (the map's iframe): the browser's business
	}
	const inScope = url.pathname.startsWith(BASE);

	if (request.method !== 'GET') {
		// A login or a logout. Whatever is cached was rendered for the identity before it,
		// so every page and fragment goes once the server has answered and before that
		// answer (and the redirect's GET) reaches the page. A POST that never gets an
		// answer — a login tapped with no signal — changed nothing and purges nothing. A push
		// subscribe changes no rendered HTML (the toggle's state lives in the browser's
		// PushManager), and purging there would leave the offline copy empty,
		// /offline included, until the next full navigation, because refill() runs only
		// from page().
		if (inScope && !url.pathname.startsWith(BASE + 'admin/') && !url.pathname.startsWith(BASE + 'push/')) {
			// …and one that never reaches the server goes back where the reader was, where the
			// shell says so in a toast — never the browser's own error page, which an installed
			// iOS app has no Back button out of. Known to be offline, it is not even tried.
			event.respondWith(self.navigator.onLine === false
				? offlineRedirect(request, false)
				: fetch(request).then(response => purgeHtml().catch(() => null).then(() => refillInPlace(event, response)), () => offlineRedirect(request)));
		}
		return;
	}

	if (inScope) {
		// the pairing poll goes to the network untouched and is never stored: it has to reach
		// the server every 5 s, and it is a GET, so it purges nothing either. So does the login
		// address, /prihlaseni?kod=…: its query is a secret that no cache may keep, and without
		// a signal the browser says so itself
		if (url.pathname.startsWith(BASE + 'admin/') || url.pathname.startsWith(BASE + 'push/') || url.pathname === BASE + 'precache.json' || url.pathname === BASE + 'profil/propojit/stav' || url.pathname === BASE + 'prihlaseni') {
			return;
		}
		if (request.mode === 'navigate') {
			event.respondWith(page(event));
		} else if (request.headers.get('X-Screen') === '1') {
			event.respondWith(request.cache === 'no-cache' ? fragmentFromNetwork(event) : fragmentFromCache(event));
		}
		return;
	}

	// a /js/<8 hex>/ path is content-addressed: the segment is the whole script tree's
	// version (App\Http\ScriptVersion); the fonts and the icons never change in place: a
	// changed file gets a new name
	if ((url.searchParams.has('v') && new RegExp('^/((events/' + SLUG + '|css)/)?[a-z]+\\.(css|js)$').test(url.pathname)) || /^\/js\/[0-9a-f]{8}\//.test(url.pathname) || url.pathname.startsWith('/fonts/') || url.pathname.startsWith('/vendor/')) {
		event.respondWith(cacheFirst(event));
	} else if (url.pathname.startsWith('/events/' + SLUG + '/')) {
		event.respondWith(staleWhileRevalidate(event));
	}
	// anything else — /health, another event's files — is the browser's
});

/**
 * Every page and fragment — everything stored as text/html — out of every cache of this
 * event: a fill still running holds pages of the identity before, too.
 */
function purgeHtml() {
	purges += 1;   // first, synchronously: a write already on its way is now stale
	return caches.keys().then(keys => Promise.all(keys.filter(key => MINE.test(key)).map(key => caches.open(key)
		.then(cache => cache.keys().then(requests => Promise.all(requests.map(request => cache.match(request)
			.then(response => (response && (response.headers.get('Content-Type') || '').startsWith('text/html') ? cache.delete(request) : null)))))))));
}

/** The participant id a full page was rendered for (its push-identity meta), '' logged out. */
function identityOf(html) {
	const found = html.match(/<meta name="push-identity" content="([^"]*)">/);
	return found ? found[1] : null;
}

/**
 * A page fresh from the network says who the cookie belongs to now. Any stored page
 * rendered for somebody else means a login or logout this worker never saw — one posted
 * while it was still installing, before it controlled the page — and every stored page
 * and fragment goes, as the purge on write would have done; refill() then puts them back
 * for the identity in the cookie. Without this, a refresh that outlasts NETWORK_TIMEOUT
 * served the copy from before the login, and the reader looked logged out.
 */
function reconcile(key, html, stored) {
	const who = identityOf(html);
	if (who === null) {
		return Promise.resolve();
	}
	return currentCache().then(cache => cache && cache.keys()
		.then(requests => Promise.all(requests
			// the copy this page just replaced is skipped; one it did not replace (a page with a
			// toast is never stored) is as old as any other and counts
			.filter(request => (!stored || request.url !== key.url) && !new URL(request.url).searchParams.has('x-screen'))
			.map(request => cache.match(request).then(response => (response && (response.headers.get('Content-Type') || '').startsWith('text/html')
				? response.text().then(identityOf)
				: null)))))
		.then(identities => (identities.some(other => other !== null && other !== who) ? purgeHtml() : null)));
}

/**
 * After a purge the next page that arrives from the network puts back every precached
 * document that is missing, rendered for the identity now in the cookie. Without it a
 * reader who logs in at home and opens only their profile would find no Program screen
 * the next time the signal is gone.
 */
function refill() {
	return currentCache().then(cache => cache && cache.match(SCOPE + 'precache.json')
		.then(stored => (stored ? stored.json() : null))
		.then(list => list && Promise.all(list.documents.map(url => Promise.all([
			cache.match(cacheKey(new Request(url)), {ignoreVary: true}),
			cache.match(cacheKey(new Request(url, {headers: {'X-Screen': '1'}})), {ignoreVary: true}),
		]).then(([full, fragment]) => (full && fragment ? null : storeBoth(cache, url).catch(() => null)))))));
}

/**
 * A register, unregister or swap www/js/shell/write.js answers in place (`X-Write: 1`, answered
 * `{"next", "ok"}`) is followed by no navigation, so no page() refills what the purge took:
 * the worker refills it here, for the identity in the cookie, which such a write leaves as it
 * was. Any other write lands on a page, whose page() refills. Returns `response` as it is.
 */
function refillInPlace(event, response) {
	if (event.request.headers.get('X-Write') === '1' && response.ok) {
		event.waitUntil(response.clone().json()
			.then(body => (body && typeof body.ok === 'boolean' ? refill() : null))
			.catch(() => null));
	}
	return response;
}

/**
 * Where a write that never reached the server sends the reader: back to the page it was
 * sent from, plus #offline, which www/js/shell/toast.js turns into the offline toast and then
 * strips. The page comes from the cache like any other offline navigation. Only a
 * same-origin referrer is a place to go back to (its own hash dropped); without one — or
 * with one from elsewhere — it is the event's home, never a bare "#offline" on nothing.
 * A plain form gets a 303, so the browser follows it with a GET. A write sent by
 * www/js/shell/write.js (`X-Write: 1`) gets the target as `{"next"}`, as the server would
 * answer it, and lands there in place of its entry. `tried` false adds `sent: false`: the
 * write certainly never left the phone, so a login by an address from KissJ keeps its page
 * and its unused token (a fetch that failed may have reached the server all the same).
 */
function offlineRedirect(request, tried = true) {
	let target = SCOPE;
	if (request.referrer) {
		try {
			const from = new URL(request.referrer);
			if (from.origin === self.location.origin) {
				from.hash = '';
				target = from.href;
			}
		} catch (e) {
			// "about:client" or worse: home it is
		}
	}
	if (request.headers.get('X-Write') === '1') {
		return new Response(JSON.stringify({next: target + '#offline', ...(tried ? {} : {sent: false})}), {headers: {'Content-Type': 'application/json'}});
	}
	return Response.redirect(target + '#offline', 303);
}

/**
 * A page carries the identity — the app bar, the registered marks — so it comes from the
 * network whenever the network answers: yesterday's login state shown instantly and fixed
 * later is a lie the reader notices. A slow network (3 s) or none at all gets the cached
 * copy, and a page never cached gets the offline page. A server error (5xx) gets the
 * cached copy too when there is one; a 4xx is an answer and passes through.
 *
 * The cached copy is the one kept for the exact address, else the one kept for its screen
 * (screenKey()): a view address such as /programy/moje is an alias of /programy, and an
 * address with a query (/programy?den=…) shows the same screen as the one without. Only a
 * failed fetch falls through to /offline; the timer and a 5xx try the two copies and
 * otherwise keep waiting, or pass the server's error page through. An alias without a query
 * is stored under its screen's key, so a visit to /programy/moje refreshes the /programy
 * copy; an address with a query is stored under its own.
 *
 * A page that carries a toast is shown and not stored (toasted()); reconcile() and refill()
 * still run, so the copy the offline cache gets is fetched again without it.
 */
function page(event) {
	const request = event.request;
	const exact = cacheKey(request);
	const generation = purges;
	// never rejects: a stored list that cannot be read is a list without aliases
	const screen = aliasesOf().then(aliases => screenKey(request, aliases)).catch(() => screenKey(request, {}));
	const cachedCopy = () => match(exact).then(hit => hit || screen.then(key => (key.url === exact.url ? undefined : match(key))));
	const fallback = () => cachedCopy()
		.then(hit => hit || match(SCOPE + 'offline'))
		.then(hit => hit || Response.error());
	if (self.navigator.onLine === false) {
		return fallback();
	}
	// the answer goes to the reader as soon as it arrives; only storing waits for the screen key
	const network = fetch(request).then(response => {
		if (!storable(response)) {
			return {response, stored: Promise.resolve()};
		}
		// both copies taken now, before the page reads the body
		const kept = toasted(response) ? null : response.clone();
		const html = response.clone().text();
		return {
			response,
			stored: screen.then(found => {
				// for an address without a query the screen's key: itself, or the tab of an alias
				const key = new URL(request.url).search === '' ? found : exact;
				return Promise.all([kept && putHtml(generation, key, kept), html])
					.then(([, text]) => reconcile(key, text, kept !== null));
			}).then(refill),
		};
	});
	event.waitUntil(network
		.then(result => result.stored.catch(() => null).then(() => (storable(result.response) ? checkVersion() : null)))
		.catch(() => null));
	return new Promise(resolve => {
		let done = false;
		const finish = value => {
			if (!done) {
				done = true;
				resolve(value);
			}
		};
		// a copy that cannot be read is no copy: the page keeps waiting for the network
		const timer = setTimeout(() => cachedCopy().then(hit => {
			if (hit) {
				finish(hit);
			}
		}, () => null), NETWORK_TIMEOUT);
		network.then(result => {
			clearTimeout(timer);
			if (result.response.status >= 500) {
				// the server is up but failing — php-fpm down, nginx's gateway error, an
				// overload: a saved copy beats the error page. Without one the error page is
				// the truth, so it passes through rather than /offline.
				cachedCopy().then(hit => finish(hit || result.response), () => finish(result.response));
				return;
			}
			finish(result.response);
		}, () => {
			clearTimeout(timer);
			finish(fallback());
		});
	});
}

/**
 * The loader's first fetch of a screen (load()): the cached copy at once, the network behind
 * it. A copy that turns out to differ from the server's is reported to the page
 * (screen-updated), which revalidates it — one navigation is one fetch here and one read
 * in the page, never two fetches.
 */
function fragmentFromCache(event) {
	const request = event.request;
	const key = cacheKey(request);
	const generation = purges;
	return match(key).then(hit => {
		const before = hit ? hit.clone() : null;
		const network = fetch(request).then(response => {
			if (!storable(response)) {
				return {response, stored: Promise.resolve()};
			}
			const copy = response.clone();
			const stored = Promise.all([before ? before.text() : null, copy.clone().text()])
				// a fragment with a toast is shown, compared and never stored
				.then(([old, fresh]) => (toasted(response) ? Promise.resolve() : putHtml(generation, key, copy)).then(() => {
					if (old !== null && !sameScreen(old, fresh)) {
						return tell(event.clientId, {type: 'screen-updated', path: new URL(request.url).pathname});
					}
					return null;
				}));
			return {response, stored};
		});
		event.waitUntil(network.then(result => result.stored).catch(() => null));
		return hit ? fromCache(hit) : network.then(result => result.response);
	});
}

/** The loader's background revalidation (cache: 'no-cache'): the network, the cache only when there is none. */
function fragmentFromNetwork(event) {
	const request = event.request;
	const key = cacheKey(request);
	const generation = purges;
	return fetch(request).then(response => {
		if (storable(response) && !toasted(response)) {
			event.waitUntil(putHtml(generation, key, response.clone()));
		}
		return response;
	}, () => match(key).then(hit => (hit ? fromCache(hit) : Response.error())));
}

/**
 * A cached fragment, marked: the loader does not take one for news, nor shows one rendered for
 * another reader while the server answers (www/js/loader/loader.js).
 */
function fromCache(response) {
	const headers = new Headers(response.headers);
	headers.set('X-From-Cache', '1');
	return new Response(response.body, {status: response.status, statusText: response.statusText, headers});
}

/**
 * A content-hashed asset, or a file under /fonts/ or /vendor/: its URL changes when its
 * bytes do, so a cached copy is always right.
 */
function cacheFirst(event) {
	return match(event.request).then(hit => hit || fetch(event.request).then(response => {
		if (storable(response)) {
			event.waitUntil(put(event.request, response.clone()));
		}
		return response;
	}));
}

/**
 * The program provider's origin, read off the stored list (App\Http\Precache): the one
 * other origin whose photos are kept. null for a `local` event, without a stored list, or
 * with one from before the list had it.
 */
function imageOriginOf() {
	return currentCache()
		.then(cache => cache && cache.match(SCOPE + 'precache.json'))
		.then(stored => (stored ? stored.json() : null))
		.then(list => (list && typeof list.imageOrigin === 'string' ? list.imageOrigin : null));
}

/**
 * A photo, cache-first in IMAGES: a photo never changes under its URL (kissj gives a
 * changed image a new name, contract 3.1, and so does a changed demo file). A miss goes to the network,
 * and a whole answer is kept under the URL, the cap then enforced. The provider's photo is
 * a `cors` answer (the <img> asks with crossorigin="anonymous"), so storable() and its
 * `basic` do not apply; an opaque answer is never kept, its status unreadable and its size
 * padded against the quota. A failed fetch rejects, so the <img> errors and its frame keeps
 * the event's mark. An image of any other origin goes straight to the network: the handler
 * cannot read the stored list synchronously to leave it to the browser, and the page's
 * img-src admits no other origin anyway.
 */
function photo(event, url) {
	const kept = url.origin === self.location.origin
		? Promise.resolve(true)
		: imageOriginOf().then(origin => origin === url.origin, () => false);
	return kept.then(keep => (keep
		? caches.open(IMAGES).then(cache => cache.match(url.href, {ignoreVary: true}).then(hit => hit || fetch(event.request).then(response => {
			if (response.ok && response.type !== 'opaque') {
				// put first, then trim: the photo just seen is the newest, never the one dropped
				event.waitUntil(cache.put(url.href, response.clone()).then(trimImages).catch(() => null));
			}
			return response;
		})))
		: fetch(event.request)));
}

/** Drops the oldest photos past IMAGE_CAP; keys() lists them in insertion order. */
function trimImages() {
	return caches.open(IMAGES).then(cache => cache.keys()
		.then(keys => Promise.all(keys.slice(0, Math.max(0, keys.length - IMAGE_CAP)).map(key => cache.delete(key)))));
}

/** An event file without a version (a logo replaced in place): the copy now, the new one next time. */
function staleWhileRevalidate(event) {
	const request = event.request;
	// nginx and .htaccess give the extension-matched files under /events/<slug>/ (png, svg,
	// jpg, webp, ico, woff2, …) a year of immutable — site.webmanifest is not among them —
	// so a plain fetch would read the browser's HTTP cache and a replaced logo would never
	// reach a returning visitor; no-cache forces a conditional request, answered 304 when
	// nothing changed.
	const network = fetch(request, {cache: 'no-cache'}).then(response => {
		if (storable(response)) {
			return put(request, response.clone()).then(() => response);
		}
		return response;
	});
	event.waitUntil(network.catch(() => null));
	return match(request).then(hit => hit || network);
}

// --- push --------------------------------------------------------------------

self.addEventListener('push', event => {
	// json() throws synchronously on a payload that is not JSON — before waitUntil,
	// so the push would be dropped rather than shown. Anything unparseable is still
	// worth telling the reader about, as plain text under the default title.
	let data = {title: 'Notifikace', body: ''};
	if (event.data) {
		try {
			const parsed = event.data.json();
			data = parsed && typeof parsed === 'object' ? parsed : {title: 'Notifikace', body: event.data.text()};
		} catch (e) {
			data = {title: 'Notifikace', body: event.data.text()};
		}
	}
	event.waitUntil(self.registration.showNotification(data.title || 'Notifikace', {
		body: data.body || '',
		icon: data.icon || undefined,
		data: {url: typeof data.url === 'string' ? data.url : null},
	})
		// the open app refreshes Nástěnka and the home screen — and the Program screen for a programme message —
		// now, rather than whenever the reader next opens the tab
		.then(() => self.clients.matchAll({type: 'window', includeUncontrolled: true}))
		.then(list => list
			.filter(client => client.url.startsWith(SCOPE))
			.forEach(client => client.postMessage({type: 'news-updated', programme: typeof data.programme === 'number' ? data.programme : null}))));
});

// The url comes from the payload, so it is checked rather than trusted: only a page inside
// this worker's own event opens; anything else falls back to the event's start. An open
// window of the event is reused — focused, then navigated — instead of opening another.
self.addEventListener('notificationclick', event => {
	event.notification.close();
	const scope = self.registration.scope;
	let target = scope;
	const wanted = event.notification.data && event.notification.data.url;
	if (typeof wanted === 'string') {
		try {
			const url = new URL(wanted, scope);
			if (url.href.startsWith(scope)) {
				target = url.href;
			}
		} catch (e) {
			// not a URL: the scope it is
		}
	}
	event.waitUntil(clients.matchAll({type: 'window', includeUncontrolled: true}).then(list => {
		const open = list.find(client => client.url.startsWith(scope));
		if (!open) {
			return clients.openWindow(target);
		}
		return open.focus()
			.then(client => client.navigate(target))
			.catch(() => clients.openWindow(target));
	}));
});
