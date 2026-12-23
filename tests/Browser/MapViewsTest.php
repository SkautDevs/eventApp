<?php

declare(strict_types=1);

namespace Tests\Browser;

use PHPUnit\Framework\Attributes\Group;

/**
 * Mapa with both views — Google's embed and the handbook plan — on obrok19, whose
 * config carries a sample plan for exactly this. The lane is hermetic, so Google's
 * iframe never loads here; the plan is self-hosted and does.
 */
#[Group('browser')]
final class MapViewsTest extends BrowserTestCase
{
    private const string ROOT = 'document.querySelector("[data-screen=\'/obrok19/mapa\'] [data-map-root]")';

    /** A fresh landing on Mapa with nothing remembered, wired by www/js/map/. */
    private static function openMap(): void
    {
        self::visit('/obrok19/mapa');
        self::script('sessionStorage.clear();');
        self::visit('/obrok19/mapa');
        self::waitFor('const root = ' . self::ROOT . '; return root !== null && root.dataset.mapReady === "1";');
    }

    /** A tap on Plán from the map, until the plan is drawn where Google's iframe lay, so that a tap on its controls reaches them. */
    private static function openPlanFromTheMap(): void
    {
        self::openMap();
        self::tap('[role="tab"][data-map-view="plan"]');
        self::waitFor('return document.querySelector("[data-plan-img]").getBoundingClientRect().width > 0;');
        self::waitForDrawnPage();
    }

    /** The plan has an address of its own: the pill pushes it, and Back walks the views. */
    public function testThePillPushesThePlanAndBackReturnsToTheMap(): void
    {
        self::openMap();
        self::assertSame('google', self::script('return ' . self::ROOT . '.dataset.view;'));
        $length = self::script('return history.length;');

        self::tap('[role="tab"][data-map-view="plan"]');
        self::waitFor('return ' . self::ROOT . '.dataset.view === "plan"'
            . ' && document.querySelector("[data-plan-img]").getBoundingClientRect().width > 0;');
        self::assertSame('/obrok19/mapa/plan', self::script('return location.pathname;'));
        self::assertSame($length + 1, self::script('return history.length;'), 'one entry for the plan');
        self::assertEquals(['screen' => '/obrok19/mapa', 'mapView' => 'plan'], self::script('return history.state;'));
        self::assertSame('true', self::script('return document.querySelector(\'[role="tab"][data-map-view="plan"]\').getAttribute("aria-selected");'));
        // the pill is a link the script did not follow (the state above is its push, not a load); it is now the current page
        self::assertSame('page', self::script('return document.querySelector(\'[role="tab"][data-map-view="plan"]\').getAttribute("aria-current");'));
        self::assertFalse(self::script('return document.querySelector(\'[role="tab"][data-map-view="google"]\').hasAttribute("aria-current");'));
        // the Google pane is hidden, not gone: its iframe keeps running behind the plan
        self::assertSame(1, self::script('return document.querySelectorAll("[data-map] iframe").length;'));

        // the view already on show pushes nothing
        self::tap('[role="tab"][data-map-view="plan"]');
        self::assertSame($length + 1, self::script('return history.length;'));

        self::$browser->back();
        self::waitFor('return location.pathname === "/obrok19/mapa" && ' . self::ROOT . '.dataset.view === "google";');
        self::assertSame('true', self::script('return document.querySelector(\'[role="tab"][data-map-view="google"]\').getAttribute("aria-selected");'));
        self::assertNull(self::script('return sessionStorage.getItem("mapView:obrok19");'));
    }

    /** A landing on the plan's address opens the plan, and an arrow key pushes the map's. */
    public function testThePlanAddressOpensThePlanAndAnArrowKeyPushes(): void
    {
        self::visit('/obrok19/mapa/plan');
        self::waitFor('const root = ' . self::ROOT . '; return root !== null && root.dataset.mapReady === "1" && root.dataset.view === "plan";');

        self::script('document.querySelector(\'[role="tab"][data-map-view="plan"]\').focus();'
            . ' document.activeElement.dispatchEvent(new KeyboardEvent("keydown", {key: "ArrowLeft", bubbles: true}));');
        self::waitFor('return location.pathname === "/obrok19/mapa" && ' . self::ROOT . '.dataset.view === "google";');
        self::assertSame('map-tab-google', self::script('return document.activeElement.id;'));
    }

