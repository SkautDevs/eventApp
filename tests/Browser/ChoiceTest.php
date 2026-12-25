<?php

declare(strict_types=1);

namespace Tests\Browser;

use PHPUnit\Framework\Attributes\Group;

/**
 * Výběr in a page with its script, on obrok27, whose demo data has nine blocks and gives
 * their programmes places: what a block keeps across a refresh and a switch of views, and
 * that no old number of free places is shown as the current one.
 */
#[Group('browser')]
final class ChoiceTest extends BrowserTestCase
{
    private const string READY = 'return document.readyState === "complete" && document.querySelector(\'[data-pg-root][data-pg-ready="1"]\') !== null;';

    /**
     * How many places are on show. Those in a folded block are not, although they may still
     * have client rects: Chrome skips a closed <details>' content rather than hiding it.
     */
    private const string PLACES = 'return Array.from(document.querySelectorAll("[data-places]")).filter(places => places.getClientRects().length > 0 && places.closest("details:not([open])") === null).length;';

    private const string SHEET_OPEN = 'return document.querySelector(".sheet.is-open .sheet-body.is-open") !== null;';

    /** Where the focus is: `summary <block id>`, `link <view id> <programme>`, or the tag. */
    private const string FOCUS = <<<'JS'
        const here = document.activeElement;
        if (here.matches('.vb-block > summary')) {
            return 'summary ' + here.parentElement.id;
        }
        return here.matches('.pl-open') ? 'link ' + here.closest('.view').id + ' ' + here.dataset.pgOpen : here.tagName;
        JS;

    protected function setUp(): void
    {
        parent::setUp();
        // a test before may have taken it away
        self::startServer();
        self::resetStubState('obrok27');
        self::visit('/obrok27/programy/vyber');
        self::waitFor(self::READY);
    }

    /** Unfolds the second block, whose programmes all have places, as a reader does. */
    private static function openABlock(): void
    {
        self::assertSame(0, self::script(self::PLACES), 'every block is folded');
        self::tap('.vb-block:nth-of-type(2) > summary');
        self::assertTrue(self::script('return document.querySelectorAll(".vb-block")[1].open;'));
        self::assertGreaterThan(0, self::script(self::PLACES), 'the open block shows its places');
    }

    /** The refresh morphs the screen: a registration made on another device names the programme in the open block. */
    public function testABlockOpensAndStaysOpenAcrossARefresh(): void
    {
        self::writeStubRegistrations('obrok27', ['1' => []]);
        self::pair('obrok27');
        self::visit('/obrok27/programy/vyber');
        self::waitFor(self::READY);
        self::openABlock();
        $picked = 'return document.querySelectorAll(".vb-picked")[1].textContent;';
        $several = (int) self::script('return document.querySelectorAll(".vb-block")[1].querySelectorAll(".vb-card").length;');
        self::assertGreaterThan(1, $several);
        self::assertSame('Vybrat z nabídky ' . $several . ' programů', self::script($picked));
        $id = (int) self::script('return document.querySelector(".vb-block[open] .vb-card").dataset.key;');
        $name = self::script('return document.querySelector(".vb-block[open] .pl-open").textContent;');

        self::writeStubRegistrations('obrok27', ['1' => [$id]]);
        $error = self::asyncScript(<<<'JS'
            const done = arguments[arguments.length - 1];
            // the page's own loader, by the URL its entry imports it from
            const entry = document.querySelector('script[type="module"][src*="/shell/index.js"]').src;
            import(entry.replace('/shell/index.js', '/loader/loader.js'))
                .then(loader => loader.refreshAll({force: true, landing: '/obrok27/programy'}))
                .then(() => done(''), error => done(String(error)));
            JS);

        self::assertSame('', $error);
        self::assertSame('Zapsáno: ' . $name, self::script($picked), 'the refresh morphed the screen');
        self::assertSame([1], self::script('return Array.from(document.querySelectorAll(".vb-block")).map((block, i) => (block.open ? i : -1)).filter(i => i >= 0);'));
        self::assertGreaterThan(0, self::script(self::PLACES));
    }

