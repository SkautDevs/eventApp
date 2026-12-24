<?php

declare(strict_types=1);

namespace Tests\Browser;

use PHPUnit\Framework\Attributes\Group;

/**
 * The Program screen's view pill: Seznam, Harmonogram and Moje, with Výběr before Moje on
 * an event with blocks (obrok27, miquik26). Every label on show must be whole, in its regular weight
 * and in the bold it takes while selected, on every event with a Program screen, in the
 * event's own fonts, from the narrowest 320px phone up. Three labels fit there; of four
 * only the shown view's is on show under 375px, and the other pills are icons that keep
 * their names. Each pill has an address, and the screen's own address shows the default.
 */
#[Group('browser')]
final class ViewPillTest extends BrowserTestCase
{
    private const array EVENTS = ['korbo26', 'obrok27', 'navigamus27', 'miquik26', 'obrok19'];

    private const array WIDTHS = [320, 360, 375, 390];

    /** Each view's path under the Program screen's, in the pill's order. */
    private const array PATHS = ['overview' => '/seznam', 'timeline' => '/harmonogram', 'choice' => '/vyber', 'list' => '/moje'];

    private const string READY = 'return document.querySelector(\'[data-pg-root][data-pg-ready="1"]\') !== null;';

    /** The one pill that is selected and the current page, and the view on show. */
    private const string ACTIVE = <<<'JS'
        const root = document.querySelector('[data-pg-root]');
        const tabs = Array.from(root.querySelectorAll('.tabs-tab'));
        const on = tabs.filter(tab => tab.getAttribute('aria-selected') === 'true');
        const current = tabs.filter(tab => tab.getAttribute('aria-current') === 'page');
        return on.length === 1 && current.length === 1 && on[0] === current[0] && on[0].dataset.pgView === root.dataset.view
            && root.querySelector('#pg-view-' + root.dataset.view).getClientRects().length > 0 ? root.dataset.view : null;
        JS;

    /** The views of $slug's pill: Výběr only where the event has blocks. */
    private static function views(string $slug): array
    {
        return array_values(array_filter(array_keys(self::PATHS), static fn(string $view): bool => $view !== 'choice' || in_array($slug, ['obrok27', 'miquik26'], true)));
    }

    /** Every label of the pill whose text is wider than its box, measured once the fonts are in. */
    private const string CLIPPED = <<<'JS'
        const done = arguments[arguments.length - 1];
        document.fonts.ready.then(() => {
            const clipped = [];
            document.querySelectorAll('[data-pg-root] .tabs-tab').forEach(tab => {
                const label = tab.querySelector('.tabs-label');
                const t = tab.getBoundingClientRect();
                const bar = tab.parentElement.getBoundingClientRect();
                // an icon alone: the label is there for its name only
                if (getComputedStyle(label).position === 'absolute' && bar.width < 375 && tab.getAttribute('aria-selected') === 'false') {
                    return;
                }
                if (label.scrollWidth > label.clientWidth || t.right > bar.right + 0.5 || t.left < bar.left - 0.5) {
                    clipped.push(label.textContent + ' ' + label.scrollWidth + '>' + label.clientWidth
                        + ' (' + getComputedStyle(label).fontWeight + ')');
                }
            });
            done(clipped);
        });
        JS;

    public function testEveryLabelFitsWholeFrom320Up(): void
    {
        $clipped = [];
        try {
            foreach (self::WIDTHS as $width) {
                self::overrideViewport($width, 800);
                foreach (self::EVENTS as $slug) {
                    self::visit('/' . $slug . '/programy');
                    self::waitFor(self::READY);
                    self::assertSame($width, self::script('return window.innerWidth;'), 'the viewport override did not take');
                    foreach (self::views($slug) as $view) {
                        self::script('document.querySelector(\'[data-pg-view="' . $view . '"]\').click();');
                        self::waitFor('return document.querySelector(\'[data-pg-root]\').dataset.view === "' . $view . '";');
                        foreach (self::asyncScript(self::CLIPPED) as $label) {
                            $clipped[] = $slug . ' at ' . $width . 'px, ' . $view . ' selected: ' . $label;
                        }
                    }
                }
            }
        } finally {
            self::overrideViewport(self::VIEWPORT_WIDTH, self::VIEWPORT_HEIGHT);
        }
        self::assertSame([], $clipped);
    }

    /** The pill's selected fill sits exactly under the selected segment, whatever its width. */
    public function testTheIndicatorCoversTheSelectedSegment(): void
    {
        try {
            // the four labelled, the four with icons, and three
            foreach ([[390, 'obrok27'], [360, 'obrok27'], [360, 'korbo26']] as [$width, $slug]) {
                self::overrideViewport($width, 800);
                self::visit('/' . $slug . '/programy');
                self::waitFor(self::READY);
                foreach (self::views($slug) as $view) {
                    self::script('document.querySelector(\'[data-pg-view="' . $view . '"]\').click();');
                    self::waitFor(<<<'JS'
                        const tab = document.querySelector('[data-pg-root] .tabs-tab[aria-selected="true"]').getBoundingClientRect();
                        const fill = document.querySelector('[data-pg-root] .tabs-indicator').getBoundingClientRect();
                        return document.querySelector('[data-pg-root]').dataset.view === arguments[0]
                            && Math.abs(tab.left - fill.left) < 1 && Math.abs(tab.right - fill.right) < 1;
                        JS, [$view]);
                }
            }
            self::addToAssertionCount(1);
        } finally {
            self::overrideViewport(self::VIEWPORT_WIDTH, self::VIEWPORT_HEIGHT);
        }
    }