    public function testZoomWidensThePlanAndStopsAtTheEnds(): void
    {
        self::openPlanFromTheMap();
        $width = 'return document.querySelector("[data-plan-img]").getBoundingClientRect().width;';
        $before = (float) self::script($width);

        // opened at the plan's own width, so there is nothing to zoom out of
        self::assertTrue(self::script('return document.querySelector(\'[data-plan-zoom="out"]\').disabled;'));
        self::tap('[data-plan-zoom="in"]');
        self::assertGreaterThan($before * 1.3, (float) self::script($width));
        self::assertFalse(self::script('return document.querySelector(\'[data-plan-zoom="out"]\').disabled;'));

        self::assertTrue(self::script('const b = document.querySelector(\'[data-plan-zoom="in"]\'); for (let i = 0; i < 10; i++) { b.click(); } return b.disabled;'));
        self::assertTrue(self::script('const b = document.querySelector(\'[data-plan-zoom="out"]\'); for (let i = 0; i < 10; i++) { b.click(); } return b.disabled;'));
        self::assertEqualsWithDelta($before, (float) self::script($width), 1.0);
    }

    /** The zoom is remembered too, and a remembered one opens without a jump. */
    public function testAStoredZoomOpensAtItsWidth(): void
    {
        self::openPlanFromTheMap();
        $box = (float) self::script('return document.querySelector("[data-plan]").clientWidth;');
        self::tap('[data-plan-zoom="in"]');
        self::waitFor('return sessionStorage.getItem("planZoom:obrok19") !== null;');

        self::visit('/obrok19/mapa/plan');
        self::waitFor('const root = ' . self::ROOT . '; return root !== null && root.dataset.mapReady === "1" && root.dataset.view === "plan";');
        self::assertEqualsWithDelta($box * 1.4, (float) self::script('return document.querySelector("[data-plan-img]").getBoundingClientRect().width;'), 2.0);
    }

    /** A pinch zooms the plan on every move but writes the scale once, when it ends. */
    public function testAPinchStoresTheZoomOnceWhenItEnds(): void
    {
        self::openMap();
        self::tap('[role="tab"][data-map-view="plan"]');
        self::waitFor('return document.querySelector("[data-plan-img]").getBoundingClientRect().width > 0;');

        $state = self::script(<<<'JS'
            var writes = 0;
            var set = Storage.prototype.setItem;
            Storage.prototype.setItem = function (key, value) {
                if (String(key).indexOf('planZoom:') === 0) {
                    writes++;
                }
                return set.call(this, key, value);
            };
            var plan = document.querySelector('[data-plan]');
            var r = plan.getBoundingClientRect();
            var cx = r.left + r.width / 2, cy = r.top + r.height / 2;
            function fire(type, id, x) {
                plan.dispatchEvent(new PointerEvent(type, {pointerId: id, pointerType: 'touch', clientX: x, clientY: cy, bubbles: true}));
            }
            var before = document.querySelector('[data-plan-img]').getBoundingClientRect().width;
            fire('pointerdown', 1, cx - 20);
            fire('pointerdown', 2, cx + 20);
            for (var i = 1; i <= 6; i++) {
                fire('pointermove', 2, cx + 20 + i * 10);
            }
            var during = writes;
            var widened = document.querySelector('[data-plan-img]').getBoundingClientRect().width > before * 1.3;
            fire('pointerup', 2, cx + 80);
            fire('pointerup', 1, cx - 20);
            Storage.prototype.setItem = set;
            return {during: during, after: writes, widened: widened, stored: parseFloat(sessionStorage.getItem('planZoom:obrok19'))};
        JS);
        self::assertTrue($state['widened']);
        self::assertSame(0, $state['during']);
        self::assertSame(1, $state['after']);
        self::assertGreaterThan(1.3, $state['stored']);
    }

    public function testTheMapViewSurvivesLeavingTheScreen(): void
    {
        self::openMap();
        self::tap('[role="tab"][data-map-view="plan"]');
        self::waitFor('return ' . self::ROOT . '.dataset.view === "plan";');

        // to another tab through the loader, and back: the screen is shown, not re-rendered
        self::tap('.tabbar a[href="/obrok19/nastenka"]');
        self::waitFor('const s = document.querySelector(\'[data-screen="/obrok19/nastenka"]\'); return s && !s.hidden;');
        self::assertTrue(self::script('return document.querySelector(\'[data-screen="/obrok19/mapa"]\').hidden;'));
        self::tap('.tabbar a[href="/obrok19/mapa"]');
        self::waitFor('const s = document.querySelector(\'[data-screen="/obrok19/mapa"]\'); return s && !s.hidden && ' . self::ROOT . '.dataset.view === "plan";');
        self::assertSame('/obrok19/mapa/plan', self::script('return location.pathname;'));
    }
}