    /**
     * A block's address (a gap opened in a new tab) unfolds the block and puts it in sight, once:
     * its hash is gone then, so a reader who folds it and comes back from another screen finds
     * it folded, and the focus is not taken to it.
     */
    public function testABlocksAddressUnfoldsItOnce(): void
    {
        $open = 'return Array.from(document.querySelectorAll(".vb-block[open]")).map(block => block.id);';
        $key = self::script('return document.querySelector(".vb-block:last-of-type").id;');
        self::visit('/obrok27/');
        self::visit('/obrok27/programy/vyber#' . $key);
        self::waitFor(self::READY);

        self::assertSame([$key], self::script($open));
        self::assertTrue(self::script('const row = document.querySelector(".vb-block[open] > summary").getBoundingClientRect(); return row.top >= 0 && row.bottom <= window.innerHeight;'));
        self::assertSame('/obrok27/programy/vyber', self::script('return location.pathname + location.hash;'));

        self::script('document.querySelector(".vb-block[open]").open = false;');
        self::tap('.tabbar a[href="/obrok27/nastenka"]');
        self::waitFor('return location.pathname === "/obrok27/nastenka" && document.querySelector(\'[data-screen="/obrok27/programy"]\').hidden;');
        self::$browser->back();
        self::waitFor('return location.pathname === "/obrok27/programy/vyber" && !document.querySelector(\'[data-screen="/obrok27/programy"]\').hidden;');

        self::assertSame([], self::script($open));
        self::assertNotSame('summary ' . $key, self::script(self::FOCUS));
    }

    /** @return array{string, string, string} the second block's id, and its first programme's id and sheet hash */
    private static function programmeOfTheBlock(): array
    {
        return self::script('const block = document.querySelectorAll(".vb-block")[1]; const link = block.querySelector(".pl-open"); return [block.id, link.dataset.pgOpen, link.hash];');
    }

    /**
     * A deep link opens a sheet over folded blocks, whose links cannot take the focus: closed,
     * the sheet hands it to the row of the programme's block, never to <body>.
     */
    public function testClosingADeepLinkedSheetFocusesItsFoldedBlock(): void
    {
        [$block, , $hash] = self::programmeOfTheBlock();
        self::visit('/obrok27/');
        self::visit('/obrok27/programy/vyber' . $hash);
        self::waitFor(self::READY);
        self::waitFor(self::SHEET_OPEN);

        self::tap('.sheet-close');

        self::assertFalse(self::script(self::SHEET_OPEN));
        self::assertSame('summary ' . $block, self::script(self::FOCUS));
    }

    /** The link the sheet was opened from takes the focus back, or its block's row when the block is folded by then. */
    public function testClosingASheetFocusesItsOpenerOrItsFoldedBlock(): void
    {
        [$block, $id] = self::programmeOfTheBlock();
        self::openABlock();
        self::tap('#' . $block . ' .pl-open');
        self::waitFor(self::SHEET_OPEN);
        self::tap('.sheet-close');
        self::assertSame('link pg-view-choice ' . $id, self::script(self::FOCUS));
        self::waitFor('return location.hash === "";');

        self::tap('#' . $block . ' .pl-open');
        self::waitFor(self::SHEET_OPEN);
        self::script('document.getElementById(arguments[0]).open = false;', [$block]);
        self::tap('.sheet-close');
        self::assertSame('summary ' . $block, self::script(self::FOCUS));
    }

    /** A jump back over the view the sheet was opened on leaves its opener hidden: the programme's row on the view now on show has the focus. */
    public function testAJumpBackToAnotherViewFocusesTheProgrammeThere(): void
    {
        [$block, $id] = self::programmeOfTheBlock();
        self::tap('[data-pg-view="overview"]');
        self::waitFor('return location.pathname === "/obrok27/programy/seznam";');
        self::tap('[data-pg-view="choice"]');
        self::waitFor('return location.pathname === "/obrok27/programy/vyber";');
        self::openABlock();
        self::tap('#' . $block . ' .pl-open');
        self::waitFor(self::SHEET_OPEN);

        self::script('history.go(-2);');

        self::waitFor('return document.querySelector("[data-pg-root]").dataset.view === "overview" && document.querySelector(".sheet.is-open") === null;');
        self::assertSame('link pg-view-overview ' . $id, self::script(self::FOCUS));
    }

