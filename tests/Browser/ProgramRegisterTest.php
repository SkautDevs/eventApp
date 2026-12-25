<?php

declare(strict_types=1);

namespace Tests\Browser;

use App\Push\MessageRepository;
use App\Storage\Database;
use App\Storage\Migrator;
use Facebook\WebDriver\WebDriverKeys;
use PHPUnit\Framework\Attributes\Group;

/**
 * Registration from the sheet, in a real Chrome on the `blocks` fixture event, paired: shell/write.js sends
 * the form, the server answers whether kissj took it, the button switches (or stays) at
 * once, and the loader refreshes the screens in place under the open sheet: no new
 * document, the sheet open on the same programme, the toast that says what happened
 * arriving with the refreshed screen. A refresh that fails lands on the programme's deep
 * link instead, a new document that reopens the sheet under the toast. The toast stays
 * usable over the open sheet, by pointer and by keyboard, and the sheet's own close button
 * stays clear of it.
 *
 * Every test starts from the fixtures' registrations (resetStubState()), never from what
 * the test before it tapped, so one failure does not take the rest of the class with it.
 */
#[Group('browser')]
final class ProgramRegisterTest extends BrowserTestCase
{
    /** Its first day, whose Program opens on Harmonogram: the window is open and no programme has started. */
    private const string FIRST_DAY = '2027-05-19T12:00:00+02:00';

    /** Šifry: takes enrolment, not the fixture participant's, and overlaps nothing of theirs. */
    private const string ID = '12';

    /** Improliga: the same, and it does not overlap Šifry either. */
    private const string OTHER = '22';

    /** Lezení: the fixture participant's own. */
    private const string MINE = '10';

    protected function setUp(): void
    {
        parent::setUp();
        self::resetStubState('blocks');
        self::freezeServerClock(self::FIRST_DAY);
        self::pinClock(self::FIRST_DAY);
    }

    private static function openProgramScreen(): void
    {
        self::visit('/blocks/programy');
        self::waitFor('return document.querySelector(\'[data-pg-root][data-pg-ready="1"]\') !== null;');
    }

    private static function openSheet(string $id = self::ID): void
    {
        self::openProgramScreen();
        self::script('document.querySelector(\'.tl-card[data-key="' . $id . '"]\').click();');
        self::waitForSheet($id);
    }

    private static function waitForSheet(string $id): void
    {
        self::waitFor('return document.querySelector(\'.sheet.is-open .sheet-body.is-open[data-pg-detail="' . $id . '"]\') !== null;');
    }

    /** Waits for the answer to a write: the toast up and the programme's sheet open. */
    private static function waitForLanding(string $title, string $id = self::ID): void
    {
        self::waitFor(
            'const t = document.querySelector("[data-toast] strong"); const b = document.querySelector(\'.sheet.is-open .sheet-body.is-open[data-pg-detail="' . $id . '"]\');'
            . ' return document.readyState === "complete" && t !== null && t.textContent.indexOf(arguments[0]) === 0 && b !== null;',
            [$title],
            20,
        );
    }

    /**
     * A footer button's state, the card's look and whether the document and the sheet are the
     * ones from before the tap, keyed in alphabetical order (WebDriver does not keep the order).
     *
     * @return array<string, mixed>
     */
    private static function afterWrite(string $id = self::ID): array
    {
        $state = self::script(<<<'JS'
            const id = arguments[0];
            const button = document.querySelector('.sheet-body[data-pg-detail="' + id + '"] .sheet-footer button');
            const card = document.querySelector('.tl-card[data-key="' + id + '"]');
            return {
                sameDocument: window.__marker === true,
                open: document.querySelector('.sheet.is-open .sheet-body.is-open[data-pg-detail="' + id + '"]') !== null,
                focusInside: document.querySelector('.sheet.is-open [data-pg-sheet-card]') !== null && document.querySelector('.sheet.is-open [data-pg-sheet-card]').contains(document.activeElement),
                button: button === null ? null : button.textContent,
                busy: button !== null && (button.disabled || button.hasAttribute('aria-busy')),
                registered: card !== null && card.classList.contains('is-registered'),
            };
            JS, [$id]);
        ksort($state);

        return $state;
    }

    /** An open programme is kept in Moje and removed again with one tap each, its line staying on the sheet. */
    public function testAnOpenProgrammeIsAddedToMojeAndRemovedFromTheSheet(): void
    {
        self::pair('blocks');
        self::openProgramScreen();
        self::openSheet('30');
        $footer = 'const f = document.querySelector(".sheet-body.is-open .sheet-footer"); return [f.querySelector(".sheet-line").textContent, f.querySelector("button").textContent];';
        $inMoje = 'return document.querySelector(\'#pg-view-list .pl-item[data-key="30"] .pl-tag\')?.textContent ?? null;';
        self::assertSame(['Bez zápisu, stačí přijít.', 'Přidat do Moje'], self::script($footer));

        self::tap('.sheet-body.is-open .sheet-footer button');
        self::waitForLanding('Přidáno do Moje: ', '30');
        self::assertSame(['Bez zápisu, stačí přijít.', 'Odebrat z Moje'], self::script($footer));
        self::assertSame('Přidáno', self::script($inMoje));

        self::tap('.sheet-body.is-open .sheet-footer button');
        self::waitForLanding('Odebráno z Moje: ', '30');
        self::assertSame(['Bez zápisu, stačí přijít.', 'Přidat do Moje'], self::script($footer));
        self::assertNull(self::script($inMoje));
    }

    /**
     * Review Focus: a write that does not reload. The button switches as soon as the answer
     * is in, and the screens are refreshed in place under the open sheet: the document from
     * before the tap (its marker), the timeline's zoom and scroll, the sheet on the same
     * programme with the focus inside it, and the toast that arrived with the refresh.
     */
    public function testRegisteringAndUnregisteringFromTheSheet(): void
    {
        self::pair('blocks');
        self::openProgramScreen();
        self::script('document.querySelector(\'[data-pg-root] [data-pg-zoom="in"]\').click();');
        self::script('document.querySelector(\'.tl-card[data-key="' . self::ID . '"]\').click();');
        self::waitForSheet(self::ID);
        self::assertStringNotContainsString('is-registered', self::script('return document.querySelector(\'.tl-card[data-key="' . self::ID . '"]\').className;'));
        $timeline = 'const s = document.querySelector(".tl-page.is-active .tl-scroll"); return {hour: document.querySelector("[data-pg-root]").style.getPropertyValue("--hour-width"), left: s.scrollLeft, page: document.querySelector(".tl-page.is-active").dataset.key};';
        self::script('document.querySelector(".tl-page.is-active .tl-scroll").scrollLeft = 150; window.__marker = true;');
        $before = self::script($timeline);
        $entries = self::script('return history.length;');

        self::tap('.sheet-body.is-open .sheet-footer button');
        self::waitForLanding('Zapsáno: ');
        self::waitFor('return document.querySelector(\'.tl-card[data-key="' . self::ID . '"]\').classList.contains("is-registered");');
        self::assertSame(
            ['busy' => false, 'button' => 'Zrušit zápis', 'focusInside' => true, 'open' => true, 'registered' => true, 'sameDocument' => true],
            self::afterWrite(),
        );
        self::assertSame('Zapsáno: Šifry', self::script('return document.querySelector("[data-toast] strong").textContent;'));
        self::assertSame('Čt 20. 5. · 12:30–14:00 · Louka', self::script('return document.querySelector("[data-toast] span").textContent;'));
        // the sheet says the time the way the toast does
        self::assertSame('čt 20. 5. 12:30–14:00', self::script('return document.querySelector(".sheet-body.is-open .sheet-facts dd").textContent;'));
        self::assertSame('/blocks/programy#section-2-program-12', self::script('return location.pathname + location.hash;'));
        self::assertSame($entries, self::script('return history.length;'), 'the write added a history entry');
        self::assertSame('timeline', self::script('return document.querySelector("[data-pg-root]").dataset.view;'));
        self::assertSame($before, self::script($timeline), 'the timeline lost its zoom, scroll or page');

        // the unregister asks first: the first tap only changes the label
        self::tap('.sheet-body.is-open .sheet-footer button');
        self::assertSame('Opravdu zrušit zápis?', self::script('return document.querySelector(".sheet-body.is-open .sheet-footer button").textContent;'));
        self::tap('.sheet-body.is-open .sheet-footer button');
        self::waitForLanding('Zápis zrušen: ');
        self::waitFor('return !document.querySelector(\'.tl-card[data-key="' . self::ID . '"]\').classList.contains("is-registered");');
        self::assertSame(
            ['busy' => false, 'button' => 'Zapsat program', 'focusInside' => true, 'open' => true, 'registered' => false, 'sameDocument' => true],
            self::afterWrite(),
        );
        self::assertSame('Zápis zrušen: Šifry', self::script('return document.querySelector("[data-toast] strong").textContent;'));
        self::assertSame('Místo jsme uvolnili', self::script('return document.querySelector("[data-toast] span").textContent;'));
        // the register button the morph left is a plain one: no question from the unregister
        self::assertFalse(self::script('return document.querySelector(".sheet-body.is-open .sheet-footer button").hasAttribute("data-confirm");'));
        self::assertSame($before, self::script($timeline), 'the timeline lost its zoom, scroll or page');
    }