    /**
     * No view widens the page: a phone that can scroll sideways moves the fixed tab bar and
     * the docked pill off the screen. obrok27's fixtures carry a name that is one unbroken
     * run of 366 characters, which once made Seznam 2257px wide at 358px.
     */
    public function testNoViewScrollsThePageSideways(): void
    {
        $wide = [];
        try {
            self::overrideViewport(320, 700);
            foreach (self::EVENTS as $slug) {
                self::visit('/' . $slug . '/programy');
                self::waitFor(self::READY);
                foreach (self::views($slug) as $view) {
                    self::script('document.querySelector(\'[data-pg-view="' . $view . '"]\').click();');
                    self::waitFor('return document.querySelector(\'[data-pg-root]\').dataset.view === "' . $view . '";');
                    $width = self::script('return document.documentElement.scrollWidth;');
                    if ($width > 320) {
                        $wide[] = $slug . ' ' . $view . ': ' . $width . 'px';
                    }
                }
            }
        } finally {
            self::overrideViewport(self::VIEWPORT_WIDTH, self::VIEWPORT_HEIGHT);
        }
        self::assertSame([], $wide);
    }

    public function testEachPillShowsItsViewAndAddress(): void
    {
        self::visit('/obrok27/programy/moje');
        self::waitFor(self::READY);

        foreach (self::PATHS as $view => $path) {
            self::tap('[data-pg-root] .tabs-tab[data-pg-view="' . $view . '"]');

            self::waitFor('return location.pathname === arguments[0];', ['/obrok27/programy' . $path]);
            self::assertSame($view, self::script(self::ACTIVE), $path);
        }
    }

    /**
     * The worker answers the screen's own address from a copy it stored before the event
     * started, painted on Výběr; shown after the start it opens on Harmonogram. Every other
     * address keeps its view, and the default's own pill pushes no second entry for it.
     */
    public function testTheStoredCopySwitchesItsDefaultAtTheStart(): void
    {
        self::freezeServerClock('2027-04-01T12:00:00+02:00');
        self::pinClock('2027-05-18T23:59:00+02:00');
        self::visit('/obrok27/programy');
        self::waitFor(self::READY);
        self::assertSame('choice', self::script(self::ACTIVE));
        self::visit('/obrok27/');
        self::waitForPrecache('obrok27');

        self::stopServer();
        self::pinClock('2027-05-19T00:00:00+02:00');
        self::visit('/obrok27/');
        self::waitFor('return document.querySelector(\'[data-screen="/obrok27/programy"] [data-pg-root]\') !== null;', [], 15);
        self::tap('.tabbar a[href="/obrok27/programy"]');
        self::waitFor('const s = document.querySelector(\'[data-screen="/obrok27/programy"]\'); return !s.hidden && s.querySelector(\'[data-pg-ready="1"]\') !== null;');

        self::assertSame('choice', self::script('return document.querySelector("[data-pg-root]").dataset.defaultView;'), 'the copy is from before the start');
        self::assertSame('/obrok27/programy', self::script('return location.pathname;'));
        self::assertSame('timeline', self::script(self::ACTIVE));

        $length = self::script('return history.length;');
        self::tap('[data-pg-root] .tabs-tab[data-pg-view="timeline"]');
        self::assertSame($length, self::script('return history.length;'));
        self::tap('[data-pg-root] .tabs-tab[data-pg-view="choice"]');
        self::waitFor('return location.pathname === "/obrok27/programy/vyber";');
        self::assertSame('choice', self::script(self::ACTIVE));
        self::$browser->back();
        self::waitFor('return location.pathname === "/obrok27/programy";');
        self::assertSame('timeline', self::script(self::ACTIVE));
    }

    /** An event without blocks answers /programy/vyber with its default view, before and after the script. */
    public function testVyberWithoutBlocksShowsHarmonogram(): void
    {
        self::visit('/korbo26/programy/vyber');
        self::waitFor(self::READY);

        self::assertSame('timeline', self::script(self::ACTIVE));
        self::assertSame(3, self::script('return document.querySelectorAll("[data-pg-root] .tabs-tab").length;'));
    }

    public function testFourPillsFitTheNarrowestPhone(): void
    {
        try {
            self::overrideViewport(320, 568);
            self::visit('/obrok27/programy');
            self::waitFor(self::READY);
            foreach (self::PATHS as $view => $path) {
                self::tap('[data-pg-root] .tabs-tab[data-pg-view="' . $view . '"]');
                self::waitFor('return location.pathname === arguments[0];', ['/obrok27/programy' . $path]);
                $pills = self::script(<<<'JS'
                    const bar = document.querySelector('[data-pg-root] .tabs');
                    const tabs = Array.from(bar.querySelectorAll('.tabs-tab'));
                    return {
                        sideways: bar.scrollWidth - bar.clientWidth,
                        page: document.documentElement.scrollWidth,
                        names: tabs.map(tab => tab.innerText.trim()),
                        small: tabs.map(tab => tab.getBoundingClientRect()).filter(box => box.height < 44 || box.width < 44 || box.left < -0.5 || box.right > 320.5).length,
                    };
                    JS);
                self::assertSame(0, $pills['sideways'], $view . ': the pill row scrolls sideways');
                self::assertSame(320, $pills['page'], $view);
                self::assertSame(['Seznam', 'Harmonogram', 'Výběr', 'Moje'], $pills['names'], $view . ': every pill keeps its name');
                self::assertSame(0, $pills['small'], $view . ': every pill is a whole touch target');
            }
        } finally {
            self::overrideViewport(self::VIEWPORT_WIDTH, self::VIEWPORT_HEIGHT);
        }
    }
}
