<?php

declare(strict_types=1);

namespace Tests\Browser;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * Kde jsem on Plán (www/js/map/locate.js) on obrok27, whose plan has bounds: Chrome's
 * position and the permission for it are set over CDP. The dot stands where planPosition()
 * puts it at every zoom, a position off the plan or none leaves no dot and says why, the
 * watch lives only while the plan is on the screen, and nothing about it leaves the page.
 * Every position here is made up inside (or just outside) the plan's bounds.
 */
#[Group('browser')]
final class MapLocateTest extends BrowserTestCase
{
    private const string MAP = '[data-screen="/obrok27/mapa"]';

    /**
     * Counts the watches the page starts and ends. While `mute` is set a watch's answers are
     * dropped, a phone that says nothing; `fix` hands the page a position of the test's own.
     * A renewed question (getCurrentPosition) is kept for
     * the test to answer, and so are the waits of 20 s and more: `pass(ms)` ends them.
     */
    private const string SPY = <<<'JS'
        window.watches = {started: 0, cleared: 0};
        const geo = navigator.geolocation;
        const watch = geo.watchPosition.bind(geo);
        const clear = geo.clearWatch.bind(geo);
        const heard = fn => value => { if (!window.mute) { fn(value); } };
        geo.watchPosition = (ok, fail, options) => { window.watches.started += 1; window.fix = ok; return watch(heard(ok), heard(fail), options); };
        geo.clearWatch = id => { window.watches.cleared += 1; clear(id); };
        window.questions = [];
        geo.getCurrentPosition = (ok, fail, options) => { window.questions.push({ok, fail, options}); };
        window.waits = new Map();
        const set = window.setTimeout.bind(window);
        const unset = window.clearTimeout.bind(window);
        let next = 0;
        window.setTimeout = (fn, ms, ...args) => {
            if (!(ms >= 20000)) { return set(fn, ms, ...args); }
            next -= 1;
            window.waits.set(next, {fn, ms});
            return next;
        };
        window.clearTimeout = id => { if (!window.waits.delete(id)) { unset(id); } };
        window.pass = ms => Array.from(window.waits).forEach(([id, wait]) => { if (wait.ms === ms) { window.waits.delete(id); wait.fn(); } });
        JS;

    /** The dot against the plan: its share of the canvas and of its own style, its size, the circle's width and whether it is in the box. */
    private const string DOT = <<<'JS'
        const canvas = document.querySelector('[data-plan-canvas]').getBoundingClientRect();
        const box = document.querySelector('[data-plan]').getBoundingClientRect();
        const me = document.querySelector('.plan-me').getBoundingClientRect();
        const circle = document.querySelector('.plan-me-accuracy').getBoundingClientRect();
        const x = me.left + me.width / 2;
        const y = me.top + me.height / 2;
        return {
            x: (x - canvas.left) / canvas.width * 100,
            y: (y - canvas.top) / canvas.height * 100,
            size: me.width,
            circle: circle.width / canvas.width * 100,
            circleDx: circle.left + circle.width / 2 - x,
            circleDy: circle.top + circle.height / 2 - y,
            inView: x >= box.left && x <= box.right && y >= box.top && y <= box.bottom,
        };
        JS;

    private const string DOT_SHOWN = 'const me = document.querySelector(".plan-me"); return me !== null && me.getClientRects().length > 0;';

    protected function tearDown(): void
    {
        self::devTools()->execute('Emulation.clearGeolocationOverride');
        self::devTools()->execute('Browser.resetPermissions');
        self::script('sessionStorage.clear();');
        self::overrideViewport(self::VIEWPORT_WIDTH, self::VIEWPORT_HEIGHT);
        parent::tearDown();
    }

    /** @param 'granted'|'denied'|'prompt' $setting */
    private static function permission(string $setting): void
    {
        self::devTools()->execute('Browser.setPermission', ['permission' => ['name' => 'geolocation'], 'setting' => $setting, 'origin' => rtrim(self::baseUri(), '/')]);
    }

    /** Puts the reader at a share of obrok27's plan (0 to 100 is on it), $accuracy metres sure. */
    private static function stand(float $x, float $y, float $accuracy = 15): void
    {
        [$north, $south, $west, $east] = self::script('const d = document.querySelector("[data-plan]").dataset; return [d.north, d.south, d.west, d.east].map(Number);');
        self::devTools()->execute('Emulation.setGeolocationOverride', [
            'latitude' => $north - ($north - $south) * $y / 100,
            'longitude' => $west + ($east - $west) * $x / 100,
            'accuracy' => $accuracy,
        ]);
    }

