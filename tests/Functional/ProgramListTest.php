<?php

declare(strict_types=1);

namespace Tests\Functional;

use App\Program\LocalProgramProvider;
use App\Program\Participant;
use App\Program\Programme;
use App\Program\ProgramProviderInterface;
use App\Program\ProgramUnavailableException;
use App\Program\RegistrationWindow;
use App\Program\Section;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Clock\ClockInterface;
use Tests\CoreStylesheet;
use Tests\FixedClock;

/**
 * Seznam and Moje are one list component: one continuous scroll over the whole event.
 *
 * It used to page by day, one .pl-day visible at a time. Now every day is present and
 * visible in document order, each under its own sticky heading, and the strip of day
 * chips on top follows the scroll; a tap on a chip scrolls to its day. Seznam lists every
 * programme, Moje the participant's own. The timeline still pages, by day, through a strip
 * of the same chips.
 */
final class ProgramListTest extends AppTestCase
{
    /** obrok19 has 69 programmes, all in listed sections. */
    private const int PROGRAMMES = 69;

    /** obrok19's fixture participant 1 is registered for eight programmes across three days. */
    private const array MINE = [5, 22, 29, 34, 49, 62, 73, 84];

    private function loggedInScreen(string $slug = 'obrok19', bool $fixtureEvent = false): string
    {
        $app = $this->createApp($slug, fixtureEvent: $fixtureEvent);
        $this->pair($app);

        return (string) $this->request($app, 'GET', '/programy')->getBody();
    }

    /** The markup of one view of the screen: `overview`, `timeline` or `list`. */
    private static function view(string $html, string $kind): string
    {
        $start = strpos($html, 'id="pg-view-' . $kind . '"');
        self::assertNotFalse($start, "no {$kind} view");
        $ends = array_filter([
            strpos($html, 'id="pg-view-', $start + 1),
            strpos($html, 'data-key="tabs"', $start),
        ]);

        return substr($html, $start, min($ends) - $start);
    }

    /** @return array<int, string> the classes of every list row of the view, by programme id */
    private static function rows(string $view): array
    {
        preg_match_all('#<article class="(pl-item[^"]*)" data-key="(\d+)"#', $view, $m, PREG_SET_ORDER);
        $rows = [];
        foreach ($m as [, $classes, $id]) {
            $rows[(int) $id] = $classes;
        }

        return $rows;
    }

    /** The markup of programme $id's row in the view, from `<article` to `</article>`. */
    private static function article(string $view, int $id): string
    {
        self::assertSame(1, preg_match('#<article class="pl-item[^"]*" data-key="' . $id . '".*?</article>#s', $view, $m), "no row for programme {$id}");

        return $m[0];
    }

    /** The `blocks` event: 10 is the participant's, 1 auto-enrols them, 30 is open, the rest take enrolment. */
    public function testSeznamListsEveryProgrammeAndDimsWhatIsNotTheParticipants(): void
    {
        $overview = self::view($this->loggedInScreen('blocks', true), 'overview');
        $rows = self::rows($overview);

        self::assertEqualsCanonicalizing([1, 10, 11, 12, 20, 21, 22, 30], array_keys($rows));
        foreach ($rows as $id => $classes) {
            $mine = in_array($id, [1, 10], true);
            self::assertSame($mine, str_contains($classes, 'is-registered'), "programme {$id}");
            self::assertSame(!$mine && $id !== 30, str_contains($classes, 'is-dimmed'), "programme {$id}");
        }
        // the tag is on the participant's rows and nowhere else
        self::assertSame(2, substr_count($overview, '<span class="pl-tag">Zapsáno</span>'));
        // every row: the start time, the name, then "do HH:MM · place"
        self::assertMatchesRegularExpression('#<p class="pl-time">\d{2}:\d{2}</p>#', $overview);
        self::assertMatchesRegularExpression('#<p class="pl-meta">do \d{2}:\d{2}( · [^<]+)?</p>#u', $overview);
    }