    /** kissj refuses (the stub's `full`): the button comes back as it was, and the toast says why. */
    public function testARefusedRegistrationKeepsTheButtonAndShowsWhy(): void
    {
        self::writeStubRegistrations('blocks', [], [(int) self::ID]);
        self::pair('blocks');
        self::openSheet();
        self::script('window.__marker = true;');

        self::tap('.sheet-body.is-open .sheet-footer button');
        self::waitForLanding('Je plno.');
        self::assertSame(
            ['busy' => false, 'button' => 'Zapsat program', 'focusInside' => true, 'open' => true, 'registered' => false, 'sameDocument' => true],
            self::afterWrite(),
        );
        self::assertSame('Je plno.', self::script('return document.querySelector("[data-toast] strong").textContent;'));
    }

    /**
     * Two writes within the toast's 6 s: the second toast is a new one with its own time, not
     * the first one's element with new words and the first one's timer still running.
     */
    public function testASecondToastWithinSixSecondsStaysItsFullTime(): void
    {
        self::pair('blocks');
        self::openSheet();
        self::tap('.sheet-body.is-open .sheet-footer button');
        self::waitForLanding('Zapsáno: Šifry');
        $first = microtime(true);

        self::tap('.sheet.is-open .sheet-close');
        self::waitFor('return document.querySelector(".sheet.is-open") === null;');
        self::script('document.querySelector(\'.tl-card[data-key="' . self::OTHER . '"]\').click();');
        self::waitForSheet(self::OTHER);
        // half-way through the first toast's time, so its timer would end the second one early
        usleep((int) max(0, ($first + 3 - microtime(true)) * 1_000_000));
        self::tap('.sheet-body.is-open .sheet-footer button');
        self::waitForLanding('Zapsáno: Improliga', self::OTHER);

        // past the first toast's 6 s, the second one is still up
        usleep((int) max(0, ($first + 6.8 - microtime(true)) * 1_000_000));
        self::assertSame('Zapsáno: Improliga', self::script('const t = document.querySelector("[data-toast] strong"); return t === null ? null : t.textContent;'));
    }

    /**
     * The switched button stays disabled, without the busy ring, until the refresh is in: a
     * tap before it would ask the unregister's question and the morph would wipe the label
     * but keep the question's flag, so the next tap would unregister without asking.
     */
    public function testTheSwitchedButtonWaitsForTheRefresh(): void
    {
        self::pair('blocks');
        self::openSheet();
        self::script('const original = window.fetch; window.fetch = (input, init) => (init && init.headers && init.headers["X-Write-Landing"] === "1" ? new Promise(resolve => { window.__release = () => resolve(original(input, init)); }) : original(input, init));');
        $button = '.sheet-body.is-open .sheet-footer button';

        self::tap($button);
        self::waitFor('return typeof window.__release === "function";', [], 20);
        self::assertSame(
            ['busy' => false, 'disabled' => true, 'label' => 'Zrušit zápis'],
            self::script('const b = document.querySelector(arguments[0]); return {busy: b.hasAttribute("aria-busy"), disabled: b.disabled, label: b.textContent};', [$button]),
        );
        self::tap($button);
        self::assertFalse(self::script('return document.querySelector(arguments[0]).hasAttribute("data-confirming");', [$button]));

        self::script('window.__release();');
        self::waitForLanding('Zapsáno: ');
        self::waitFor('return !document.querySelector(arguments[0]).disabled;', [$button]);
        // the first tap now asks, as it always does
        self::tap($button);
        self::assertSame('Opravdu zrušit zápis?', self::script('return document.querySelector(arguments[0]).textContent;', [$button]));
    }

    /**
     * kissj fails a confirmed unregister: the footer comes back as a fresh unregister form, so
     * the next try asks again instead of carrying the confirmed tap's flag into it.
     */
    public function testAFailedUnregisterAsksAgainOnTheNextTry(): void
    {
        self::pair('blocks');
        self::openSheet(self::MINE);
        self::script('const original = window.fetch; window.fetch = (input, init) => (init && init.method === "POST" ? Promise.resolve(new Response(JSON.stringify({next: "/blocks/programy#section-2-program-10", ok: false}), {headers: {"Content-Type": "application/json"}})) : original(input, init));');
        $button = '.sheet-body.is-open .sheet-footer button';

        self::tap($button);
        self::tap($button);
        self::waitFor('const b = document.querySelector(arguments[0]); return b !== null && !b.disabled;', [$button], 20);
        self::assertSame(
            ['confirming' => false, 'label' => 'Zrušit zápis'],
            self::script('const b = document.querySelector(arguments[0]); return {confirming: b.hasAttribute("data-confirming"), label: b.textContent};', [$button]),
        );
        self::tap($button);
        self::assertSame('Opravdu zrušit zápis?', self::script('return document.querySelector(arguments[0]).textContent;', [$button]));
    }

    /** The same refusal twice: the second landing's toast is as new as the first one was. */
    public function testTheSameRefusalTwiceShowsItsToastTwice(): void
    {
        self::writeStubRegistrations('blocks', [], [(int) self::ID]);
        self::pair('blocks');
        self::openSheet();
        $button = '.sheet-body.is-open .sheet-footer button';

        self::tap($button);
        self::waitForLanding('Je plno.');
        self::waitFor('return !document.querySelector(arguments[0]).disabled;', [$button]);
        self::script('window.__first = document.querySelector("[data-toast]");');
        self::tap($button);
        self::waitFor('const t = document.querySelector("[data-toast]"); return t !== null && t !== window.__first && t.textContent.indexOf("Je plno.") === 0;', [], 20);
        self::assertSame(1, self::script('return document.querySelectorAll("[data-toast]").length;'));
    }