    private static function openPlan(string $slug = 'obrok27'): void
    {
        self::visit('/' . $slug . '/mapa/plan');
        self::waitFor('const root = document.querySelector("[data-map-root]"); const img = document.querySelector("[data-plan-img]"); return document.readyState === "complete" && root !== null && root.dataset.mapReady === "1" && img.naturalHeight > 0;');
        self::script(self::SPY);
    }

    private static function says(string $text): void
    {
        self::waitFor('return document.querySelector("[data-plan-locate-status]").innerText.trim() === arguments[0];', [$text]);
        self::assertFalse(self::script(self::DOT_SHOWN), 'no dot beside "' . $text . '"');
    }

    private static function watches(): int
    {
        return (int) self::script('return window.watches.started - window.watches.cleared;');
    }

    /** Ends the wait of $ms once the page is in it. */
    private static function pass(int $ms): void
    {
        self::waitFor('return Array.from(window.waits.values()).some(wait => wait.ms === arguments[0]);', [$ms]);
        self::script('window.pass(arguments[0]);', [$ms]);
    }

    /** @return array<string, array{string}> */
    public static function events(): array
    {
        return ['obrok27' => ['obrok27'], 'navigamus27' => ['navigamus27']];
    }

    #[DataProvider('events')]
    public function testATapPutsTheDotWhereTheReaderStands(string $slug): void
    {
        self::permission('granted');
        self::openPlan($slug);
        self::stand(70, 80);
        for ($i = 0; $i < 4; $i++) {
            self::tap('[data-plan-zoom="in"]');
        }
        self::script('const box = document.querySelector("[data-plan]"); box.scrollLeft = 0; box.scrollTop = 0;');
        self::assertFalse(self::script(self::DOT_SHOWN), 'nothing before a tap');
        self::assertSame(0, self::watches());

        self::tap('[data-plan-locate]');
        self::waitFor(self::DOT_SHOWN);

        $at = self::script(self::DOT);
        self::assertEqualsWithDelta(70, $at['x'], 1);
        self::assertEqualsWithDelta(80, $at['y'], 1);
        self::assertTrue($at['inView'], (string) json_encode($at));
        self::assertGreaterThan(0, $at['circle']);
        self::assertEqualsWithDelta(0, $at['circleDx'], 1);
        self::assertEqualsWithDelta(0, $at['circleDy'], 1);
        self::assertSame('true', self::script('return document.querySelector("[data-plan-locate]").getAttribute("aria-pressed");'));

        // another scale: the same point of the drawing, the same dot, a circle that scales with the plan
        self::tap('[data-plan-zoom="out"]');
        self::tap('[data-plan-zoom="out"]');
        $out = self::script(self::DOT);
        self::assertEqualsWithDelta($at['x'], $out['x'], 0.5);
        self::assertEqualsWithDelta($at['y'], $out['y'], 0.5);
        self::assertEqualsWithDelta($at['size'], $out['size'], 0.01);
        self::assertEqualsWithDelta($at['circle'], $out['circle'], 0.1);
    }

    public function testOutsideThePlanThereIsNoDot(): void
    {
        self::permission('granted');
        self::openPlan();
        self::stand(50, 50);
        self::tap('[data-plan-locate]');
        self::waitFor(self::DOT_SHOWN);

        self::stand(104, 50);
        self::says('Jsi mimo plán areálu.');
        self::stand(40, 50);
        self::waitFor(self::DOT_SHOWN);
        self::assertSame('', self::script('return document.querySelector("[data-plan-locate-status]").innerText.trim();'));
    }

    public function testARefusedPermissionSaysSo(): void
    {
        self::permission('denied');
        self::openPlan();
        self::tap('[data-plan-locate]');
        self::says('Poloha není povolená. Povol ji v nastavení prohlížeče.');
        self::assertSame('false', self::script('return document.querySelector("[data-plan-locate]").getAttribute("aria-pressed");'));

        self::permission('granted');
        // an override without coordinates is Chrome's "position unavailable"
        self::devTools()->execute('Emulation.setGeolocationOverride');
        self::tap('[data-plan-locate]');
        self::says('Polohu se nepodařilo zjistit.');
    }

