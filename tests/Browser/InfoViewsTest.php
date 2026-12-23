<?php

declare(strict_types=1);

namespace Tests\Browser;

use PHPUnit\Framework\Attributes\Group;

/**
 * Nástěnka's views with JavaScript (www/js/info/views.js), on obrok19, paired: a pill pushes
 * its view's address without a document load, Back and Forward walk the views, a tab tap
 * comes back to the view the screen was left on, and a landing on a view's address paints
 * it. An open question stays open over the loader's refresh, each view keeps its scroll, and
 * the pill fits the narrowest phone in every event's shapes.
 */
#[Group('browser')]
final class InfoViewsTest extends BrowserTestCase
{
    private const string ROOT = 'document.querySelector("[data-screen=\'/obrok19/nastenka\'] [data-info-root]")';

    /** Each view's path under the screen's, in the pill's order. */
    private const array PATHS = ['news' => '', 'links' => '/rozcestnik', 'inbox' => '/zpravy'];

    /** Whether the pane of the view is the only one on show. */
    private const string SHOWN = <<<'JS'
        const root = document.querySelector("[data-screen$='/nastenka'] [data-info-root]");
        if (root === null || root.dataset.infoReady !== "1") { return false; }
        const on = Array.from(root.querySelectorAll(".info-pane")).filter(pane => pane.getClientRects().length > 0);
        return root.dataset.view === arguments[0] && on.length === 1 && on[0].id === "info-view-" + arguments[0];
        JS;

    public function testThePillSwitchesInPlaceAndBackReturns(): void
    {
        self::pair('obrok19');
        self::visit('/obrok19/nastenka');
        self::waitFor(self::SHOWN, ['news']);
        // a mark on the window: a document load would take it away
        self::script('window.infoViewsMark = 1;');
        $length = self::script('return history.length;');

        foreach (['links' => 1, 'inbox' => 2] as $view => $entries) {
            self::tap('#info-tab-' . $view);

            self::waitFor(self::SHOWN, [$view]);
            self::assertSame('/obrok19/nastenka' . self::PATHS[$view], self::script('return location.pathname;'));
            self::assertSame(1, self::script('return window.infoViewsMark;'), 'no document load');
            self::assertSame($length + $entries, self::script('return history.length;'), 'one entry for the view');
            self::assertEquals(['screen' => '/obrok19/nastenka', 'infoView' => $view], self::script('return history.state;'));
            self::assertSame(['info-tab-' . $view], self::script('return Array.from(document.querySelectorAll(".infoview .tabs-tab[aria-current=page]")).map(tab => tab.id);'));
            self::assertSame('info-tab-' . $view, self::script('return document.activeElement.id;'), 'the focus stays on the pill');
            // the Nástěnka tab stays lit on every address
            self::assertTrue(self::script('return document.querySelector(\'.tabbar a[href="/obrok19/nastenka"]\').classList.contains("is-active");'));
        }
        self::assertTrue(self::script('return document.querySelector("form[data-inbox-form] textarea").getClientRects().length > 0;'), 'the form is on show');

        foreach (['links', 'news'] as $view) {
            self::$browser->back();
            self::waitFor(self::SHOWN, [$view]);
            self::assertSame('/obrok19/nastenka' . self::PATHS[$view], self::script('return location.pathname;'));
        }
        self::$browser->forward();
        self::waitFor(self::SHOWN, ['links']);
        self::assertSame(1, self::script('return window.infoViewsMark;'), 'Back and Forward loaded no document');
        self::assertSame('true', self::script('return document.getElementById("info-tab-links").getAttribute("aria-selected");'));
    }

    public function testATabTapComesBackToTheViewTheScreenWasLeftOn(): void
    {
        self::pair('obrok19');
        self::visit('/obrok19/nastenka');
        self::waitFor(self::SHOWN, ['news']);
        self::script('window.infoViewsMark = 1;');
        self::tap('#info-tab-inbox');
        self::waitFor(self::SHOWN, ['inbox']);

        self::tap('.tabbar a[href="/obrok19/"]');
        self::waitFor('const s = document.querySelector(\'[data-screen="/obrok19/"]\'); return location.pathname === "/obrok19/" && s !== null && !s.hidden;');
        self::assertTrue(self::script('return document.querySelector(\'[data-screen="/obrok19/nastenka"]\').hidden;'));

        self::tap('.tabbar a[href="/obrok19/nastenka"]');

        self::waitFor('return location.pathname === "/obrok19/nastenka/zpravy";');
        self::waitFor(self::SHOWN, ['inbox']);
        self::assertSame(1, self::script('return window.infoViewsMark;'), 'the screen was shown, not loaded');
    }

    public function testAViewsAddressPaintsItsPane(): void
    {
        self::pair('obrok19');
        foreach (['inbox', 'links'] as $view) {
            self::visit('/obrok19/nastenka' . self::PATHS[$view]);

            self::waitFor(self::SHOWN, [$view]);
            self::assertSame('/obrok19/nastenka' . self::PATHS[$view], self::script('return location.pathname;'));
            self::assertSame('0', self::script('return document.getElementById("info-tab-' . $view . '").getAttribute("tabindex");'));
            self::assertSame('-1', self::script('return document.getElementById("info-tab-news").getAttribute("tabindex");'));
            self::assertSame($view, self::script('return ' . self::ROOT . '.dataset.view;'));
        }
    }