    /** Nobody enrols in anything on obrok19: every programme is there, the participant's marked, none steps back. */
    public function testSeznamOfAnEventWithOpenProgrammesOnlyDimsNothing(): void
    {
        $overview = self::view($this->loggedInScreen(), 'overview');
        $rows = self::rows($overview);

        self::assertCount(self::PROGRAMMES, $rows);
        foreach ($rows as $id => $classes) {
            self::assertSame(in_array($id, self::MINE, true) ? 'pl-item is-registered' : 'pl-item', $classes, "programme {$id}");
        }
        self::assertSame(count(self::MINE), substr_count($overview, '<span class="pl-tag">Zapsáno</span>'));
    }

    public function testLoggedOutSeznamListsEveryProgrammeAndDimsNothing(): void
    {
        $html = (string) $this->request($this->createApp(), 'GET', '/programy')->getBody();
        $rows = self::rows(self::view($html, 'overview'));

        self::assertCount(self::PROGRAMMES, $rows);
        self::assertStringNotContainsString('is-dimmed', implode(' ', $rows));
        self::assertStringNotContainsString('is-registered', implode(' ', $rows));
        self::assertStringNotContainsString('Zapsáno<', $html);
        self::assertStringNotContainsString('pl-tag', $html);
    }

    /** Moje's programmes are the participant's own, so each of their rows carries the tag and none is dimmed. */
    public function testEveryRowOfMojeIsTaggedAndNoneIsDimmed(): void
    {
        $list = self::view($this->loggedInScreen(), 'list');
        $rows = self::rows($list);

        self::assertEqualsCanonicalizing(self::MINE, array_keys($rows));
        foreach ($rows as $id => $classes) {
            self::assertSame('pl-item is-registered', $classes, "programme {$id}");
        }
        self::assertSame(count(self::MINE), substr_count($list, '<span class="pl-tag">Zapsáno</span>'));
    }

    /** Both events' registration window is open. */
    private const string OPEN = '2027-04-01 12:00';

    /** Screen $path of $slug (`blocks` is the fixture event) at $at, for participant $reader or logged out. */
    private function screen(string $path, string $slug = 'blocks', string $at = self::OPEN, ?int $reader = 1, ?ProgramProviderInterface $provider = null): string
    {
        $app = $this->createApp(
            $slug,
            [ClockInterface::class => new FixedClock(new \DateTimeImmutable($at, new \DateTimeZone('Europe/Prague')))]
                + ($provider === null ? [] : [ProgramProviderInterface::class => $provider]),
            $slug === 'blocks',
        );
        if ($reader !== null) {
            $this->loginAs($app, $reader);
        }

        return (string) $this->request($app, 'GET', $path)->getBody();
    }

    /** The `blocks` event's own local source, for a DelegatingProvider around it. */
    private function blocksProvider(): LocalProgramProvider
    {
        return new LocalProgramProvider(
            dirname(__DIR__) . '/fixtures/events/blocks/fixtures',
            $this->stubState,
            new FixedClock(new \DateTimeImmutable('2027-04-01T12:00:00+02:00')),
        );
    }

    /** @return array<string, string> the markup of each gap of Moje, by its key */
    private static function gaps(string $html): array
    {
        preg_match_all('#<article class="pl-item pl-gap" data-key="([^"]+)".*?</article>#s', self::view($html, 'list'), $m);

        return array_combine($m[1], $m[0]);
    }

    /** The address the gap's link leads to. */
    private static function gapHref(string $gap): string
    {
        self::assertSame(1, preg_match('~<h3 class="pl-name"><a class="pl-open" href="([^"]+)" data-pg-block="~', $gap, $m), $gap);

        return $m[1];
    }

    /** The key of the block the gap's link opens with a script. */
    private static function gapBlock(string $gap): string
    {
        self::assertSame(1, preg_match('~ data-pg-block="([^"]+)"~', $gap, $m), $gap);

        return $m[1];
    }

    /** The words of the gap's link. */
    private static function gapLabel(string $gap): string
    {
        self::assertSame(1, preg_match('~<a class="pl-open"[^>]*>([^<]+)</a>~', $gap, $m), $gap);

        return $m[1];
    }