    /** The refusal is about a tap on the plan: a reader who comes back to it later does not meet it again. */
    public function testARefusalIsGoneOnceThePlanIsLeft(): void
    {
        self::permission('denied');
        self::openPlan();
        self::tap('[data-plan-locate]');
        self::says('Poloha není povolená. Povol ji v nastavení prohlížeče.');

        self::tap('.tabbar a[href="/obrok27/profil"]');
        self::waitFor('return document.querySelector(arguments[0]).hidden;', [self::MAP]);
        self::tap('.tabbar a[href="/obrok27/mapa"]');
        self::waitFor('return !document.querySelector(arguments[0]).hidden && location.pathname === "/obrok27/mapa/plan";', [self::MAP]);
        self::assertSame('', self::script('return document.querySelector("[data-plan-locate-status]").innerText.trim();'));
        self::assertSame(1, self::script('return window.watches.started;'), 'nothing was asked without a tap');
    }

    /** The plan left while the first fix is awaited: the watch goes on when it is shown again, and that fix centres it. */
    public function testAFirstFixAfterAPauseStillCentresThePlan(): void
    {
        self::permission('granted');
        self::openPlan();
        self::stand(95, 95);
        for ($i = 0; $i < 4; $i++) {
            self::tap('[data-plan-zoom="in"]');
        }
        self::script('const box = document.querySelector("[data-plan]"); box.scrollLeft = 0; box.scrollTop = 0; window.mute = true;');
        self::tap('[data-plan-locate]');
        self::waitFor('return window.watches.started === 1;');

        self::tap('.tabbar a[href="/obrok27/profil"]');
        self::waitFor('return document.querySelector(arguments[0]).hidden;', [self::MAP]);
        self::assertSame(0, self::watches());
        self::script('window.mute = false;');
        self::tap('.tabbar a[href="/obrok27/mapa"]');
        self::waitFor(self::DOT_SHOWN);
        self::assertTrue(self::script(self::DOT)['inView'], (string) json_encode(self::script(self::DOT)));
    }

    public function testAWatchThatNeverFindsTheReaderSaysSo(): void
    {
        self::permission('granted');
        self::openPlan();
        self::stand(50, 50);
        self::script('window.mute = true;');
        self::tap('[data-plan-locate]');
        self::pass(20000);
        self::says('Polohu se nepodařilo zjistit.');
        self::assertSame(1, self::watches(), 'the watch goes on');

        self::script('window.mute = false;');
        self::stand(51, 50);
        self::waitFor(self::DOT_SHOWN);
        self::assertSame('', self::script('return document.querySelector("[data-plan-locate-status]").innerText.trim();'));
    }

    /** The 20 s do not run while Chrome's permission question is open, and start with its answer. */
    public function testTheWaitStartsWithTheAnswerToThePermissionQuestion(): void
    {
        self::permission('prompt');
        self::openPlan();
        self::script('window.mute = true;');
        self::tap('[data-plan-locate]');
        $state = self::asyncScript('const done = arguments[arguments.length - 1]; navigator.permissions.query({name: "geolocation"}).then(status => done(status.state));');
        self::assertSame('prompt', $state);
        $waits = 'return Array.from(window.waits.values(), wait => wait.ms);';
        self::assertSame([1, [60000]], [self::watches(), self::script($waits)]);

        self::permission('granted');
        self::waitFor('return Array.from(window.waits.values()).some(wait => wait.ms === 20000);');
        self::assertSame([20000], self::script($waits), 'one wait, from the answer');
    }

    /** A browser that says `prompt` whatever the reader answered: 60 s without a fix are said all the same. */
    public function testAPermissionThatStaysAQuestionDoesNotSilenceTheMessage(): void
    {
        self::permission('prompt');
        self::openPlan();
        self::stand(50, 50);
        self::script('window.mute = true;');
        self::tap('[data-plan-locate]');
        self::pass(60000);
        self::says('Polohu se nepodařilo zjistit.');
        self::assertSame(1, self::watches(), 'the watch goes on');

        // Chrome itself finds nobody while its question is unanswered, so the test hands in the
        // fix of a browser that found the reader and still says `prompt`
        self::script('const d = document.querySelector("[data-plan]").dataset; window.fix({coords: {latitude: (Number(d.north) + Number(d.south)) / 2, longitude: (Number(d.west) + Number(d.east)) / 2, accuracy: 15}});');
        self::assertTrue(self::script(self::DOT_SHOWN));
        self::assertSame('prompt', self::asyncScript('const done = arguments[arguments.length - 1]; navigator.permissions.query({name: "geolocation"}).then(status => done(status.state));'));
        self::pass(60000);
        self::assertSame(1, self::script('return window.questions.length;'), 'its fixes prove the permission: the renewed question is asked');
        self::assertSame('', self::script('return document.querySelector("[data-plan-locate-status]").innerText.trim();'));
    }