    /** The loader's refresh of a changed screen leaves an open question open, though the organisers reordered the list. */
    public function testAnOpenQuestionSurvivesARefreshThatReordersTheList(): void
    {
        self::visit('/obrok27/nastenka/rozcestnik');
        self::waitFor(self::SHOWN, ['links']);
        self::tap('.faq-item:last-of-type summary');
        self::assertSame(1, self::script('return document.querySelectorAll(".faq-item[open]").length;'));
        $question = self::script('return document.querySelector(".faq-item[open] summary").textContent;');

        // the copy on show gets another order, so the server's own is a reordering of it, and
        // something that differs, so the loader has a reason to morph
        self::script(<<<'JS'
            const open = document.querySelector('.faq-item[open]');
            open.parentElement.querySelector('.faq-item').before(open);
            window.__morphs = 0;
            document.addEventListener('screen:morphed', () => { window.__morphs++; });
            const real = window.fetch;
            window.fetch = (...args) => real(...args).then(answer => answer.text().then(text => new Response(text.replace('Odpověď doplní', 'Brzy doplní'), {status: answer.status, headers: answer.headers})));
            navigator.serviceWorker.dispatchEvent(new MessageEvent('message', {data: {type: 'screen-updated', path: '/obrok27/nastenka'}}));
            JS);
        self::waitFor('return window.__morphs > 0;');

        self::assertSame([$question], self::script('return Array.from(document.querySelectorAll(".faq-item[open] summary")).map(s => s.textContent);'));
        self::assertTrue(self::script(self::SHOWN, ['links']), 'the refresh is of the screen\'s own address, the view stays');
    }

    /** Every pill is a whole target, its label whole and its fill under it, in each event's shapes from 320px up. */
    public function testThePillFitsTheNarrowestPhone(): void
    {
        $wrong = [];
        try {
            foreach ([320, 390] as $width) {
                self::overrideViewport($width, 700);
                foreach (['obrok19', 'obrok27', 'navigamus27', 'korbo26', 'miquik26'] as $slug) {
                    self::visit('/' . $slug . '/nastenka');
                    self::waitFor(self::SHOWN, ['news']);
                    if (self::script('return document.querySelectorAll(".infoview .tabs-tab").length;') === 2) {
                        array_push($wrong, ...self::measure($slug . ' two at ' . $width, ['news', 'links']));
                        // the third pill, as `inbox` would add it, in this event's font and shapes
                        self::script(<<<'JS'
                            const pill = document.getElementById('info-tab-links').cloneNode(true);
                            pill.id = 'info-tab-inbox';
                            pill.dataset.infoView = 'inbox';
                            pill.querySelector('.tabs-label').textContent = 'Zprávy';
                            document.querySelector('.infoview .tabs').append(pill);
                            document.querySelector('.infoview .tabs').classList.add('tabs-three');
                            JS);
                    }
                    array_push($wrong, ...self::measure($slug . ' three at ' . $width, ['news', 'links', 'inbox']));
                }
            }
        } finally {
            self::overrideViewport(self::VIEWPORT_WIDTH, self::VIEWPORT_HEIGHT);
        }
        self::assertSame([], $wrong);
    }

    /**
     * @param list<string> $views
     * @return list<string> what is wrong with the pill while each view is selected
     */
    private static function measure(string $where, array $views): array
    {
        $wrong = [];
        foreach ($views as $view) {
            self::script('document.getElementById("info-tab-' . $view . '").click();');
            $problems = self::asyncScript(<<<'JS'
                const done = arguments[arguments.length - 1];
                document.fonts.ready.then(() => {
                    const bar = document.querySelector('.infoview .tabs');
                    const found = [];
                    bar.querySelectorAll('.tabs-tab').forEach(tab => {
                        const box = tab.getBoundingClientRect();
                        const label = tab.querySelector('.tabs-label');
                        if (box.width < 44 || box.height < 44) { found.push(label.textContent + ' is ' + box.width + 'x' + box.height); }
                        if (box.left < -0.5 || box.right > innerWidth + 0.5) { found.push(label.textContent + ' runs out of the bar'); }
                        if (label.scrollWidth > label.clientWidth) { found.push(label.textContent + ' ' + label.scrollWidth + '>' + label.clientWidth); }
                    });
                    const shown = bar.querySelector('[aria-selected="true"]').getBoundingClientRect();
                    const indicator = bar.querySelector('.tabs-indicator');
                    const fill = [indicator.offsetLeft + new DOMMatrix(getComputedStyle(indicator).transform).m41, indicator.offsetWidth];
                    if (Math.abs(fill[0] + bar.getBoundingClientRect().left - shown.left) > 1.5 || Math.abs(fill[1] - shown.width) > 1.5) { found.push('the fill is at ' + fill); }
                    if (document.documentElement.scrollWidth > innerWidth) { found.push('the page scrolls sideways'); }
                    done(found);
                });
                JS);
            foreach ($problems as $problem) {
                $wrong[] = $where . ', ' . $view . ': ' . $problem;
            }
        }

        return $wrong;
    }
}