    /** How many blocks Domů's checklist says are left to pick in; 0 for none. */
    private static function leftOnDomu(string $html): int
    {
        return preg_match('/Zbývá ti vybrat (\d+) blok/u', $html, $m) === 1 ? (int) $m[1] : 0;
    }

    /** obrok27's fixture reader holds a programme in three of nine required blocks: each other one has its row, on Výběr's number. */
    public function testMojeShowsARowForEachUnpickedRequiredBlock(): void
    {
        $html = $this->screen('/programy/moje', 'obrok27');
        $gaps = self::gaps($html);

        self::assertCount(6, $gaps);
        foreach ($gaps as $key => $gap) {
            $block = self::gapBlock($gap);
            $label = self::gapLabel($gap);
            self::assertSame($key, 'gap-' . $block);
            self::assertSame('/obrok27/programy/vyber#' . $block, self::gapHref($gap));
            self::assertSame(1, preg_match('~<details class="vb-block" id="' . $block . '".*?</details>~s', $html, $onVyber), $block);
            $programmes = substr_count($onVyber[0], '<article class="vb-card"');
            self::assertGreaterThan(1, $programmes, $block);
            self::assertSame('Vybrat z nabídky ' . $programmes . ' programů', $label);
            self::assertStringContainsString('>' . $label . '</span>', $onVyber[0], 'the words its block has on Výběr');
            self::assertMatchesRegularExpression('~<p class="pl-meta"[^>]*>do [^<]*\d:\d{2} · Nevybráno</p>~u', $gap);
            self::assertMatchesRegularExpression('~ data-start="2027-05-\d{2}T[^"]+" data-end="2027-05-\d{2}T[^"]+"~', $gap);
            foreach (['Zapsáno', 'is-dimmed', 'is-registered', 'data-pg-open'] as $absent) {
                self::assertStringNotContainsString($absent, $gap);
            }
        }
        self::assertStringNotContainsString('pl-gap', self::view($html, 'overview'), 'a gap is Moje\'s only');
    }

    /** Gaps read the same words, so each link is described by its own row's time and end; an id is there once in the page. */
    public function testAGapsLinkIsDescribedByItsTime(): void
    {
        $html = $this->screen('/programy/moje', 'obrok27');

        foreach (self::gaps($html) as $key => $gap) {
            self::assertStringContainsString(' aria-describedby="' . $key . '-time ' . $key . '-until">', $gap);
            self::assertMatchesRegularExpression('~<p class="pl-time" id="' . $key . '-time">\d{1,2}:\d{2}</p>~', $gap);
            self::assertMatchesRegularExpression('~<p class="pl-meta" id="' . $key . '-until">do [^<]*\d:\d{2} · Nevybráno</p>~u', $gap);
        }
        preg_match_all('~\sid="([^"]+)"~', $html, $ids);
        self::assertSame(array_unique($ids[1]), $ids[1]);
    }

    /** Šifry is the only programme of its block; the afternoon has three, whose rows come by start among the programmes. */
    public function testAGapStandsAmongTheProgrammesByItsStart(): void
    {
        $html = $this->screen('/programy/moje');

        preg_match_all('#<article class="pl-item[^"]*" data-key="([^"]+)"#', self::view($html, 'list'), $rows);
        self::assertSame(['1', '10', 'gap-blok-202705201230', 'gap-blok-202705201430'], $rows[1]);
        self::assertSame(['Vybrat program', 'Vybrat z nabídky 3 programů'], array_values(array_map(self::gapLabel(...), self::gaps($html))));
    }

    public function testMojeHasNoGapsLoggedOut(): void
    {
        $html = $this->screen('/programy/moje', reader: null);

        self::assertStringNotContainsString('pl-gap', $html);
        self::assertStringContainsString('pair-card', self::view($html, 'list'));
        self::assertStringNotContainsString('data-pg-pager="list"', $html);
    }