    /** Harmonogram is one screenful, which clamps the window: Výběr's own offset comes back, as the lists' do. */
    public function testVyberKeepsItsScrollAcrossASwitchOfViews(): void
    {
        self::script('document.querySelectorAll(".vb-block").forEach(block => { block.open = true; }); window.scrollTo(0, 600);');
        self::assertSame(600, self::script('return Math.round(window.scrollY);'));

        // Seznam is long too, and opens at its own top
        foreach (['timeline', 'overview'] as $view) {
            self::script('document.querySelector(\'[data-pg-view="' . $view . '"]\').click();');
            self::waitFor('return document.querySelector("[data-pg-root]").dataset.view === "' . $view . '";');
            self::assertSame(0, self::script('return Math.round(window.scrollY);'), $view);

            self::script('document.querySelector(\'[data-pg-view="choice"]\').click();');
            self::waitFor('return document.querySelector("[data-pg-root]").dataset.view === "choice";');
            self::assertSame(600, self::script('return Math.round(window.scrollY);'), 'back from ' . $view);
        }
    }

    /** The network is taken away as NetworkBannerTest takes it: the server stopped, and CDP turning navigator.onLine false. */
    public function testPlacesHideOffline(): void
    {
        self::openABlock();

        $devTools = self::devTools();
        $devTools->execute('Network.enable');
        try {
            self::stopServer();
            $devTools->execute('Network.emulateNetworkConditions', ['offline' => true, 'latency' => 0, 'downloadThroughput' => -1, 'uploadThroughput' => -1]);
            self::waitFor('return navigator.onLine === false && document.documentElement.hasAttribute("data-offline");');
            self::assertSame(0, self::script(self::PLACES));
            self::assertTrue(self::script('return document.querySelector(".vb-block[open] .vb-card").getClientRects().length > 0;'), 'the programmes stay');
        } finally {
            $devTools->execute('Network.emulateNetworkConditions', ['offline' => false, 'latency' => 0, 'downloadThroughput' => -1, 'uploadThroughput' => -1]);
            $devTools->execute('Network.disable');
        }

        self::waitFor('return navigator.onLine === true && !document.documentElement.hasAttribute("data-offline");');
        self::assertGreaterThan(0, self::script(self::PLACES));
    }

    /**
     * The worker answers with the copy it stored when the server does not, whatever
     * navigator.onLine says: neither data-stale nor data-offline marks it, its age does.
     */
    public function testAStoredCopyShownOnlineHidesItsPlaces(): void
    {
        self::visit('/obrok27/');
        self::waitForPrecache('obrok27');
        self::stopServer();

        self::visit('/obrok27/programy/vyber');
        self::waitFor(self::READY);
        self::assertTrue(self::script('return navigator.onLine;'));
        self::openABlock();

        // the same copy, eleven minutes on
        self::pinClock((new \DateTimeImmutable('+11 minutes'))->format(\DATE_ATOM));
        self::visit('/obrok27/programy/vyber');
        self::waitFor(self::READY);
        self::assertTrue(self::script('return navigator.onLine;'));
        self::assertFalse(self::script('return document.querySelector(\'[data-screen="/obrok27/programy"]\').hasAttribute("data-stale");'));
        self::tap('.vb-block:nth-of-type(2) > summary');
        self::assertSame(0, self::script(self::PLACES));
    }

    /** kissj failed and the server served its old list: the screen says data-stale. */
    public function testPlacesHideOnAStaleScreen(): void
    {
        self::openABlock();
        self::script('document.querySelector(\'[data-screen="/obrok27/programy"]\').setAttribute("data-stale", "1");');

        self::assertSame(0, self::script(self::PLACES));
    }

    /** The smallest phone, an unfolded block and a name, a place and a lecturer that nothing breaks: they wrap inside the card. */
    public function testALongUnbrokenNameStaysInItsCard(): void
    {
        self::overrideViewport(320, 700);
        try {
            self::openABlock();
            $seen = self::script(<<<'JS'
                const card = document.querySelector('.vb-block[open] .vb-card');
                const long = 'Nejneobhospodařovávatelnějšíprogramcelédlouhéakce'.repeat(2);
                card.querySelector('.pl-open').textContent = long;
                card.querySelector('.pl-meta').textContent = long;
                const right = card.getBoundingClientRect().right;
                const text = selector => {
                    const range = document.createRange();
                    range.selectNodeContents(card.querySelector(selector));
                    return Array.from(range.getClientRects()).every(rect => rect.right <= right);
                };
                return {name: text('.pl-open'), meta: text('.pl-meta'), card: right <= innerWidth, overflow: document.documentElement.scrollWidth - innerWidth};
                JS);
            self::assertSame(['card' => true, 'meta' => true, 'name' => true, 'overflow' => 0], $seen);
        } finally {
            self::overrideViewport(self::VIEWPORT_WIDTH, self::VIEWPORT_HEIGHT);
        }
    }
}