    /**
     * The Program screen is asked for another query while its landing is on its way (the
     * reader went to Domů and came back on a day's address): the landing's markup is not
     * this visit's, but its toast, which the server has given away, is still said.
     */
    public function testALandingForAQueryNoLongerWantedStillSaysItsToast(): void
    {
        self::pair('blocks');
        self::openSheet();
        self::script('const original = window.fetch; window.fetch = (input, init) => (init && init.headers && init.headers["X-Write-Landing"] === "1" ? new Promise(resolve => { window.__release = () => resolve(original(input, init)); }) : original(input, init));');

        self::tap('.sheet-body.is-open .sheet-footer button');
        self::waitFor('return typeof window.__release === "function";', [], 20);
        self::tap('.sheet.is-open .sheet-close');
        self::waitFor('return document.querySelector(".sheet.is-open") === null;');
        self::tap('.tabbar a[href="/blocks/"]');
        self::waitFor('const s = document.querySelector(\'[data-screen="/blocks/"]\'); return s !== null && !s.hidden;');
        self::script('history.pushState({screen: "/blocks/programy"}, "", "/blocks/programy?den=20270520"); window.dispatchEvent(new PopStateEvent("popstate", {state: history.state}));');
        self::waitFor('const s = document.querySelector(\'[data-screen="/blocks/programy"]\'); return s !== null && !s.hidden;');

        self::script('window.__release();');
        self::waitFor('const t = document.querySelector(\'[data-screen="/blocks/programy"]:not([hidden]) [data-toast] strong\'); return t !== null && t.textContent === "Zapsáno: Šifry";', [], 20);
        self::assertSame('/blocks/programy?den=20270520', self::script('return location.pathname + location.search;'));
    }

    /**
     * The usual order when kissj is slow: the landing lands first and is dropped for the day's
     * query the reader came back on, then the day's own check lands and morphs the screen.
     * The landing's toast is said at once and stays through that morph.
     */
    public function testALandingDroppedForAQueryKeepsItsToastThroughTheNextMorph(): void
    {
        self::pair('blocks');
        self::openSheet();
        self::script(self::HOLD_LANDING_AND_DAY);

        self::tap('.sheet-body.is-open .sheet-footer button');
        self::waitFor('return typeof window.__releaseLanding === "function";', [], 20);
        self::leaveAndComeBackOnADay();
        self::waitFor('return typeof window.__releaseDay === "function";');

        self::script('window.__releaseLanding();');
        self::waitFor('return window.__landingDone === true;');
        self::script('window.__releaseDay();');
        self::waitFor('return window.__dayDone === true;');
        self::assertToastStaysOnProgram('Zapsáno: Šifry');
    }

    /**
     * The landing lands while Program is hidden and waits there as a held morph; the reader
     * comes back on a day's address, so that morph is dropped. Its toast waits in Program, not
     * on Domů, and stays through the day's own answer.
     */
    public function testAHeldLandingDroppedOnTheWayBackKeepsItsToast(): void
    {
        self::pair('blocks');
        self::openSheet();
        self::script(self::HOLD_LANDING_AND_DAY);

        self::tap('.sheet-body.is-open .sheet-footer button');
        self::waitFor('return typeof window.__releaseLanding === "function";', [], 20);
        self::tap('.sheet.is-open .sheet-close');
        self::waitFor('return document.querySelector(".sheet.is-open") === null;');
        self::tap('.tabbar a[href="/blocks/"]');
        self::waitFor('const s = document.querySelector(\'[data-screen="/blocks/"]\'); return s !== null && !s.hidden;');
        self::script('window.__releaseLanding();');
        self::waitFor('return window.__landingDone === true;');
        self::assertNull(self::script('return document.querySelector(\'[data-screen="/blocks/"] [data-toast]\');'), 'the toast was put on Domů');

        self::script('history.pushState({screen: "/blocks/programy"}, "", "/blocks/programy?den=20270520"); window.dispatchEvent(new PopStateEvent("popstate", {state: history.state}));');
        self::waitFor('return typeof window.__releaseDay === "function";');
        self::script('window.__releaseDay();');
        self::waitFor('return window.__dayDone === true;');
        self::assertToastStaysOnProgram('Zapsáno: Šifry');
    }

    /** The day's own check answers a 500 after the dropped landing: the landing's toast stays. */
    public function testADroppedLandingsToastStaysWhenTheNextCheckFails(): void
    {
        self::pair('blocks');
        self::openSheet();
        self::script(self::HOLD_LANDING_AND_DAY . ' window.__failDay = true;');

        self::tap('.sheet-body.is-open .sheet-footer button');
        self::waitFor('return typeof window.__releaseLanding === "function";', [], 20);
        self::leaveAndComeBackOnADay();
        self::waitFor('return typeof window.__releaseDay === "function";');

        self::script('window.__releaseLanding();');
        self::waitFor('return window.__landingDone === true;');
        self::script('window.__releaseDay();');
        self::waitFor('return window.__dayDone === true;');
        self::assertToastStaysOnProgram('Zapsáno: Šifry');
    }

    /**
     * Another toast is on show where the screen's toast sits, armed, when a dropped landing's
     * toast is put in: that toast gets its own full time, not the rest of the other one's.
     */
    public function testAToastPutOverAnArmedOneGetsItsOwnTime(): void
    {
        self::pair('blocks');
        self::openSheet();
        self::script(self::HOLD_LANDING_AND_DAY);

        self::tap('.sheet-body.is-open .sheet-footer button');
        self::waitFor('return typeof window.__releaseLanding === "function";', [], 20);
        self::leaveAndComeBackOnADay();
        self::waitFor('return typeof window.__releaseDay === "function";');
        self::script('window.__releaseDay();');
        self::waitFor('return window.__dayDone === true;');

        self::asyncScript('const done = arguments[arguments.length - 1]; import("/js/shell/toast.js").then(m => { m.showToast("Jiný toast", null); document.querySelector(\'[data-screen="/blocks/programy"] .pg\').prepend(document.querySelector("[data-toast]")); done(true); });');
        $other = microtime(true);
        usleep(3_000_000);
        self::script('window.__releaseLanding();');
        self::waitFor('return window.__landingDone === true;');
        usleep((int) max(0, ($other + 6.8 - microtime(true)) * 1_000_000));
        self::assertSame('Zapsáno: Šifry', self::script('const t = document.querySelector(\'[data-screen="/blocks/programy"]:not([hidden]) [data-toast] strong\'); return t === null ? null : t.textContent;'));
    }

    /**
     * A write's landing is dropped for the query the reader moved on to, and its answer comes
     * only after a second write's landing there was taken: its older toast does not replace
     * the newer one on show.
     */
    public function testAnOlderDroppedLandingLeavesTheNewerToast(): void
    {
        self::pair('blocks');
        self::openSheet();
        self::script(self::HOLD_FIRST_LANDING);

        self::tap('.sheet-body.is-open .sheet-footer button');
        self::waitFor('return typeof window.__releaseLanding === "function";', [], 20);
        self::leaveAndComeBackOn('?fbclid=1');
        self::script('document.querySelector(\'.tl-card[data-key="' . self::OTHER . '"]\').click();');
        self::waitForSheet(self::OTHER);
        self::tap('.sheet-body.is-open .sheet-footer button');
        self::waitForLanding('Zapsáno: Improliga', self::OTHER);

        self::script('window.__releaseLanding();');
        self::waitFor('return window.__landingDone === true;');
        self::assertSame(
            ['Zapsáno: Improliga'],
            self::script('return Array.from(document.querySelectorAll("[data-toast] strong"), t => t.textContent);'),
        );
    }

    /**
     * A landing dropped for another query answers while the reader is on Domů with a toast of
     * its own: Program's toast waits in Program, and Domů's toast stays.
     */
    public function testADroppedLandingLeavesTheToastOfTheScreenOnShow(): void
    {
        self::pair('blocks');
        self::openSheet();
        self::script(self::HOLD_FIRST_LANDING);

        self::tap('.sheet-body.is-open .sheet-footer button');
        self::waitFor('return typeof window.__releaseLanding === "function";', [], 20);
        self::leaveAndComeBackOn('?den=20270520');
        self::tap('.tabbar a[href="/blocks/"]');
        self::waitFor('const s = document.querySelector(\'[data-screen="/blocks/"]\'); return s !== null && !s.hidden;');
        self::asyncScript('const done = arguments[arguments.length - 1]; import("/js/shell/toast.js").then(m => { m.showToast("Jiný toast", null); done(true); });');

        self::script('window.__releaseLanding();');
        self::waitFor('return window.__landingDone === true;');
        self::assertSame('Jiný toast', self::script('const t = document.querySelector(\'[data-screen="/blocks/"] [data-toast] strong\'); return t === null ? null : t.textContent;'));
        self::tap('.tabbar a[href="/blocks/programy"]');
        self::assertToastStaysOnProgram('Zapsáno: Šifry');
    }