    public function testMojeHasNoGapsWhenTheReadersListWasNotRead(): void
    {
        $html = $this->screen('/programy/moje', provider: new class ($this->blocksProvider()) extends DelegatingProvider {
            public function getParticipant(string $sessionToken): Participant
            {
                throw new ProgramUnavailableException('test');
            }
        });

        self::assertStringNotContainsString('pl-gap', $html);
        self::assertStringContainsString('Osobní program se nepodařilo načíst.', $html);
    }

    public function testMojeHasNoGapsWhenTheWindowWasNotRead(): void
    {
        $html = $this->screen('/programy/moje', provider: new class ($this->blocksProvider()) extends DelegatingProvider {
            public function getRegistrationWindow(): RegistrationWindow
            {
                throw new ProgramUnavailableException('test');
            }
        });

        self::assertStringNotContainsString('pl-gap', $html);
        self::assertSame([1, 10], array_keys(self::rows(self::view($html, 'list'))));
    }

    /** Participant 2 is approved but has not paid, so kissj would refuse every pick. */
    public function testMojeHasNoGapsForAReaderWhoHasNotPaid(): void
    {
        self::assertStringNotContainsString('pl-gap', $this->screen('/programy/moje', reader: 2));
    }

    /** Before the window opens the gaps are there already; after it there is nothing left to pick. */
    public function testMojeHasNoGapsAfterTheWindow(): void
    {
        self::assertCount(2, self::gaps($this->screen('/programy/moje', at: '2027-03-01 12:00')));
        self::assertStringNotContainsString('pl-gap', $this->screen('/programy/moje', at: '2027-05-24 12:00'));
    }

    /** With Dílny optional nobody is asked for Šifry; the afternoon has two programmes of Semináře, still required. */
    public function testMojeHasNoGapsForAnOptionalBlock(): void
    {
        $html = $this->screen('/programy/moje', provider: new class ($this->blocksProvider()) extends DelegatingProvider {
            public function getSections(): array
            {
                return array_map(
                    static fn(Section $section): Section => $section->id === 2 ? new Section(2, $section->title, $section->description) : $section,
                    parent::getSections(),
                );
            }
        });

        self::assertSame(['gap-blok-202705201430'], array_keys(self::gaps($html)));
    }

    /** At 14:45 Kánoe and Divadlo have started and Improliga has not: the afternoon can still be picked in, Šifry's block cannot. */
    public function testAPartlyStartedBlockKeepsItsRow(): void
    {
        $at = '2027-05-20 14:45';

        self::assertSame(['gap-blok-202705201430'], array_keys(self::gaps($this->screen('/programy/moje', at: $at))));
        self::assertSame(1, self::leftOnDomu($this->screen('/', at: $at)));
        self::assertStringNotContainsString('pl-gap', $this->screen('/programy/moje', at: '2027-05-20 16:00'));
    }

    /**
     * With Semináře optional the afternoon is required for Kánoe alone: once it has started, nobody
     * is asked for Improliga, though it can still be picked.
     */
    public function testABlockWhoseRequiredProgrammesHaveStartedHasNoRow(): void
    {
        $provider = new class ($this->blocksProvider()) extends DelegatingProvider {
            public function getSections(): array
            {
                return array_map(
                    static fn(Section $section): Section => $section->id === 3 ? new Section(3, $section->title, $section->description) : $section,
                    parent::getSections(),
                );
            }
        };

        self::assertSame(['gap-blok-202705201430'], array_keys(self::gaps($this->screen('/programy/moje', at: '2027-05-20 14:15', provider: $provider))));
        self::assertSame(1, self::leftOnDomu($this->screen('/', at: '2027-05-20 14:15', provider: $provider)));
        self::assertStringNotContainsString('pl-gap', $this->screen('/programy/moje', at: '2027-05-20 14:45', provider: $provider));
        self::assertSame(0, self::leftOnDomu($this->screen('/', at: '2027-05-20 14:45', provider: $provider)));
    }