    /** A permission that ended while the watch was not told: the browser would ask, and nobody tapped. */
    public function testAPermissionThatEndedIsNotAskedForAgain(): void
    {
        self::permission('granted');
        self::openPlan();
        self::stand(50, 50);
        self::asyncScript('const done = arguments[arguments.length - 1]; navigator.permissions.query({name: "geolocation"}).then(status => { window.permission = status; done(true); });');
        self::tap('[data-plan-locate]');
        self::waitFor(self::DOT_SHOWN);

        self::script('window.mute = true;');
        self::permission('prompt');
        self::waitFor('return window.permission.state === "prompt";');
        self::pass(60000);

        self::says('Polohu se nepodařilo zjistit.');
        self::assertSame(0, self::script('return window.questions.length;'));
    }

    /** Fixes that stop: a renewed question that finds the reader keeps the dot, one that fails takes it away. */
    public function testFixesThatStopAreAskedAboutOnce(): void
    {
        self::permission('granted');
        self::openPlan();
        self::stand(50, 50);
        self::tap('[data-plan-locate]');
        self::waitFor(self::DOT_SHOWN);

        self::pass(60000);
        self::assertSame([['enableHighAccuracy' => true, 'maximumAge' => 0, 'timeout' => 20000]], self::script('return window.questions.map(q => q.options);'));
        self::assertTrue(self::script(self::DOT_SHOWN), 'the dot stays while the answer is awaited');
        self::script('const d = document.querySelector("[data-plan]").dataset; window.questions[0].ok({coords: {latitude: (Number(d.north) + Number(d.south)) / 2, longitude: (Number(d.west) + Number(d.east)) / 2, accuracy: 15}});');
        self::assertTrue(self::script(self::DOT_SHOWN), 'a phone lying still');
        self::assertSame('', self::script('return document.querySelector("[data-plan-locate-status]").innerText.trim();'));

        self::pass(60000);
        self::script('window.questions[1].fail({code: 3});');
        self::says('Polohu se nepodařilo zjistit.');
        self::assertFalse(self::script('return document.querySelector(".plan-me-accuracy").getClientRects().length > 0;'));
        self::assertSame(1, self::watches(), 'the watch goes on');
        self::stand(52, 50);
        self::waitFor(self::DOT_SHOWN);
    }

    public function testALateAnswerAfterLeavingPlanDoesNothing(): void
    {
        self::permission('granted');
        self::openPlan();
        self::stand(50, 50);
        self::tap('[data-plan-locate]');
        self::waitFor(self::DOT_SHOWN);
        self::pass(60000);
        $seen = 'return [document.querySelector(".plan-me").hidden, document.querySelectorAll("[data-locate-says]:not([hidden])").length, window.waits.size, window.watches.started - window.watches.cleared];';

        self::tap('#map-tab-google');
        self::waitFor('return document.querySelector("[data-map-root]").dataset.view === "google";');
        self::script('window.questions[0].ok({coords: {latitude: 50.34, longitude: 15.934, accuracy: 15}});');
        self::assertSame([true, 0, 0, 0], self::script($seen), 'a late fix');
        self::script('window.questions[0].fail({code: 3});');
        self::assertSame([true, 0, 0, 0], self::script($seen), 'a late failure');
    }

    public function testLeavingPlanStopsTheWatch(): void
    {
        self::permission('granted');
        self::openPlan();
        self::stand(50, 50);
        self::tap('[data-plan-locate]');
        self::waitFor(self::DOT_SHOWN);
        self::assertSame(1, self::watches());

        self::tap('#map-tab-google');
        self::waitFor('return document.querySelector("[data-map-root]").dataset.view === "google";');
        self::assertSame(0, self::watches(), 'Mapa');
        self::tap('#map-tab-plan');
        self::waitFor(self::DOT_SHOWN);
        self::assertSame(1, self::watches(), 'Plán again, without a tap');

        self::tap('.tabbar a[href="/obrok27/nastenka"]');
        self::waitFor('const s = document.querySelector(\'[data-screen="/obrok27/nastenka"]\'); return !!s && !s.hidden;');
        self::assertSame(0, self::watches(), 'another tab');
        self::tap('.tabbar a[href="/obrok27/mapa"]');
        self::waitFor('return !document.querySelector(\'' . self::MAP . '\').hidden;');
        self::waitFor(self::DOT_SHOWN);
        self::assertSame(1, self::watches());

        // a new document starts without the watch
        self::openPlan();
        self::assertSame('false', self::script('return document.querySelector("[data-plan-locate]").getAttribute("aria-pressed");'));
        self::assertFalse(self::script(self::DOT_SHOWN));
    }