    /**
     * A dropped landing's toast is said on Program, and the reader then leaves and comes back
     * on another query within its 6 s: that answer's morph does not take the toast away early.
     */
    public function testASaidToastOutlastsTheNextMorph(): void
    {
        self::pair('blocks');
        self::openSheet();
        self::script(self::HOLD_FIRST_LANDING);

        self::tap('.sheet-body.is-open .sheet-footer button');
        self::waitFor('return typeof window.__releaseLanding === "function";', [], 20);
        self::leaveAndComeBackOn('?den=20270520');
        self::script('window.__releaseLanding();');
        self::waitFor('const t = document.querySelector(\'[data-screen="/blocks/programy"]:not([hidden]) [data-toast] strong\'); return t !== null && t.textContent === "Zapsáno: Šifry";', [], 20);
        $said = microtime(true);

        self::tap('.tabbar a[href="/blocks/"]');
        self::waitFor('const s = document.querySelector(\'[data-screen="/blocks/"]\'); return s !== null && !s.hidden;');
        self::comeBackOn('?fbclid=1');
        self::assertLessThan(5.0, microtime(true) - $said, 'the toast\'s own 6 s would be over before the check');
        self::assertSame('Zapsáno: Šifry', self::script('const t = document.querySelector(\'[data-screen="/blocks/programy"]:not([hidden]) [data-toast] strong\'); return t === null ? null : t.textContent;'));
    }

    /** Holds the answer to the first landing, sent at once, until the test releases it. */
    private const string HOLD_FIRST_LANDING = <<<'JS'
        const original = window.fetch;
        let held = false;
        window.fetch = (input, init) => {
            const response = original(input, init);
            if (held || !init || !init.headers || init.headers['X-Write-Landing'] !== '1') {
                return response;
            }
            held = true;
            return new Promise(resolve => {
                // the server has answered, so the first write's toast is taken: a landing still
                // queued behind the worker's refill would take the second write's instead
                response.then(() => {
                    window.__releaseLanding = () => {
                        resolve(response);
                        setTimeout(() => { window.__landingDone = true; }, 300);
                    };
                });
            });
        };
        JS;

    /** Closes the sheet, goes to Domů and comes back on Program's address with `query`, its answer morphed in. */
    private static function leaveAndComeBackOn(string $query): void
    {
        self::tap('.sheet.is-open .sheet-close');
        self::waitFor('return document.querySelector(".sheet.is-open") === null;');
        self::tap('.tabbar a[href="/blocks/"]');
        self::waitFor('const s = document.querySelector(\'[data-screen="/blocks/"]\'); return s !== null && !s.hidden;');
        self::comeBackOn($query);
    }

    /** Goes back to Program on its address with `query`, as Back would, and waits until that answer is morphed in. */
    private static function comeBackOn(string $query): void
    {
        self::script('history.pushState({screen: "/blocks/programy"}, "", "/blocks/programy" + arguments[0]); window.dispatchEvent(new PopStateEvent("popstate", {state: history.state}));', [$query]);
        self::waitFor('const s = document.querySelector(\'[data-screen="/blocks/programy"]\'); return s !== null && !s.hidden && s.querySelector(\'a[href*="\' + arguments[0] + \'#"]\') !== null;', [$query]);
    }

    /** Holds the landing and the Program screen's fetch for a day's query, each until the test releases it. */
    private const string HOLD_LANDING_AND_DAY = <<<'JS'
        const original = window.fetch;
        const hold = (name, input, init) => new Promise(resolve => {
            window['__release' + name] = () => resolve((window['__fail' + name] ? Promise.resolve(new Response('kissj is down', {status: 500})) : original(input, init)).then(response => {
                setTimeout(() => { window['__' + name.toLowerCase() + 'Done'] = true; }, 300);
                return response;
            }));
        });
        window.fetch = (input, init) => {
            const headers = (init && init.headers) || {};
            if (headers['X-Write-Landing'] === '1') {
                return hold('Landing', input, init);
            }
            if (headers['X-Screen'] === '1' && String(input).indexOf('den=') >= 0) {
                return hold('Day', input, init);
            }
            return original(input, init);
        };
        JS;

    private static function leaveAndComeBackOnADay(): void
    {
        self::tap('.sheet.is-open .sheet-close');
        self::waitFor('return document.querySelector(".sheet.is-open") === null;');
        self::tap('.tabbar a[href="/blocks/"]');
        self::waitFor('const s = document.querySelector(\'[data-screen="/blocks/"]\'); return s !== null && !s.hidden;');
        self::script('history.pushState({screen: "/blocks/programy"}, "", "/blocks/programy?den=20270520"); window.dispatchEvent(new PopStateEvent("popstate", {state: history.state}));');
        self::waitFor('const s = document.querySelector(\'[data-screen="/blocks/programy"]\'); return s !== null && !s.hidden;');
    }

    /** The toast is on the shown Program screen, and still there a second later. */
    private static function assertToastStaysOnProgram(string $title): void
    {
        $toast = 'const t = document.querySelector(\'[data-screen="/blocks/programy"]:not([hidden]) [data-toast] strong\'); return t === null ? null : t.textContent;';
        self::waitFor('return (function () { ' . $toast . ' })() === arguments[0];', [$title]);
        usleep(1_000_000);
        self::assertSame($title, self::script($toast));
    }

    /** A page frozen in the back-forward cache while its refresh was on its way gets its button back when shown again. */
    public function testAPageShownAgainReleasesAButtonWaitingForItsRefresh(): void
    {
        self::pair('blocks');
        self::openSheet();
        self::script('const original = window.fetch; window.fetch = (input, init) => (init && init.headers && init.headers["X-Write-Landing"] === "1" ? new Promise(resolve => { window.__release = () => resolve(original(input, init)); }) : original(input, init));');
        $button = '.sheet-body.is-open .sheet-footer button';

        self::tap($button);
        self::waitFor('return typeof window.__release === "function";', [], 20);
        self::assertTrue(self::script('return document.querySelector(arguments[0]).disabled;', [$button]));
        self::script('window.dispatchEvent(new PageTransitionEvent("pageshow", {persisted: true}));');
        self::assertSame(
            ['disabled' => false, 'pending' => false],
            self::script('const b = document.querySelector(arguments[0]); return {disabled: b.disabled, pending: b.hasAttribute("data-write-pending")};', [$button]),
        );
        self::script('window.__release();');
        self::waitForLanding('Zapsáno: ');
    }

    /**
     * The reader closes the sheet and leaves for Domů while the write is on its way: the refresh still fetches the
     * Program screen as the write's landing, so its toast is not taken by a screen that shows
     * none, and it is there when the reader comes back.
     */
    public function testLeavingTheProgramTabDuringTheWriteKeepsItsToast(): void
    {
        self::pair('blocks');
        self::openSheet();
        self::script('const original = window.fetch; window.fetch = (input, init) => (init && init.method === "POST" ? new Promise(resolve => { window.__release = () => resolve(original(input, init)); }) : original(input, init));');

        self::tap('.sheet-body.is-open .sheet-footer button');
        self::waitFor('return typeof window.__release === "function";');
        self::tap('.sheet.is-open .sheet-close');
        self::waitFor('return document.querySelector(".sheet.is-open") === null;');
        self::tap('.tabbar a[href="/blocks/"]');
        self::waitFor('const s = document.querySelector(\'[data-screen="/blocks/"]\'); return s !== null && !s.hidden;');
        self::script('window.__release();');
        self::waitFor('return document.querySelector(\'[data-screen="/blocks/programy"] [data-pg-detail="' . self::ID . '"] .sheet-footer button[data-confirm]\') !== null;', [], 20);

        self::tap('.tabbar a[href="/blocks/programy"]');
        self::waitFor('const t = document.querySelector(\'[data-screen="/blocks/programy"]:not([hidden]) [data-toast] strong\'); return t !== null && t.textContent === "Zapsáno: Šifry";', [], 20);
        self::assertNull(self::script('return document.querySelector(\'[data-screen="/blocks/"] [data-toast]\');'));
    }