    /** A reader with nothing at all: the gaps speak for the list, and its strip has their day. Without a gap the line is back. */
    public function testGapsStandInForTheEmptyLine(): void
    {
        $empty = 'Zatím nemáš zapsaný žádný program.';
        $provider = new class ($this->blocksProvider()) extends DelegatingProvider {
            public function getPrograms(): array
            {
                return array_values(array_filter(parent::getPrograms(), static fn(Programme $programme): bool => !$programme->preregistered));
            }

            public function getParticipant(string $sessionToken): Participant
            {
                $reader = parent::getParticipant($sessionToken);

                return new Participant($reader->id, $reader->nickname, [], $reader->role, $reader->subcamp, $reader->registration);
            }
        };

        $html = $this->screen('/programy/moje', provider: $provider);
        self::assertCount(3, self::gaps($html));
        self::assertStringNotContainsString($empty, $html);
        self::assertMatchesRegularExpression('~data-pg-page="day-20270520" data-pg-kind="list" aria-current="true"~', $html);

        foreach (['after the window' => [1, '2027-05-24 12:00'], 'a guest, offered nothing' => [4, self::OPEN]] as $case => [$reader, $at]) {
            $html = $this->screen('/programy/moje', at: $at, reader: $reader, provider: $provider);
            self::assertStringContainsString($empty, self::view($html, 'list'), $case);
            self::assertStringNotContainsString('data-pg-pager="list"', $html, $case);
        }
    }

    /**
     * Výběr shows a programme kissj offers to nobody (no `targetRoles`), and this one overlaps
     * every block of the day, so all is one block there. The gaps stay the reader's own two, as
     * Domů counts them, and lead to that one, on its number.
     */
    public function testAGapLeadsToAnExistingBlockWhenVyberShowsMore(): void
    {
        $provider = new class ($this->blocksProvider()) extends DelegatingProvider {
            public function getPrograms(): array
            {
                return [...parent::getPrograms(), Programme::fromArray([
                    'id' => 40,
                    'name' => 'Pro nikoho',
                    'section' => ['id' => 2],
                    'start' => ['date' => '2027-05-20 08:30:00'],
                    'end' => ['date' => '2027-05-20 15:00:00'],
                ]) ?? throw new \LogicException('not a programme row')];
            }
        };
        $html = $this->screen('/programy/moje', provider: $provider);
        $gaps = self::gaps($html);

        self::assertSame(1, preg_match_all('~<details class="vb-block" id="blok-202705200830"~', $html));
        self::assertSame(1, substr_count($html, '<details class="vb-block"'));
        self::assertSame(['gap-blok-202705201230', 'gap-blok-202705201430'], array_keys($gaps));
        foreach ($gaps as $gap) {
            self::assertSame('blok-202705200830', self::gapBlock($gap));
            self::assertSame('/blocks/programy/vyber#blok-202705200830', self::gapHref($gap));
            self::assertSame('Vybrat z nabídky 7 programů', self::gapLabel($gap));
        }
        self::assertSame(2, self::leftOnDomu($this->screen('/', provider: $provider)));
    }

    /** Of two records with one id the first counts, on Výběr and in the gaps alike: Šifry's has no dates here, so no block. */
    public function testAGapIsMadeOfTheRecordsVyberShows(): void
    {
        $provider = new class ($this->blocksProvider()) extends DelegatingProvider {
            public function getPrograms(): array
            {
                return [
                    Programme::fromArray(['id' => 12, 'name' => 'Šifry', 'section' => ['id' => 2], 'targetRoles' => ['ist']]) ?? throw new \LogicException('not a programme row'),
                    ...parent::getPrograms(),
                ];
            }
        };
        $html = $this->screen('/programy/moje', provider: $provider);

        self::assertSame(['gap-blok-202705201430'], array_keys(self::gaps($html)));
        self::assertStringNotContainsString('id="blok-202705201230"', $html);
        self::assertSame(1, self::leftOnDomu($this->screen('/', provider: $provider)));
    }

    /** @return array<string, array{string, int}> */
    public static function readers(): array
    {
        return [
            'obrok27, three of nine picked' => ['obrok27', 1],
            'two left' => ['blocks', 1],
            'not paid' => ['blocks', 2],
            'everything picked' => ['blocks', 3],
            'offered nothing' => ['blocks', 4],
        ];
    }