    /** The loader's refresh, of Místa on show and of Místa hidden, leaves the dot, the message and the button alone. */
    public function testARefreshKeepsWhatTheReaderSees(): void
    {
        self::permission('granted');
        self::openPlan();
        self::stand(60, 40);
        self::tap('[data-plan-locate]');
        self::waitFor(self::DOT_SHOWN);
        $refresh = <<<'JS'
            const done = arguments[arguments.length - 1];
            const morph = [...document.scripts].map(s => s.src).find(src => /\/js\/[0-9a-f]{8}\//.test(src)).replace(/(\/js\/[0-9a-f]{8}\/).*/, '$1');
            Promise.all([import(morph + 'loader/morph.js'), import(morph + 'events.js'), fetch('/obrok27/mapa/plan', {headers: {'X-Screen': '1'}}).then(r => r.text())]).then(([m, e, html]) => {
                const section = document.querySelector('[data-screen="/obrok27/mapa"]');
                const fresh = new DOMParser().parseFromString(html, 'text/html').querySelector('[data-screen]');
                window.changes = [];
                const seen = new MutationObserver(list => list.forEach(c => window.changes.push(c.type + ' ' + (c.attributeName || ''))));
                section.querySelectorAll('.plan-me, .plan-me-area, [data-plan-locate-status], [data-plan-locate]').forEach(el => seen.observe(el, {attributes: true, childList: true, subtree: true, characterData: true}));
                m.patchAttributes(section, fresh);
                m.morphChildren(section, fresh);
                e.emitScreenMorphed(section);
                window.changes.push(...seen.takeRecords().map(c => c.type + ' ' + (c.attributeName || '')));
                seen.disconnect();
                done(window.changes);
            }, error => done(String(error)));
            JS;

        self::assertSame([], self::asyncScript($refresh), 'the dot on show');
        self::assertTrue(self::script(self::DOT_SHOWN));
        self::assertSame(1, self::watches());

        self::stand(104, 40);
        self::says('Jsi mimo plán areálu.');
        self::assertSame([], self::asyncScript($refresh), 'the message on show');

        self::stand(60, 40);
        self::waitFor(self::DOT_SHOWN);
        self::tap('.tabbar a[href="/obrok27/nastenka"]');
        self::waitFor('const s = document.querySelector(\'[data-screen="/obrok27/nastenka"]\'); return !!s && !s.hidden;');
        self::assertSame([], self::asyncScript($refresh), 'Místa hidden');
        self::assertSame(0, self::watches(), 'a refresh of the hidden screen starts nothing');
        self::tap('.tabbar a[href="/obrok27/mapa"]');
        self::waitFor(self::DOT_SHOWN);
    }

    /** A circle far wider than the plan is clipped to it: no scroll room is added, and the plan reads through it. */
    public function testAVagueFixLeavesThePlanReadable(): void
    {
        self::permission('granted');
        self::openPlan();
        $room = 'const box = document.querySelector("[data-plan]"); return [box.scrollWidth, box.scrollHeight];';
        $before = self::script($room);
        self::stand(50, 50, 5000);
        self::tap('[data-plan-locate]');
        self::waitFor(self::DOT_SHOWN);

        self::assertGreaterThan(100, self::script(self::DOT)['circle']);
        self::assertSame($before, self::script($room));
        self::assertLessThanOrEqual(0.2, (float) self::script('return getComputedStyle(document.querySelector(".plan-me-accuracy"), "::before").opacity;'));
    }

    public function testThePositionStaysOnThePhone(): void
    {
        self::permission('granted');
        self::openPlan();
        self::stand(50, 50);
        self::waitForPrecache('obrok27');
        // the warm-up has fetched its screens: the list is quiet before the tap
        self::waitFor('const n = performance.getEntriesByType("resource").length; const quiet = window.resourceCount === n; window.resourceCount = n; return quiet;');
        self::script('performance.clearResourceTimings(); window.sent = []; navigator.sendBeacon = url => { window.sent.push(String(url)); return true; };'
            . ' ["log", "info", "warn", "error", "debug"].forEach(name => { console[name] = (...args) => { window.sent.push(args.join(" ")); }; });');
        $storage = 'return JSON.stringify([Object.entries(localStorage), Object.entries(sessionStorage), document.cookie, location.href, history.state]);';
        $before = self::script($storage);

        self::tap('[data-plan-locate]');
        self::waitFor(self::DOT_SHOWN);
        usleep(500_000);

        self::assertSame([], self::script('return performance.getEntriesByType("resource").map(entry => entry.name);'));
        self::assertSame([], self::script('return window.sent;'));
        self::assertSame($before, self::script($storage));
    }
}