    /** A first tap on the unregister asks; closing the sheet withdraws the question. */
    public function testClosingTheSheetResetsTheUnregisterQuestion(): void
    {
        self::pair('blocks');
        self::openProgramScreen();
        $button = '.sheet-body.is-open .sheet-footer button';
        $open = 'document.querySelector(\'.tl-card[data-key="' . self::MINE . '"]\').click();';

        self::script($open);
        self::waitForSheet(self::MINE);
        self::assertSame('Zrušit zápis', self::script('return document.querySelector(arguments[0]).textContent;', [$button]));
        self::tap($button);
        self::assertSame('Opravdu zrušit zápis?', self::script('return document.querySelector(arguments[0]).textContent;', [$button]));

        self::tap('.sheet.is-open .sheet-close');
        self::waitFor('return document.querySelector(".sheet.is-open") === null;');
        self::script($open);
        self::waitForSheet(self::MINE);
        self::assertSame('Zrušit zápis', self::script('return document.querySelector(arguments[0]).textContent;', [$button]));
        self::assertFalse(self::script('return document.querySelector(arguments[0]).hasAttribute("data-confirming");', [$button]));

        self::tap('.sheet.is-open .sheet-close');
        self::waitFor('return document.querySelector(".sheet.is-open") === null;');
    }

    public function testTheToastAndTheSheetCloseIndependently(): void
    {
        self::pair('blocks');
        self::openSheet();
        self::tap('.sheet-body.is-open .sheet-footer button');
        self::waitForLanding('Zapsáno: ');

        // the toast is over the open sheet and not inert, and it covers nothing of the close button
        $layout = self::script(<<<'JS'
            const toast = document.querySelector('[data-toast]').getBoundingClientRect();
            const close = document.querySelector('.sheet.is-open .sheet-close').getBoundingClientRect();
            const x = toast.left + toast.width / 2;
            const y = toast.top + toast.height / 2;
            const hit = document.elementFromPoint(x, y);
            return {
                onTop: hit !== null && hit.closest('[data-toast]') !== null,
                inert: document.querySelector('[data-toast]').closest('[inert]') !== null,
                overlaps: !(toast.bottom <= close.top || toast.top >= close.bottom),
            };
            JS);
        self::assertTrue($layout['onTop'], 'the toast is painted under the sheet');
        self::assertFalse($layout['inert'], 'the sheet\'s trap made the toast inert');
        self::assertFalse($layout['overlaps'], 'the toast covers the sheet\'s close button');

        self::tap('[data-toast] [data-toast-close]');
        self::waitFor('return document.querySelector("[data-toast]") === null;');
        self::assertNotNull(self::script('return document.querySelector(".sheet.is-open");'), 'closing the toast closed the sheet');
        // the focus stays inside the dialog
        self::assertTrue(self::script('return document.querySelector(".sheet.is-open [data-pg-sheet-card]").contains(document.activeElement);'));

        self::tap('.sheet.is-open .sheet-close');
        self::waitFor('return document.querySelector(".sheet.is-open") === null;');
        self::assertSame(0, self::script('return document.querySelectorAll("[inert]").length;'));
    }

    /**
     * With the sheet open everything else is inert and Tab rings inside the card — but the
     * toast over it is live, and its close button must be in that ring, or a keyboard could
     * never close it while the sheet is up.
     */
    public function testTheToastsCloseButtonIsInTheSheetsTabRing(): void
    {
        self::pair('blocks');
        self::openSheet();
        self::tap('.sheet-body.is-open .sheet-footer button');
        self::waitForLanding('Zapsáno: ');

        $visited = [];
        for ($i = 0; $i < 8; $i++) {
            self::$browser->getKeyboard()->sendKeys(WebDriverKeys::TAB);
            $visited[] = self::script(<<<'JS'
                const here = document.activeElement;
                if (here.closest('[data-toast]')) { return 'toast:' + here.className; }
                return document.querySelector('.sheet.is-open [data-pg-sheet-card]').contains(here) ? 'sheet' : 'outside:' + here.tagName;
                JS);
        }
        self::assertContains('toast:toast-close', $visited, implode(', ', $visited));
        self::assertSame([], array_values(array_filter($visited, static fn(string $where): bool => str_starts_with($where, 'outside'))), implode(', ', $visited));

        // and Enter on it closes the toast, leaving the sheet open with the focus in it
        self::script('document.querySelector("[data-toast] [data-toast-close]").focus();');
        self::$browser->getKeyboard()->sendKeys(WebDriverKeys::ENTER);
        self::waitFor('return document.querySelector("[data-toast]") === null;');
        self::assertTrue(self::script('return document.querySelector(".sheet.is-open [data-pg-sheet-card]").contains(document.activeElement);'));
    }

    /** Acted from Seznam: the screen stays on Seznam, on that programme, with its sheet open. */
    public function testARegistrationFromSeznamLandsOnSeznam(): void
    {
        self::pair('blocks');
        self::openProgramScreen();
        self::script('document.querySelector(\'[data-pg-view="overview"]\').click();');
        self::waitFor('return document.querySelector("[data-pg-root]").dataset.view === "overview";');
        self::script('document.querySelector(\'.view-overview .pl-item[data-key="' . self::ID . '"] .pl-open\').click();');
        self::waitForSheet(self::ID);

        self::tap('.sheet-body.is-open .sheet-footer button');
        self::waitForLanding('Zapsáno: ');
        self::assertSame('overview', self::script('return document.querySelector("[data-pg-root]").dataset.view;'));
        self::assertSame('true', self::script('return document.querySelector(\'[data-pg-view="overview"]\').getAttribute("aria-selected");'));
        self::assertSame('/blocks/programy/seznam#section-2-program-12', self::script('return location.pathname + location.hash;'));
        // the row is on screen under the sheet, and says it is the reader's now
        self::waitFor('const r = document.querySelector(\'.view-overview .pl-item[data-key="' . self::ID . '"]\').getBoundingClientRect(); return r.top >= 0 && r.bottom <= window.innerHeight;');
        self::assertStringContainsString('is-registered', self::script('return document.querySelector(\'.view-overview .pl-item[data-key="' . self::ID . '"]\').className;'));
    }

    /** On Moje an unregister drops the row once the refresh is in, while the sheet stays open on it. */
    public function testUnregisteringOnMojeDropsTheRowAfterTheRefresh(): void
    {
        self::pair('blocks');
        self::openProgramScreen();
        self::script('document.querySelector(\'[data-pg-view="list"]\').click();');
        self::waitFor('return document.querySelector("[data-pg-root]").dataset.view === "list";');
        self::script('document.querySelector(\'.view-list .pl-item[data-key="' . self::MINE . '"] .pl-open\').click();');
        self::waitForSheet(self::MINE);
        self::script('window.__marker = true;');

        self::tap('.sheet-body.is-open .sheet-footer button');
        self::tap('.sheet-body.is-open .sheet-footer button');
        self::waitForLanding('Zápis zrušen: ', self::MINE);
        self::waitFor('return document.querySelector(\'.view-list .pl-item[data-key="' . self::MINE . '"]\') === null;');
        self::assertSame(
            ['busy' => false, 'button' => 'Zapsat program', 'focusInside' => true, 'open' => true, 'registered' => false, 'sameDocument' => true],
            self::afterWrite(self::MINE),
        );
        self::assertSame('/blocks/programy/moje', self::script('return location.pathname;'));
        self::assertSame('list', self::script('return document.querySelector("[data-pg-root]").dataset.view;'));
        self::assertSame('true', self::script('return document.querySelector(\'[data-pg-view="list"]\').getAttribute("aria-selected");'));
    }