    #[DataProvider('readers')]
    public function testDomuCountsTheGapsOfMoje(string $slug, int $reader): void
    {
        self::assertCount(self::leftOnDomu($this->screen('/', $slug, reader: $reader)), self::gaps($this->screen('/programy/moje', $slug, reader: $reader)));
    }

    /** Without blocks the pill names three views in their order, Harmonogram the default. */
    public function testThePillNamesTheThreeViews(): void
    {
        $html = (string) $this->request($this->createApp(), 'GET', '/programy')->getBody();

        self::assertMatchesRegularExpression(
            '#data-pg-view="overview"[^>]*><i class="far fa-list-alt" aria-hidden="true"></i> <span class="tabs-label">Seznam</span>.*'
            . 'data-pg-view="timeline"[^>]*><i class="far fa-calendar-alt" aria-hidden="true"></i> <span class="tabs-label">Harmonogram</span>.*'
            . 'data-pg-view="list"[^>]*><i class="far fa-user" aria-hidden="true"></i> <span class="tabs-label">Moje</span>#su',
            $html,
        );
        self::assertStringContainsString('data-pg-root data-morph-keep="data-view data-step" data-pg-event="obrok19" data-view="timeline"', $html);
        self::assertMatchesRegularExpression('#aria-selected="true"[^>]*data-pg-view="timeline"#', $html);
    }

    /**
     * Each pill is a link to its view's address, so a reader without JavaScript switches
     * views too. The shown view's pill is the current page; the markup writes no tabindex,
     * so every pill is reachable without a script (the script puts the roving one on).
     */
    public function testEachPillIsALinkToItsView(): void
    {
        $html = (string) $this->request($this->createApp('korbo26'), 'GET', '/programy')->getBody();

        foreach (['overview' => '/korbo26/programy/seznam', 'timeline' => '/korbo26/programy/harmonogram', 'list' => '/korbo26/programy/moje'] as $view => $href) {
            self::assertStringContainsString(
                '<a class="tabs-tab" role="tab" id="pg-tab-' . $view . '" href="' . $href . '" aria-controls="pg-view-' . $view . '"'
                . ' aria-selected="' . ($view === 'timeline' ? 'true' : 'false') . '" data-pg-view="' . $view . '"'
                . ($view === 'timeline' ? ' aria-current="page"' : '') . ' data-morph-keep="aria-selected aria-current">',
                $html,
                $view,
            );
        }
        self::assertSame(1, preg_match('#<div class="tabs" role="tablist".*?</div>#s', $html, $tablist));
        self::assertSame(1, substr_count($tablist[0], 'aria-current="page"'));
        self::assertStringNotContainsString('tabindex', $tablist[0]);
    }

    public function testListItemsCarryTheirTimesAsInstants(): void
    {
        $html = $this->loggedInScreen();

        preg_match_all('#<article class="pl-item[^"]*" data-key="\d+" data-start="([^"]+)" data-end="([^"]+)"#', $html, $m, PREG_SET_ORDER);
        self::assertNotEmpty($m);
        foreach ($m as [, $start, $end]) {
            self::assertNotFalse(\DateTimeImmutable::createFromFormat(DATE_ATOM, $start));
            self::assertNotFalse(\DateTimeImmutable::createFromFormat(DATE_ATOM, $end));
        }
        // "now" is the reader's clock's business, never the server's
        self::assertDoesNotMatchRegularExpression('#class="pl-item"[^>]*\sdata-now=#', $html);
    }

    public function testEveryDayIsRenderedAndNoneIsSingledOut(): void
    {
        $html = self::view($this->loggedInScreen(), 'list');

        self::assertSame(3, substr_count($html, '<section class="pl-day"'));
        // the class that used to mean "the page you are on" is gone from the list:
        // there is no page any more, so nothing to be on
        self::assertStringNotContainsString('pl-day is-active', $html);
        // and each day names itself inside the scroll
        self::assertSame(3, substr_count($html, '<h2 class="pl-head">'));
        self::assertStringContainsString('<h2 class="pl-head">čt 30. 5.</h2>', $html);
        self::assertStringContainsString('<h2 class="pl-head">so 1. 6.</h2>', $html);
    }