    /**
     * A tap anywhere on a gap of Moje opens its block on Výběr, in place, with the focus on the
     * block's row; a pick made there leaves Moje with the programme in place of the gap.
     */
    public function testPickingInABlockTakesItsGapAwayFromMoje(): void
    {
        $rows = 'return Array.from(document.querySelectorAll(".view-list .pl-item")).map(row => row.dataset.key);';
        self::pair('blocks');
        self::visit('/blocks/programy/moje');
        self::waitFor('return document.querySelector(\'[data-pg-root][data-pg-ready="1"]\') !== null;');
        self::assertSame(['1', '10', 'gap-blok-202705201230', 'gap-blok-202705201430'], self::script($rows));
        self::script('window.__marker = true;');

        self::assertTrue(self::script(<<<'JS'
            const row = document.querySelector('.pl-gap').getBoundingClientRect();
            const link = document.elementFromPoint(row.left + 4, row.bottom - 4);
            const target = link.matches('a[data-pg-block]') && row.height >= 44;
            link.click();
            return target;
            JS), 'the whole row is the link');
        self::assertSame('/blocks/programy/vyber', self::script('return location.pathname + location.hash;'));
        self::assertSame('choice', self::script('return document.querySelector("[data-pg-root]").dataset.view;'));
        self::assertSame(['blok-202705201230'], self::script('return Array.from(document.querySelectorAll(".vb-block[open]")).map(block => block.id);'));
        self::assertTrue(self::script('return document.activeElement === document.querySelector("#blok-202705201230 > summary");'));

        self::tap('#blok-202705201230 .pl-open');
        self::waitForSheet(self::ID);
        self::tap('.sheet-body.is-open .sheet-footer button');
        self::waitForLanding('Zapsáno: Šifry');
        self::waitFor('return document.querySelector(".sheet-body.is-open .sheet-footer button:not([disabled])") !== null;');
        self::tap('.sheet.is-open .sheet-close');
        self::waitFor('return document.querySelector(".sheet.is-open") === null;');
        self::tap('.tabs-tab[data-pg-view="list"]');

        self::assertSame(['1', '10', '12', 'gap-blok-202705201430'], self::script($rows));
        self::assertTrue(self::script('return window.__marker === true;'), 'a new document was loaded');
    }

    /**
     * The refresh cannot fetch the screen (here every screen fetch fails): the write falls
     * back to landing on its `next`, a new document that reopens the sheet under the toast.
     */
    public function testAFailedRefreshFallsBackToANavigation(): void
    {
        self::pair('blocks');
        self::openSheet();
        self::script('const original = window.fetch; window.fetch = (input, init) => (init && init.headers && init.headers["X-Screen"] === "1" ? Promise.reject(new TypeError("no screen")) : original(input, init)); window.__marker = true;');

        self::tap('.sheet-body.is-open .sheet-footer button');
        self::waitFor('return window.__marker === undefined;', [], 20);
        self::waitForLanding('Zapsáno: ');
        self::assertSame('/blocks/programy/harmonogram#section-2-program-12', self::script('return location.pathname + location.hash;'));
        self::assertSame('Zrušit zápis', self::script('return document.querySelector(".sheet-body.is-open .sheet-footer button").textContent;'));
    }

    /**
     * The landing fetch never answers: the loader's 8 s timeout (shortened by the test seam
     * `window.appLoadTimeout`) aborts it, so the write falls back to landing on its `next`
     * instead of leaving the button disabled for good.
     */
    public function testAHungLandingFallsBackToANavigation(): void
    {
        self::pair('blocks');
        self::openSheet();
        self::script(
            'window.appLoadTimeout = 300;'
            . ' const original = window.fetch;'
            . ' window.fetch = (input, init) => (init && init.headers && init.headers["X-Write-Landing"] === "1"'
            . ' ? new Promise((resolve, reject) => { init.signal && init.signal.addEventListener("abort", () => reject(new DOMException("aborted", "AbortError"))); })'
            . ' : original(input, init));'
            . ' window.__marker = true;',
        );

        self::tap('.sheet-body.is-open .sheet-footer button');
        self::waitFor('return window.__marker === undefined;', [], 20);
        self::waitForLanding('Zapsáno: ');
        self::assertSame('/blocks/programy/harmonogram#section-2-program-12', self::script('return location.pathname + location.hash;'));
        self::assertSame('Zrušit zápis', self::script('return document.querySelector(".sheet-body.is-open .sheet-footer button").textContent;'));
    }

    /**
     * An in-place write adds no history entry: Back closes the sheet onto the screen under
     * it, in the same document, and that screen says the programme is the reader's now: no
     * stale `Zapsat program` from before the write.
     */
    public function testAnInPlaceWriteAddsNoEntryAndBackShowsNoStaleSheet(): void
    {
        self::pair('blocks');
        self::openProgramScreen();
        self::script('document.querySelector(\'.tl-card[data-key="' . self::ID . '"]\').click();');
        self::waitForSheet(self::ID);
        // counted with the sheet's entry up: Chrome caps history.length at 50 over the whole class
        $n = self::script('return history.length;');
        self::script('window.__marker = true;');

        self::tap('.sheet-body.is-open .sheet-footer button');
        self::waitForLanding('Zapsáno: ');
        self::assertSame($n, self::script('return history.length;'), 'the write added a history entry of its own');
        self::assertSame('/blocks/programy#section-2-program-12', self::script('return location.pathname + location.hash;'));

        self::script('history.back();');
        self::waitFor('return location.hash === "" && document.querySelector(".sheet.is-open") === null;');
        self::assertTrue(self::script('return window.__marker === true;'), 'Back loaded a new document');
        self::assertSame('/blocks/programy', self::script('return location.pathname;'));
        self::assertSame('Zrušit zápis', self::script('return document.querySelector(\'.sheet-body[data-pg-detail="' . self::ID . '"] .sheet-footer button\').textContent;'));
        self::assertStringContainsString('is-registered', self::script('return document.querySelector(\'.tl-card[data-key="' . self::ID . '"]\').className;'));
    }

    /**
     * A second tap while the write is on its way would send it twice: the button is
     * disabled until the answer, the form carries the view on show, and a write that cannot
     * leave (the fetch rejects: no worker, no network) gets the button back with the offline
     * toast. A page shown again from the back-forward cache leaves it working.
     */
    public function testTheButtonIsDisabledWhileTheWriteIsOnItsWayAndEnabledOnFailure(): void
    {
        self::pair('blocks');
        self::openSheet();
        // only the write is held: the loader's warm-up may fetch meanwhile
        self::script('const original = window.fetch; window.fetch = (input, init) => (init && init.method === "POST" ? new Promise((_, reject) => { window.__reject = reject; }) : original(input, init));');
        $button = '.sheet-body.is-open .sheet-footer button';

        self::tap($button);
        self::waitFor('return typeof window.__reject === "function";');
        self::assertTrue(self::script('return document.querySelector(arguments[0]).disabled;', [$button]));
        self::assertSame('true', self::script('return document.querySelector(arguments[0]).getAttribute("aria-busy");', [$button]));
        // the form carries the view on show, for the answer's next
        self::assertSame('timeline', self::script('return document.querySelector(\'.sheet-body.is-open input[name="pohled"]\').value;'));

        self::script('window.__reject(new TypeError("offline"));');
        self::waitFor(
            'const t = document.querySelector("[data-toast] strong"); const b = document.querySelector(arguments[0]); return !b.disabled && !b.hasAttribute("aria-busy") && t !== null && t.textContent === arguments[1];',
            [$button, 'Akci není možné provést, protože jsi offline.'],
        );
        // still the same document, on the sheet
        self::assertNotNull(self::script('return document.querySelector(".sheet.is-open");'));

        self::script('window.dispatchEvent(new PageTransitionEvent("pageshow", {persisted: true}));');
        self::assertFalse(self::script('return document.querySelector(arguments[0]).disabled;', [$button]));
    }