    /** The days keep the order of the event, first to last, because the reader scrolls them. */
    public function testTheDaysAreInDocumentOrder(): void
    {
        $html = $this->loggedInScreen();
        foreach (['overview', 'list'] as $kind) {
            $view = self::view($html, $kind);
            self::assertGreaterThan(0, strpos($view, 'day-20190530'));
            self::assertGreaterThan((int) strpos($view, 'day-20190530'), (int) strpos($view, 'day-20190531'));
            self::assertGreaterThan((int) strpos($view, 'day-20190531'), (int) strpos($view, 'day-20190601'));
            // the strip opens on the day at the top of the scroll, not today
            self::assertMatchesRegularExpression('#data-pg-page="day-20190530" data-pg-kind="' . $kind . '" aria-current="true" data-morph-keep="aria-current">čt 30. 5.</a>#u', $html);
        }
    }

    /** Both views pick the day from a strip of chips; no arrows, no day dialog. */
    public function testBothViewsPickTheDayFromAStripOfChips(): void
    {
        $html = $this->loggedInScreen();

        foreach (['overview', 'timeline', 'list'] as $kind) {
            self::assertMatchesRegularExpression('#<div class="days" role="group" aria-label="Dny" data-pg-days="' . $kind . '">#', $html);
        }
        self::assertStringNotContainsString('pager-menu', $html);
        self::assertStringNotContainsString('data-pg-step', $html);
        self::assertStringNotContainsString('data-pg-list-top', $html);
        // exactly one chip per strip is current, and the morph leaves the reader's choice alone
        self::assertSame(3, substr_count($html, 'aria-current="true" data-morph-keep="aria-current"'));
        // the zoom pair belongs to the axis, so it stays on the timeline's row alone
        self::assertSame(1, substr_count($html, 'class="pager-zoom"'));
    }

    public function testTheChipsAreFullSizedTouchTargets(): void
    {
        $css = CoreStylesheet::read();
        self::assertMatchesRegularExpression('/\.day-chip\s*\{[^}]*min-height:\s*44px/s', $css);
        self::assertMatchesRegularExpression('/\.day-chip\s*\{[^}]*min-width:\s*44px/s', $css);
    }

    /** Every day is visible: nothing in the list is display:none any more. */
    public function testTheStylesheetNoLongerHidesADay(): void
    {
        $css = CoreStylesheet::read();

        self::assertStringNotContainsString('.tl-page, .pl-day', $css);
        self::assertStringNotContainsString('.pl-day.is-active', $css);
        // The heading docks under the strip rather than scrolling away with its day —
        // against the same line the strip itself is docked against, the notch included.
        // bandTop() in www/js/programs/daylist.js adds up the same three tokens, and the two have
        // to agree or the strip names one day while another one's heading is stuck.
        self::assertMatchesRegularExpression(
            '/\.pl-head \{[^}]*position: sticky;[^}]*top: calc\(var\(--appbar-height\) \+ var\(--appbar-inset\) \+ var\(--pager-height\)\);/',
            $css,
        );
    }

    /** Logged out there is nothing personal to scroll, exactly as before. */
    public function testLoggedOutTheListIsStillEmpty(): void
    {
        $html = (string) $this->request($this->createApp(), 'GET', '/programy')->getBody();

        self::assertStringNotContainsString('class="pl-day"', self::view($html, 'list'));
        self::assertStringNotContainsString('data-pg-pager="list"', $html);
        self::assertStringContainsString('class="link-card is-highlight pair-card"', self::view($html, 'list'));
        // Seznam is everybody's
        self::assertStringContainsString('class="pl-day"', self::view($html, 'overview'));
        self::assertStringContainsString('data-pg-pager="overview"', $html);
    }

    /** Logged out, the list holds Domů's login card, which sends the reader to Profil: no form of its own. */
    public function testLoggedOutTheListLinksToProfil(): void
    {
        $html = (string) $this->request($this->createApp(), 'GET', '/programy')->getBody();

        self::assertStringContainsString('<section class="link-card is-highlight pair-card" data-key="pair"><h2>Už jsi registrovaný na Obrok 19?</h2><p>Přihlas se údaji ze své registrace, ať nepřijdeš o notifikace, výběr programů a upozornění v průběhu akce!</p><a class="btn btn-primary" href="/obrok19/profil">Přihlásit se</a></section>', self::view($html, 'list'));
        self::assertStringNotContainsString('<input type="hidden" name="return"', $html);
        self::assertStringNotContainsString('<input type="text"', $html);
    }

    /** A pairing is collected on Profil, so its start lands there whatever the form says. */
    public function testAPairingStartAlwaysLandsOnProfil(): void
    {
        $app = $this->createApp();
        foreach (['programy', 'https://evil.example', ''] as $return) {
            $response = $this->request($app, 'POST', '/profil/propojit', ['return' => $return]);

            self::assertSame(302, $response->getStatusCode());
            self::assertSame('/obrok19/profil', $response->getHeaderLine('Location'), $return);
        }
    }

    /** After the logout the list is the logged-out one again: no days, the link back. */
    public function testAfterTheLogoutTheListIsEmptyAgain(): void
    {
        $app = $this->createApp();
        $this->pair($app);
        self::assertStringContainsString('class="pl-day"', self::view((string) $this->request($app, 'GET', '/programy')->getBody(), 'list'));

        $this->request($app, 'POST', '/profil/odpojit');
        $html = (string) $this->request($app, 'GET', '/programy')->getBody();

        self::assertStringNotContainsString('class="pl-day"', self::view($html, 'list'));
        self::assertStringContainsString('class="link-card is-highlight pair-card"', self::view($html, 'list'));
    }

    /**
     * korbo26's Vzduchovky (programme 13) has three demo photos: its row carries the first
     * one's thumbnail, once, in a frame over the event's placeholder, keyed for the morph,
     * which leaves its loaded mark alone.
     */
    public function testARowWithPhotosHasOneThumbnail(): void
    {
        $html = (string) $this->request($this->createApp('korbo26'), 'GET', '/programy/seznam')->getBody();
        $row = self::article(self::view($html, 'overview'), 13);

        self::assertStringStartsWith('<article class="pl-item has-thumb" data-key="13"', $row);
        self::assertSame(1, substr_count($row, '<span class="pl-thumb-frame" data-key="thumb" aria-hidden="true">'));
        self::assertSame(1, substr_count($row, 'class="pl-thumb"'));
        self::assertStringContainsString(
            '<img class="pl-thumb" src="/events/korbo26/demo/strelba-1-thumb.webp" alt="" loading="lazy" decoding="async" crossorigin="anonymous" data-photo data-morph-keep="class">',
            $row,
        );
        self::assertStringContainsString('class="photo-mark', $row, 'the placeholder under the thumbnail');
    }

    /** A programme without photos (korbo26's programme 2) has no frame at all. */
    public function testARowWithoutPhotosHasNoFrame(): void
    {
        $html = (string) $this->request($this->createApp('korbo26'), 'GET', '/programy/seznam')->getBody();
        $row = self::article(self::view($html, 'overview'), 2);

        self::assertStringNotContainsString('has-thumb', $row);
        self::assertStringNotContainsString('pl-thumb', $row);
        self::assertStringNotContainsString('photo-mark', $row);
    }

    /** Moje's rows are the same component: the participant's Speed dating (programme 5) carries its thumbnail. */
    public function testMojeShowsTheThumbnailToo(): void
    {
        $app = $this->createApp('korbo26');
        $this->loginAs($app, 1);
        $html = (string) $this->request($app, 'GET', '/programy/moje')->getBody();
        $row = self::article(self::view($html, 'list'), 5);

        self::assertStringStartsWith('<article class="pl-item is-registered has-thumb" data-key="5"', $row);
        self::assertStringContainsString('<img class="pl-thumb" src="/events/korbo26/demo/seznamka-1-thumb.webp"', $row);
    }
}