    /**
     * Another device unregisters the programme and a background revalidation morphs the
     * screen: the footer's unregister form becomes the register form. The morph removes no
     * attribute the fresh markup lacks, so a patched form would keep the unregister's
     * data-confirm and ask "Opravdu zrušit zápis?" on a registration. The forms are keyed by
     * state, and one replaces the other.
     */
    public function testAMorphFromUnregisterToRegisterAsksNothing(): void
    {
        self::pair('blocks');
        self::visit('/blocks/');
        self::tap('.tabbar a[href="/blocks/programy"]');
        self::waitFor('const s = document.querySelector(\'[data-screen="/blocks/programy"]\'); return s && !s.hidden && s.querySelector(\'[data-pg-root][data-pg-ready="1"]\') !== null;');
        $footer = '[data-screen="/blocks/programy"] [data-pg-detail="' . self::MINE . '"] .sheet-footer';
        self::assertTrue(self::script('return document.querySelector(arguments[0] + " button[data-confirm]") !== null;', [$footer]));

        self::writeStubRegistrations('blocks', ['1' => []]);
        self::script("navigator.serviceWorker.dispatchEvent(new MessageEvent('message', {data: {type: 'screen-updated', path: '/blocks/programy'}}));");

        self::waitFor('return document.querySelector(arguments[0] + \' form[action$="/prihlasit"]\') !== null;', [$footer]);
        self::assertSame('Zapsat program', self::script('return document.querySelector(arguments[0] + " button").textContent;', [$footer]));
        self::assertFalse(self::script('return document.querySelector(arguments[0] + " button").hasAttribute("data-confirm");', [$footer]));
    }

    /**
     * Domů's checklist does not go on asking for a pick already made: a register in the sheet
     * refreshes Domů, kept in the stack, for its next show, and so does a withdrawal.
     */
    public function testAWriteCountsTheChecklistOnDomuAnew(): void
    {
        self::resetStubState('blocks');
        self::freezeServerClock(self::BLOCKS_OPEN);
        self::pinClock(self::BLOCKS_OPEN);
        self::pair('blocks');
        self::visit('/blocks/');
        $counts = 'const l = document.querySelector(\'[data-screen="/blocks/"]:not([hidden]) .checklist [data-key="programmes"] .checklist-label\'); return l !== null && l.textContent === arguments[0];';
        self::waitFor($counts, ['Zbývá ti vybrat 2 bloky']);
        self::script('window.__marker = true;');

        foreach (['Zapsáno: Šifry' => [1, 'Zbývá ti vybrat 1 blok'], 'Zápis zrušen: Šifry' => [2, 'Zbývá ti vybrat 2 bloky']] as $toast => [$taps, $label]) {
            self::tap('.checklist [data-key="programmes"] a');
            self::waitFor('return location.pathname === "/blocks/programy/vyber" && document.querySelector(\'[data-pg-root][data-pg-ready="1"]\') !== null;');
            self::script('document.querySelector(\'.vb-card .pl-open[data-pg-open="12"]\').click();');
            self::waitForSheet('12');
            for ($tap = 0; $tap < $taps; $tap++) {
                self::tap('.sheet-body.is-open .sheet-footer button');
            }
            self::waitForLanding($toast, '12');
            self::waitFor('return document.querySelector(".sheet-body.is-open .sheet-footer button:not([disabled])") !== null;');
            self::tap('.sheet.is-open .sheet-close');
            self::waitFor('return document.querySelector(".sheet.is-open") === null;');

            self::tap('.tabbar a.tab[href="/blocks/"]');
            self::waitFor($counts, [$label]);
        }
        self::assertTrue(self::script('return window.__marker === true;'), 'a new document was loaded');
    }

    /**
     * The worker's stored Program can be from before the login: one made while the worker was
     * still installing is a write it never saw. The reader is not shown that copy, whose sheet
     * offers a login to somebody logged in, and whose morph would wait for as long as the
     * sheet is open. The sheet is opened in the very task that shows the screen, before any
     * answer to a later check can land.
     */
    public function testAStoredCopyFromBeforeTheLoginIsNotShown(): void
    {
        self::pairOverAnOldCopy();

        self::script(self::OPEN_ON_SHOW);
        self::tap('.checklist [data-key="programmes"] a');
        self::waitForSheet('12');
        self::assertSame('Zapsat program', self::script('return document.querySelector(".sheet-body.is-open .sheet-footer").textContent;'));
        self::tap('.sheet-body.is-open .sheet-footer button');
        self::waitForLanding('Zapsáno: Šifry', '12');
        self::assertTrue(self::script('return window.__marker === true;'), 'a new document was loaded');
    }

    /** The same copy without a signal: nobody can give a newer one, so it is shown, in place. */
    public function testAStoredCopyFromBeforeTheLoginIsShownOffline(): void
    {
        self::pairOverAnOldCopy();
        self::stopServer();

        try {
            self::script(self::OPEN_ON_SHOW);
            self::tap('.checklist [data-key="programmes"] a');
            self::waitForSheet('12');
            self::assertNotNull(self::script('return document.querySelector(".sheet-body.is-open .sheet-footer [data-key=unpaired]");'));
            self::assertTrue(self::script('return window.__marker === true;'), 'a new document was loaded');
        } finally {
            self::startServer();
        }
    }

    /** Opens programme 12's sheet in the task that shows the Program screen, after its wiring. */
    private const string OPEN_ON_SHOW = <<<'JS'
        document.addEventListener('screen:shown', event => {
            const link = event.target.querySelector('.vb-card .pl-open[data-pg-open="12"]');
            if (link) {
                link.click();
            }
        });
        JS;

    /** `blocks`' Domů for its paired participant 1, no other screen loaded, the worker's Program fragment the logged-out one. */
    private static function pairOverAnOldCopy(): void
    {
        self::resetStubState('blocks');
        self::freezeServerClock(self::BLOCKS_OPEN);
        self::pinClock(self::BLOCKS_OPEN);
        self::coldScreens();
        self::visit('/blocks/');
        $cache = self::waitForPrecache('blocks');
        self::$browser->manage()->deleteAllCookies();
        $old = self::asyncScript(<<<'JS'
            const done = arguments[arguments.length - 1];
            fetch('/blocks/programy', {headers: {'X-Screen': '1'}, cache: 'no-cache'}).then(r => r.text()).then(done, () => done(''));
            JS);
        self::assertStringContainsString('data-key="unpaired"', (string) $old);
        self::pair('blocks');
        self::visit('/blocks/');
        self::waitFor('return document.querySelector(\'[data-screen="/blocks/"] .checklist [data-key="programmes"]\') !== null;');
        // the worker's own refill for the new reader first, so it cannot come after
        self::assertTrue(self::waitForAsync(<<<'JS'
            const done = arguments[arguments.length - 1];
            caches.open(arguments[0]).then(async cache => {
                const copy = await cache.match('/blocks/programy?x-screen=1');
                if (!copy || (await copy.text()).includes('data-key="unpaired"')) {
                    return false;
                }
                await cache.put('/blocks/programy?x-screen=1', new Response(arguments[1], {headers: {'Content-Type': 'text/html; charset=utf-8'}}));
                return true;
            }).then(done, () => done(false));
            JS, [$cache, $old]));
        self::script('window.__marker = true;');
    }

    /**
     * A reminder to pick programmes is asked for no longer than it holds: the pick in the sheet
     * that fills the last block takes it off Domů and Nástěnka, on the screens kept in the
     * stack and in the worker's stored copies alike, without a new document.
     */
    public function testTheLastPickTakesTheReminderAway(): void
    {
        self::writeStubRegistrations('blocks', ['1' => [10, 12]]);
        self::freezeServerClock(self::BLOCKS_OPEN);
        self::pinClock(self::BLOCKS_OPEN);
        $pdo = Database::open(dirname(__DIR__, 2) . '/' . self::DATABASE);
        (new Migrator())->migrate($pdo);
        $messages = new MessageRepository($pdo);
        $messages->add(event: 'blocks', programmeId: null, role: null, subcamp: null, pending: 'programmes', targetLabel: 'Nemají vybrané programy', title: 'Vyber si programy', body: 'tělo', signature: 'test', sent: 1, removed: 0, unreached: null, at: new \DateTimeImmutable('2027-04-01 11:00:00'));

        self::visit('/blocks/');
        $cache = self::waitForPrecache('blocks');
        self::pair('blocks');
        self::visit('/blocks/nastenka');
        $listed = 'return document.querySelector(\'[data-screen="\' + arguments[0] + \'"]:not([hidden])\') !== null && [...document.querySelectorAll(\'[data-screen="\' + arguments[0] + \'"] .news strong\')].some(el => el.textContent === "Vyber si programy") === arguments[1];';
        self::waitFor($listed, ['/blocks/nastenka', true]);
        self::script('window.__marker = true;');
        self::tap('.tabbar a.tab[href="/blocks/"]');
        self::waitFor($listed, ['/blocks/', true]);

        self::tap('.checklist [data-key="programmes"] a');
        self::waitFor('return location.pathname === "/blocks/programy/vyber" && document.querySelector(\'[data-pg-root][data-pg-ready="1"]\') !== null;');
        self::script('document.querySelector(\'.vb-card .pl-open[data-pg-open="20"]\').click();');
        self::waitForSheet('20');
        self::tap('.sheet-body.is-open .sheet-footer button');
        self::waitForLanding('Zapsáno: Kánoe', '20');
        self::waitFor('return document.querySelector(".sheet-body.is-open .sheet-footer button:not([disabled])") !== null;');
        self::tap('.sheet.is-open .sheet-close');
        self::waitFor('return document.querySelector(".sheet.is-open") === null;');

        foreach (['/blocks/', '/blocks/nastenka'] as $path) {
            self::tap('.tabbar a.tab[href="' . $path . '"]');
            self::waitFor($listed, [$path, false]);
            self::assertTrue(self::waitForAsync(<<<'JS'
                const done = arguments[arguments.length - 1];
                caches.open(arguments[0])
                    .then(cache => cache.match(arguments[1]))
                    .then(copy => (copy ? copy.text() : ''))
                    .then(text => done(text !== '' && !text.includes('Vyber si programy')), () => done(false));
                JS, [$cache, $path]), $path . ': the stored copy');
        }
        self::assertTrue(self::script('return window.__marker === true;'), 'a new document was loaded');
    }

    /** The `blocks` event's Výběr for its participant 1, who holds Lezení, with Keramika's sheet open. */
    private static function openSwap(): void
    {
        self::resetStubState('blocks');
        self::freezeServerClock(self::BLOCKS_OPEN);
        // the places hide on a page older than ten minutes by its own clock
        self::pinClock(self::BLOCKS_OPEN);
        self::pair('blocks');
        self::visit('/blocks/programy/vyber');
        self::waitFor('return document.querySelector(\'[data-pg-root][data-pg-ready="1"]\') !== null;');
        self::tap('.vb-block:first-of-type > summary');
        self::tap('.vb-block[open] .pl-open[data-pg-open="11"]');
        self::waitForSheet('11');
        self::script('window.__marker = true;');
    }

    /** @return array<string, mixed> the open sheet and the first block, keys in alphabetical order */
    private static function swapState(): array
    {
        $state = self::script(<<<'JS'
            const footer = document.querySelector('.sheet-body.is-open .sheet-footer');
            const line = footer.querySelector('.sheet-line');
            const places = document.querySelector('.sheet-body.is-open dd[data-places]');
            return {
                button: footer.querySelector('button').textContent,
                focusInside: document.querySelector('.sheet.is-open [data-pg-sheet-card]').contains(document.activeElement),
                line: line === null ? null : line.textContent,
                picked: document.querySelector('.vb-block .vb-picked').textContent,
                places: places.getClientRects().length > 0 ? places.textContent : null,
                sameDocument: window.__marker === true,
                tagged: Array.from(document.querySelectorAll('.vb-card:has(.pl-tag)'), card => card.dataset.key),
            };
            JS);
        ksort($state);

        return $state;
    }

    /** The pick moves in one tap: the sheet, both programmes and the block's row, in the same document. */
    public function testSwappingUpdatesTheScreenInPlace(): void
    {
        self::openSwap();
        $entries = self::script('return history.length;');
        self::assertSame(
            ['button' => 'Vyměnit program', 'focusInside' => true, 'line' => 'Máš zapsáno: Lezení. Přihlášením sem se z něj odhlásíš.', 'picked' => 'Zapsáno: Lezení', 'places' => 'Volno 1 z 2', 'sameDocument' => true, 'tagged' => ['10']],
            self::swapState(),
        );

        self::tap('.sheet-body.is-open .sheet-footer button');
        self::waitForLanding('Zapsáno: Keramika', '11');
        self::waitFor('return document.querySelector(".sheet-body.is-open .sheet-footer button:not([disabled])") !== null;');

        self::assertSame(
            ['button' => 'Zrušit zápis', 'focusInside' => true, 'line' => null, 'picked' => 'Zapsáno: Keramika', 'places' => 'Plno', 'sameDocument' => true, 'tagged' => ['11']],
            self::swapState(),
        );
        self::assertSame($entries, self::script('return history.length;'), 'the write added a history entry');
        self::assertSame('/blocks/programy/vyber#section-3-program-11', self::script('return location.pathname + location.hash;'));
        // the programme it replaced offers the way back
        self::assertSame(['Vyměnit program', '11'], self::script('const f = document.querySelector(\'.sheet-body[data-pg-detail="10"] .sheet-footer form\'); return [f.querySelector("button").textContent, f.elements["misto[]"].value];'));
    }

    /**
     * The page offers a swap from a pick another device has cancelled since: refused, nothing
     * changes, and the refresh puts the form that is true now in its place.
     */
    public function testAStaleSwapIsRefusedAndTheFooterCatchesUp(): void
    {
        self::openSwap();
        self::writeStubRegistrations('blocks', ['1' => []]);

        self::tap('.sheet-body.is-open .sheet-footer button');
        self::waitForLanding('Tenhle program nemáš zapsaný, není co rušit.', '11');
        self::waitFor('return document.querySelector(\'.sheet-body.is-open .sheet-footer form[action$="/prihlasit"] button:not([disabled])\') !== null;');

        self::assertSame(
            ['button' => 'Zapsat program', 'focusInside' => true, 'line' => null, 'picked' => 'Vybrat z nabídky 2 programů', 'places' => 'Volno 1 z 2', 'sameDocument' => true, 'tagged' => []],
            self::swapState(),
        );
    }

    /** A refusal that leaves the swap true, here a full programme: the same form comes back, ready for another try. */
    public function testARefusedSwapKeepsItsForm(): void
    {
        self::openSwap();
        self::writeStubRegistrations('blocks', [], [11]);

        self::tap('.sheet-body.is-open .sheet-footer button');
        self::waitForLanding('Je plno.', '11');
        self::waitFor('return document.querySelector(".sheet-body.is-open .sheet-footer button:not([disabled])") !== null;');

        self::assertSame(
            ['button' => 'Vyměnit program', 'focusInside' => true, 'line' => 'Máš zapsáno: Lezení. Přihlášením sem se z něj odhlásíš.', 'picked' => 'Zapsáno: Lezení', 'places' => 'Volno 1 z 2', 'sameDocument' => true, 'tagged' => ['10']],
            self::swapState(),
        );
        self::assertFalse(self::script('return document.querySelector(".sheet-body.is-open .sheet-footer button").hasAttribute("aria-busy");'));
    }
}
