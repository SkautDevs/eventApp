<?php

declare(strict_types=1);

namespace Tests\Functional;

use App\Program\LocalProgramProvider;
use App\Program\Participant;
use App\Program\ProgramProviderInterface;
use App\Program\Programme;
use App\Program\Section;
use App\Push\MessageRepository;
use DateTimeImmutable;
use LogicException;
use Psr\Clock\ClockInterface;
use Tests\CoreStylesheet;
use Tests\FixedClock;

/**
 * Domů. Which half of it a reader sees follows the event's dates, so every assertion that
 * depends on the phase runs on a fixture event whose dates never move: window-before and
 * window-open (2098, so always "before"), listed-past (2025) and korbo26 (2026, over for good),
 * or `blocks` under a clock of the test's own.
 */
final class HomepageTest extends AppTestCase
{
    /** The `blocks` event's clocks: before its registration window, while it is open, and on its first day. */
    private const string BEFORE = '2027-03-01T12:00:00+01:00';

    private const string OPEN = '2027-04-01T12:00:00+02:00';

    private const string DURING = '2027-05-19T08:00:00+02:00';

    private const array LOGIN = ['login', 'todo', 'Přihlas se do aplikace', '/blocks/profil'];

    private const array DEAL = ['deal-sfh', 'todo', 'Bezpečný skauting', 'https://deal.example/sfh#token=t1'];

    private const array PAID = ['status', 'done', 'Registrace je zaplacená', null];

    private function fixture(string $slug, array $overrides = []): \Slim\App
    {
        return $this->createApp($slug, $overrides, fixtureEvent: true);
    }

    public function testHomepageRenders(): void
    {
        $response = $this->request($this->createApp(), 'GET', '/');

        self::assertSame(200, $response->getStatusCode());
        $html = (string) $response->getBody();
        self::assertStringContainsString('Obrok 2019', $html);
        self::assertStringContainsString('Krizový telefon', $html);
    }

    public function testAnEventWithoutAFooterLinkRendersNoEmptyLink(): void
    {
        $html = (string) $this->request($this->createApp('korbo26'), 'GET', '/')->getBody();
        self::assertStringNotContainsString('<a href=""></a>', $html);
    }

    public function testTheAppBarHomeLinkIsNamedForTheEvent(): void
    {
        $app = $this->createApp('korbo26');
        $name = \App\EventConfig::load($this->eventsDir(), 'korbo26')->name;
        self::assertStringContainsString('<span class="sr-only">' . htmlspecialchars($name) . ' – úvod</span>', (string) $this->request($app, 'GET', '/nastenka')->getBody());
    }

    public function testLongUrlsWrapInsteadOfBeingClipped(): void
    {
        $css = CoreStylesheet::read();
        foreach (['.news-body', '.sheet-perex', '.pl-perex'] as $selector) {
            self::assertMatchesRegularExpression('/' . preg_quote($selector, '/') . '\s*\{[^}]*overflow-wrap:\s*anywhere/', $css, $selector);
        }
    }

    /** The crisis contact moved to Nástěnka (InfoModuleTest); Domů carries none. */
    public function testTheEmergencyBoxIsNotOnTheHomeScreen(): void
    {
        $html = (string) $this->request($this->createApp('obrok27'), 'GET', '/')->getBody();

        self::assertStringNotContainsString('class="emergency', $html);
        self::assertStringNotContainsString('tel:', $html);
    }

    // --- before the start ------------------------------------------------------

    public function testBeforeTheStartTheCountdownShows(): void
    {
        $html = (string) $this->request($this->fixture('window-before'), 'GET', '/')->getBody();

        self::assertMatchesRegularExpression('#<a class="link-card countdown" data-countdown data-start="2098-06-02" href="/window-before/programy"><h3>Potkáme se už za <span data-countdown-days>\d+</span> <span data-countdown-unit>(den|dny|dní)</span></h3><p class="card-date">2\.–5\. 6\. 2098</p></a>#u', $html);
        self::assertStringNotContainsString('home-date', $html);
        self::assertStringNotContainsString('Starší notifikace', $html);
        self::assertStringNotContainsString('data-next-up', $html);
    }

    public function testTheOrderBeforeTheStart(): void
    {
        $messages = new MessageRepository(self::memoryDb());
        $app = $this->blocks(self::OPEN, [MessageRepository::class => $messages]);
        self::message($messages, 'Sraz', '2027-03-20 10:00:00');
        $this->loginAs($app, 1);
        $html = $this->home($app);

        $positions = array_map(static fn(string $part): int|false => strpos($html, $part), [
            'logo' => 'class="logo mainLogo"',
            'checklist' => 'class="checklist"',
            'notifikace' => '<div class="news"',
            'device' => 'data-device-card',
            'countdown' => 'data-countdown',
            'links' => 'class="highlight"',
        ]);
        self::assertNotContains(false, $positions);
        $sorted = $positions;
        asort($sorted);
        self::assertSame(array_keys($positions), array_keys($sorted));
    }

    public function testOnlyTheNewestNotifikaceIsShownBeforeTheStart(): void
    {
        $messages = new MessageRepository(self::memoryDb());
        $app = $this->blocks(self::OPEN, [MessageRepository::class => $messages]);
        self::message($messages, 'Starší zpráva', '2027-03-19 10:00:00');
        self::message($messages, 'Novější zpráva', '2027-03-20 10:00:00');
        // newer still, and not for this reader: one for a role, one for a programme
        self::message($messages, 'Jen pro tl', '2027-03-21 10:00:00', role: 'tl');
        self::message($messages, 'O Keramice', '2027-03-22 10:00:00', programmeId: 11);
        $this->loginAs($app, 1);
        $html = $this->home($app);

        self::assertSame(1, substr_count($html, '<div class="news"'));
        self::assertMatchesRegularExpression('#<div class="news" data-key="message-\d+">\s*<p><strong>Novější zpráva</strong> <small class="news-when" data-sent-at="2027-03-20T10:00:00\+01:00">[^<]+</small></p>\s*<p class="news-body">tělo</p>\s*</div>\s*<p data-key="news-all"><a class="btn" href="/blocks/nastenka">Všechny notifikace</a></p>#u', $html);
        self::assertStringNotContainsString('Starší notifikace', $html);
    }

    /** Before the start a message about a programme is its readers' too, the auto-enrolled ones included. */
    public function testTheNewestNotifikaceMayBeAboutTheReadersProgramme(): void
    {
        $messages = new MessageRepository(self::memoryDb());
        $app = $this->blocks(self::OPEN, [MessageRepository::class => $messages]);
        self::message($messages, 'O Snídani', '2027-03-22 10:00:00', programmeId: 1);

        self::assertStringNotContainsString('O Snídani', $this->home($app));
        $this->loginAs($app, 1);
        self::assertMatchesRegularExpression('#O Snídani</strong>.*?<p class="news-programme">Snídaně</p>#s', $this->home($app));
    }

    public function testWithoutANotifikaceThereIsNeitherACardNorTheLink(): void
    {
        $html = $this->home($this->blocks(self::OPEN));

        self::assertStringNotContainsString('<div class="news"', $html);
        self::assertStringNotContainsString('Všechny notifikace', $html);
    }

    public function testCoTeCekaAndTheColophonAreGone(): void
    {
        foreach ([self::BEFORE, self::OPEN, self::DURING] as $at) {
            $html = $this->home($this->blocks($at));

            self::assertStringNotContainsString('Co tě čeká', $html);
            self::assertStringNotContainsString('colophon', $html);
        }
        // and on an event whose footer is filled in
        self::assertStringNotContainsString('colophon', $this->home($this->createApp('obrok19')));
    }

    /** @return iterable<string, array{string, string}> a clock with the window open, and the day the messages were sent */
    public static function reminderPhases(): iterable
    {
        // the event starts on 19 May and its registration ends on the 23rd
        yield 'before the start, the newest one' => [self::OPEN, '2027-04-01'];
        yield "from the start, today's" => [self::DURING, '2027-05-19'];
    }

    /** A reminder is there only while it holds: participant 1 has blocks to pick, 3 has them all. */
    #[\PHPUnit\Framework\Attributes\DataProvider('reminderPhases')]
    public function testAReminderIsListedOnlyWhileItHolds(string $at, string $day): void
    {
        $messages = new MessageRepository(self::memoryDb());
        foreach ([1 => true, 3 => false, 0 => false] as $participant => $shown) {
            $_SESSION = [];
            // the app first: it sets the process's zone to Prague, which the stamps are written in
            $app = $this->blocks($at, [MessageRepository::class => $messages]);
            if ($messages->count('blocks') === 0) {
                self::message($messages, 'Pro všechny', $day . ' 06:00:00');
                self::message($messages, 'Vyber si programy', $day . ' 07:00:00', pending: 'programmes');
            }
            if ($participant !== 0) {
                $this->loginAs($app, $participant);
            }
            $html = $this->home($app);

            self::assertSame($shown, str_contains($html, 'Vyber si programy'), 'participant ' . $participant);
            // with the reminder gone the message before it is the newest
            self::assertSame(!$shown || $at === self::DURING, str_contains($html, 'Pro všechny'), 'participant ' . $participant);
            self::assertStringNotContainsString('Pro: ', $html);
            self::assertStringNotContainsString('news-programme', $html);
        }
    }

    /** What cannot be read is not known to hold; the deal is on the participant, who was read. */
    #[\PHPUnit\Framework\Attributes\DataProvider('programmeReads')]
    public function testAFailedProgrammeReadHidesOnlyTheProgrammesReminder(string $read): void
    {
        $messages = new MessageRepository(self::memoryDb());
        $app = $this->blocks(self::DURING, [MessageRepository::class => $messages, ProgramProviderInterface::class => $this->failing([$read])]);
        self::message($messages, 'Vyber si programy', '2027-05-19 07:00:00', pending: 'programmes');
        self::message($messages, 'Dodělej kurz', '2027-05-19 07:30:00', pending: 'deal:sfh');
        $this->loginAs($app, 1);
        $html = $this->home($app);

        self::assertStringNotContainsString('Vyber si programy', $html);
        self::assertStringContainsString('Dodělej kurz', $html);
    }

    // --- the checklist -------------------------------------------------------------

    /** @param array<string, mixed> $overrides */
    private function blocks(string $at, array $overrides = []): \Slim\App
    {
        return $this->fixture('blocks', $overrides + [ClockInterface::class => new FixedClock(new DateTimeImmutable($at))]);
    }

    private function home(\Slim\App $app): string
    {
        $response = $this->request($app, 'GET', '/');
        self::assertSame(200, $response->getStatusCode());

        return (string) $response->getBody();
    }

    private static function message(MessageRepository $messages, string $title, string $at, ?string $role = null, ?int $programmeId = null, ?string $pending = null): void
    {
        $messages->add(event: 'blocks', programmeId: $programmeId, role: $role, subcamp: null, pending: $pending, targetLabel: 'Komu', title: $title, body: 'tělo', signature: 'Lung', sent: 0, removed: 0, unreached: null, at: new DateTimeImmutable($at));
    }

    /**
     * The checklist's items as key, state, label and link, in the order of the page; null
     * without a list.
     *
     * @return list<array{?string, string, string, ?string}>|null
     */
    private static function checklist(string $html): ?array
    {
        $document = \Dom\HTMLDocument::createFromString($html, \LIBXML_NOERROR);
        if ($document->querySelector('.checklist ul') === null) {
            return null;
        }
        self::assertSame('Co ještě zbývá', $document->querySelector('.checklist h2')?->textContent);
        $items = [];
        foreach ($document->querySelectorAll('.checklist li') as $item) {
            $items[] = [
                $item->getAttribute('data-key'),
                str_replace('checklist-item is-', '', (string) $item->getAttribute('class')),
                (string) $item->querySelector('.checklist-label')?->textContent,
                $item->querySelector('a')?->getAttribute('href'),
            ];
        }

        return $items;
    }

    public function testTheChecklistListsWhatIsOpen(): void
    {
        $app = $this->blocks(self::OPEN);
        $this->loginAs($app, 1);
        $html = $this->home($app);

        self::assertSame(
            [self::DEAL, ['programmes', 'todo', 'Zbývá ti vybrat 2 bloky', '/blocks/programy/vyber'], self::PAID],
            self::checklist($html),
        );
        // a link out of the app opens in a new tab and says so; one inside it does neither
        self::assertMatchesRegularExpression('#<a class="checklist-row" href="https://deal\.example/sfh\#token=t1" target="_blank" rel="noopener">.*?\(otevře se v nové záložce\)</span></a>#s', $html);
        self::assertStringContainsString('<a class="checklist-row" href="/blocks/programy/vyber">', $html);
    }

    /** Nobody is asked to pick in an optional block: no item, before the window or in it. */
    public function testOnlyOptionalBlocksLeaveNoProgrammesItem(): void
    {
        foreach ([self::BEFORE, self::OPEN] as $at) {
            $provider = new class (new LocalProgramProvider(dirname(__DIR__) . '/fixtures/events/blocks/fixtures', $this->stubState)) extends DelegatingProvider {
                public function getSections(): array
                {
                    return array_map(static fn(Section $section): Section => new Section($section->id, $section->title, $section->description), parent::getSections());
                }
            };
            $app = $this->blocks($at, [ProgramProviderInterface::class => $provider]);
            $this->loginAs($app, 1);

            self::assertSame([self::DEAL, self::PAID], self::checklist($this->home($app)), $at);
        }
    }

    /** An item's state is in words too, not only in its icon. */
    public function testAnItemsStateIsSaidInWords(): void
    {
        $app = $this->blocks(self::BEFORE);
        $this->loginAs($app, 1);
        $html = $this->home($app);

        self::assertStringContainsString('<span class="checklist-label">Registrace je zaplacená</span><span class="sr-only"> (hotovo)</span>', $html);
        self::assertStringContainsString('<span class="checklist-label">Výběr programů začne 15. 3. v 18:00</span><span class="sr-only"> (čeká se)</span>', $html);
        self::assertStringContainsString('<span class="checklist-label">Bezpečný skauting</span><span class="sr-only"> (zbývá)</span>', $html);
    }

    public function testALoggedOutReaderIsAskedToLogIn(): void
    {
        foreach ([self::BEFORE, self::OPEN, self::DURING] as $at) {
            $html = $this->home($this->blocks($at));

            self::assertSame([self::LOGIN], self::checklist($html), $at);
            // the checklist is the way in: no second card asks for the same
            self::assertStringNotContainsString('pair-card', $html, $at);
        }
    }

    public function testAnApprovedReaderIsAskedToPay(): void
    {
        $app = $this->blocks(self::OPEN);
        $this->loginAs($app, 2);

        self::assertSame(
            [
                ['status', 'todo', 'Zaplať registraci', 'https://kissj.example/v2/event/blocks'],
                ['deal-sfh', 'done', 'Bezpečný skauting', null],
            ],
            self::checklist($this->home($app)),
        );
    }

    public function testWithEverythingDoneItIsOneLine(): void
    {
        $app = $this->blocks(self::OPEN);
        $this->loginAs($app, 3);
        $html = $this->home($app);

        self::assertStringContainsString('Všechno máš hotovo.', $html);
        self::assertNull(self::checklist($html));
        self::assertStringNotContainsString('Co ještě zbývá', $html);
    }

    public function testBeforeTheWindowTheProgrammesWait(): void
    {
        $app = $this->blocks(self::BEFORE);
        $this->loginAs($app, 1);

        self::assertSame(
            [self::DEAL, ['programmes', 'waiting', 'Výběr programů začne 15. 3. v 18:00', null], self::PAID],
            self::checklist($this->home($app)),
        );
    }

    public function testFromTheStartADoneChecklistIsGone(): void
    {
        $app = $this->blocks(self::DURING);
        $this->loginAs($app, 3);
        self::assertStringNotContainsString('class="checklist', $this->home($app));

        $_SESSION = [];
        $app = $this->blocks(self::DURING);
        $this->loginAs($app, 1);
        $html = $this->home($app);
        self::assertSame(
            [self::DEAL, ['programmes', 'todo', 'Zbývá ti vybrat 2 bloky', '/blocks/programy/vyber'], self::PAID],
            self::checklist($html),
        );
        self::assertGreaterThan(strpos($html, 'data-next-up'), strpos($html, 'class="checklist"'));
        self::assertLessThan(strpos($html, 'data-device-card'), strpos($html, 'class="checklist"'));
    }

    /**
     * The local source of `blocks` with the named reads failing.
     *
     * @param list<string> $down
     */
    private function failing(array $down): ProgramProviderInterface
    {
        return new class (new LocalProgramProvider(dirname(__DIR__) . '/fixtures/events/blocks/fixtures', $this->stubState), $down) extends DelegatingProvider {
            public int $participantReads = 0;

            /** @param list<string> $down */
            public function __construct(ProgramProviderInterface $inner, private readonly array $down)
            {
                parent::__construct($inner);
            }

            public function getParticipant(string $sessionToken): Participant
            {
                $this->participantReads++;
                $this->fail('participant');

                return parent::getParticipant($sessionToken);
            }

            public function getPrograms(): array
            {
                $this->fail('programs');

                return parent::getPrograms();
            }

            public function getSections(): array
            {
                $this->fail('sections');

                return parent::getSections();
            }

            public function getRegistrationWindow(): \App\Program\RegistrationWindow
            {
                $this->fail('window');

                return parent::getRegistrationWindow();
            }

            private function fail(string $read): void
            {
                if (in_array($read, $this->down, true)) {
                    throw new \App\Program\ProgramUnavailableException('down');
                }
            }
        };
    }

    public function testAFailedParticipantReadHasNoChecklist(): void
    {
        foreach ([self::OPEN, self::DURING] as $at) {
            $_SESSION = [];
            $app = $this->blocks($at, [ProgramProviderInterface::class => $this->failing(['participant'])]);
            $this->loginAs($app, 1, 'Jana Nováková');
            $html = $this->home($app);

            self::assertStringNotContainsString('class="checklist', $html, $at);
            self::assertStringContainsString('tab-avatar', $html, $at . ': still logged in');
        }
    }

    /** @return iterable<string, array{string}> */
    public static function programmeReads(): iterable
    {
        yield 'the programmes' => ['programs'];
        yield 'the sections' => ['sections'];
        yield 'the window' => ['window'];
    }

    /**
     * Without the programmes nothing is said about them, and a reader whose other items are
     * done is not told that everything is.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('programmeReads')]
    public function testAFailedProgrammeReadClaimsNothingAboutThem(string $read): void
    {
        $app = $this->blocks(self::OPEN, [ProgramProviderInterface::class => $this->failing([$read])]);
        $this->loginAs($app, 1);
        self::assertSame([self::DEAL, self::PAID], self::checklist($this->home($app)));

        $_SESSION = [];
        $app = $this->blocks(self::OPEN, [ProgramProviderInterface::class => $this->failing([$read])]);
        $this->loginAs($app, 3);
        $html = $this->home($app);
        self::assertStringNotContainsString('class="checklist', $html);
        self::assertStringNotContainsString('Všechno máš hotovo.', $html);
    }

    public function testTheParticipantIsReadOnce(): void
    {
        foreach ([self::OPEN, self::DURING] as $at) {
            $_SESSION = [];
            $provider = $this->failing([]);
            $app = $this->blocks($at, [ProgramProviderInterface::class => $provider]);
            $this->loginAs($app, 1);
            $this->home($app);

            self::assertSame(1, $provider->participantReads, $at);
        }
    }

    /** Before the start too a session kissj no longer knows logs the reader out, and the page says why. */
    public function testAnExpiredSessionBeforeTheStartAsksToLogInAgain(): void
    {
        $provider = new class (new LocalProgramProvider(dirname(__DIR__) . '/fixtures/events/blocks/fixtures', $this->stubState)) extends DelegatingProvider {
            public function getParticipant(string $sessionToken): Participant
            {
                throw new \App\Program\SessionExpiredException();
            }
        };
        $app = $this->blocks(self::OPEN, [ProgramProviderInterface::class => $provider]);
        $this->loginAs($app, 1);
        $response = $this->request($app, 'GET', '/');

        self::assertSame('1', $response->getHeaderLine('X-Toast'));
        self::assertSame([self::LOGIN], self::checklist((string) $response->getBody()));
    }

    /**
     * navigamus27 before its start: nothing is known about a paired reader, neither a
     * registration nor a block, so nothing is said, not even that everything is done.
     */
    public function testAChecklistWithoutAnItemIsNotShown(): void
    {
        $app = $this->createApp('navigamus27', [ClockInterface::class => new FixedClock(new DateTimeImmutable(self::OPEN))]);
        $this->loginAs($app, 1);
        $html = $this->home($app);

        self::assertStringContainsString('data-countdown', $html);
        self::assertStringNotContainsString('Všechno máš hotovo.', $html);
        self::assertStringNotContainsString('class="checklist', $html);
    }

    /** After the window a paid reader has no programmes item, and their paid registration is all there is: done. */
    public function testAPaidReaderAfterTheWindowIsDone(): void
    {
        $provider = new class (new LocalProgramProvider(dirname(__DIR__) . '/fixtures/events/blocks/fixtures', $this->stubState)) extends DelegatingProvider {
            public function getRegistrationWindow(): \App\Program\RegistrationWindow
            {
                return new \App\Program\RegistrationWindow(new DateTimeImmutable('2027-03-01T00:00:00+01:00'), new DateTimeImmutable('2027-03-20T00:00:00+01:00'));
            }
        };
        $app = $this->blocks(self::OPEN, [ProgramProviderInterface::class => $provider]);
        $this->loginAs($app, 3);

        self::assertStringContainsString('Všechno máš hotovo.', $this->home($app));
    }

    /** An event without dates renders as during it, and obrok19 asks a paired reader for nothing. */
    public function testAnEventThatAsksForNothingHasNoChecklist(): void
    {
        $app = $this->createApp('obrok19');
        $this->loginAs($app, 1);

        self::assertStringNotContainsString('class="checklist', $this->home($app));
    }

    /** Without `kissjUrl` its items are lines, not links. */
    public function testWithoutAKissjUrlTheItemHasNoLink(): void
    {
        $provider = new LocalProgramProvider(dirname(__DIR__) . '/fixtures/events/blocks/fixtures', $this->stubState);
        $app = $this->fixture('window-open', [ProgramProviderInterface::class => $provider]);
        $this->loginAs($app, 2);

        self::assertSame(['status', 'todo', 'Zaplať registraci', null], self::checklist($this->home($app))[0] ?? null);
    }

    // --- from the start ----------------------------------------------------------

    public function testFromTheStartTodaysDateAndTheNotificationsShow(): void
    {
        $messages = new MessageRepository(self::memoryDb());
        // the app first: it sets the process's zone to Prague, which the stamps are written
        // in, so the run does not depend on the zone PHP started in
        $app = $this->fixture('listed-past', [MessageRepository::class => $messages]);
        $messages->add(event: 'listed-past', programmeId: null, role: null, subcamp: null, pending: null, targetLabel: 'Všem', title: 'Dnešní zpráva', body: 'dnes', signature: 'Lung', sent: 0, removed: 0, unreached: null);
        $messages->add(event: 'listed-past', programmeId: null, role: null, subcamp: null, pending: null, targetLabel: 'Všem', title: 'Starší zpráva', body: 'předevčírem', signature: 'Lung', sent: 0, removed: 0, unreached: null, at: new \DateTimeImmutable('-2 days'));
        $html = (string) $this->request($app, 'GET', '/')->getBody();

        // the server's day, and the device clock's once www/js/home/countdown.js redraws it
        self::assertMatchesRegularExpression('#<h2 class="home-date" data-home-date>(Pondělí|Úterý|Středa|Čtvrtek|Pátek|Sobota|Neděle) \d{1,2}\. \d{1,2}\.</h2>#u', $html);
        // today's as full cards, the same markup as on Nástěnka; the older one only there
        self::assertMatchesRegularExpression('#<div class="news" data-key="message-\d+">\s*<p><strong>Dnešní zpráva</strong> <small class="news-when" data-sent-at="\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d\+0[12]:00">[^<]+</small></p>\s*<p class="news-body">dnes</p>#u', $html);
        self::assertStringNotContainsString('Starší zpráva', $html);
        self::assertStringContainsString('<a class="btn" href="/listed-past/nastenka">Starší notifikace</a>', $html);
        self::assertStringNotContainsString('class="emergency', $html);
        self::assertStringNotContainsString('data-countdown', $html);
        self::assertStringNotContainsString('Co tě čeká', $html);
    }

    /**
     * The roles fixture event has no dates, so Domů shows today's notifikace; participants
     * 1 and 2 hold `ist`, participant 3 `tl`, and a role message is for a paired reader of
     * that role only, under a `Pro:` line.
     */
    public function testARoleMessageIsShownOnlyToThatRole(): void
    {
        $messages = new MessageRepository(self::memoryDb());
        // the app first: it sets the process's zone to Prague, which the stamps are written in
        $ist = $this->fixture('roles', [MessageRepository::class => $messages]);
        $messages->add(event: 'roles', programmeId: null, role: 'ist', subcamp: null, pending: null, targetLabel: 'IST', title: 'Jen IST', body: 'a', signature: 'Lung', sent: 0, removed: 0, unreached: 0);
        $messages->add(event: 'roles', programmeId: null, role: null, subcamp: null, pending: null, targetLabel: 'Všem', title: 'Pro všechny', body: 'b', signature: 'Lung', sent: 0, removed: 0, unreached: null);

        $this->loginAs($ist, 1);
        $html = (string) $this->request($ist, 'GET', '/')->getBody();
        self::assertMatchesRegularExpression('#<p><strong>Jen IST</strong> <small[^>]*>[^<]*</small></p>\s*<p class="news-programme">Pro: IST</p>#u', $html);
        self::assertStringContainsString('Pro všechny', $html);
        self::assertSame(1, substr_count($html, 'class="news-programme"'), 'the message for everyone has no Pro: line');

        foreach (['tl' => 3, 'logged out' => null] as $reader => $participant) {
            $_SESSION = [];
            $app = $this->fixture('roles', [MessageRepository::class => $messages]);
            if ($participant !== null) {
                $this->loginAs($app, $participant);
            }
            $html = (string) $this->request($app, 'GET', '/')->getBody();
            self::assertStringContainsString('Pro všechny', $html, $reader);
            self::assertStringNotContainsString('Jen IST', $html, $reader);
            self::assertStringNotContainsString('Pro: ', $html, $reader);
        }
    }

    /** As a role message: a subcamp message is for a paired reader of that subcamp only, `ot` included. */
    public function testASubcampMessageIsShownOnlyToThatSubcamp(): void
    {
        $messages = new MessageRepository(self::memoryDb());
        // the app first: it sets the process's zone to Prague, which the stamps are written in
        $orange = $this->fixture('roles', [MessageRepository::class => $messages]);
        $messages->add(event: 'roles', programmeId: null, role: null, subcamp: 'orange', pending: null, targetLabel: 'Oranžový subcamp', title: 'Jen oranžoví', body: 'a', signature: 'Lung', sent: 0, removed: 0, unreached: 0);
        $messages->add(event: 'roles', programmeId: null, role: null, subcamp: null, pending: null, targetLabel: 'Všem', title: 'Pro všechny', body: 'b', signature: 'Lung', sent: 0, removed: 0, unreached: null);

        $this->loginAs($orange, 3);
        $html = (string) $this->request($orange, 'GET', '/')->getBody();
        self::assertMatchesRegularExpression('#<p><strong>Jen oranžoví</strong> <small[^>]*>[^<]*</small></p>\s*<p class="news-programme">Pro: Oranžový subcamp</p>#u', $html);
        self::assertStringContainsString('Pro všechny', $html);

        foreach (['green' => 2, 'ot' => 4, 'logged out' => null] as $reader => $participant) {
            $_SESSION = [];
            $app = $this->fixture('roles', [MessageRepository::class => $messages]);
            if ($participant !== null) {
                $this->loginAs($app, $participant);
            }
            $html = (string) $this->request($app, 'GET', '/')->getBody();
            self::assertStringContainsString('Pro všechny', $html, $reader);
            self::assertStringNotContainsString('Jen oranžoví', $html, $reader);
            self::assertStringNotContainsString('Pro: ', $html, $reader);
        }
    }

    public function testAnEventWithoutDatesRendersAsDuringIt(): void
    {
        $html = (string) $this->request($this->createApp('obrok19'), 'GET', '/')->getBody();

        self::assertStringContainsString('class="home-date"', $html);
        self::assertStringNotContainsString('data-countdown', $html);
    }

    // --- every phase ---------------------------------------------------------------

    /** @return iterable<string, array{string}> */
    public static function phases(): iterable
    {
        yield 'before, window not open' => ['window-before'];
        yield 'before, window open' => ['window-open'];
        yield 'after the end' => ['listed-past'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('phases')]
    public function testTheDeviceCardShowsInEveryPhase(string $slug): void
    {
        $html = $this->home($this->fixture($slug));

        self::assertSame(1, substr_count($html, 'data-device-card'));
        // the app bar keeps the event's mark on Domů as on every screen
        self::assertStringContainsString('<img class="appbar-logo" src="events/obrok19/Obrok19_minilogo.png" alt="">', $html);
    }

    /** One card, rendered hidden with both steps open and both done lines hidden: the scripts draw it. */
    public function testTheDeviceCardHasTwoSteps(): void
    {
        $html = $this->home($this->blocks(self::OPEN));

        self::assertSame(1, preg_match('#<section class="device-card".*?</section>#s', $html, $found));
        $card = $found[0];
        self::assertStringStartsWith('<section class="device-card" aria-label="Nastav si aplikaci" data-device-card data-key="device-card" data-morph-keep="hidden" hidden tabindex="-1">', $card);
        $parts = [
            '<h2>Nastav si aplikaci</h2>',
            '<div class="device-step" data-install-step data-key="install-step" data-morph-keep="hidden" hidden>',
            // the event's short name
            '<h3>1. Ulož si Bloky na plochu</h3>',
            '<button type="button" class="btn install-btn">Uložit jako aplikaci</button>',
            '<p class="device-done" data-install-done data-key="install-done" data-morph-keep="hidden" hidden><i class="fas fa-check-circle" aria-hidden="true"></i>Na ploše už ji máš.</p>',
            '<div class="device-step" data-push-step data-key="push-step" data-morph-keep="hidden" hidden>',
            '<h3>2. Zapni si notifikace</h3>',
            '<p class="push-intro">Pošleme ti změny programu a důležité zprávy od organizátorů.</p>',
            '<p class="push-enable"><button type="button" class="btn btn-primary" data-push-toggle>Zapnout notifikace</button></p>',
            '<p class="push-status" role="status" data-morph-keep="hidden" hidden></p>',
            '<p class="device-done" data-push-on data-key="push-done" data-morph-keep="hidden" hidden><i class="fas fa-check-circle" aria-hidden="true"></i>Notifikace máš zapnuté.</p>',
        ];
        $at = 0;
        foreach ($parts as $part) {
            $found = strpos($card, $part, $at);
            self::assertIsInt($found, 'missing or out of order: ' . $part);
            $at = $found;
        }
    }

    /** Step two is the push feature's: an event without it has the card with step one alone, on Domů and Profil. */
    public function testAnEventWithoutPushHasNoSecondStep(): void
    {
        $app = $this->fixture('programs');
        foreach (['/', '/profil'] as $path) {
            $html = (string) $this->request($app, 'GET', $path)->getBody();

            self::assertStringContainsString('data-install-step', $html, $path);
            foreach (['data-push-step', 'data-push-toggle', 'data-push-on', 'Zapni si notifikace'] as $part) {
                self::assertStringNotContainsString($part, $html, $path);
            }
        }
    }

    // --- Můj program -------------------------------------------------------------

    /**
     * The server picks the cards and writes their leads, so a reader without JavaScript sees
     * the right ones; www/js/home/nextup.js draws them again from the device clock. At 13:30
     * on 18 Sep, inside the camp: 5, 10 and 26 are over, 31 starts within the hour, 45 and 50
     * come next.
     */
    public function testAPairedParticipantsNextProgrammesArePickedByTheServer(): void
    {
        $app = $this->createApp('korbo26', [ClockInterface::class => new FixedClock(new \DateTimeImmutable('2026-09-18T13:30:00+02:00'))]);
        $this->pair($app);
        $html = (string) $this->request($app, 'GET', '/')->getBody();

        // all six of the fixture participant's programmes are there for the device clock;
        // the preregistered 3 and 36 are in no participant's list kissj sends (a known
        // limitation: which ones are this participant's needs their role from kissj)
        self::assertSame(6, substr_count($html, 'class="link-card is-highlight next-card"'));
        // each card links to its programme's sheet in Moje, and 36 and 3 have none
        preg_match_all('#class="link-card is-highlight next-card" href="([^"]*)"#', $html, $hrefs);
        self::assertSame(
            [
                '/korbo26/programy/moje#section-6-program-5',
                '/korbo26/programy/moje#section-1-program-10',
                '/korbo26/programy/moje#section-1-program-26',
                '/korbo26/programy/moje#section-3-program-31',
                '/korbo26/programy/moje#section-3-program-45',
                '/korbo26/programy/moje#section-1-program-50',
            ],
            $hrefs[1],
        );
        // the three not yet over are shown with their leads, the ones over stay hidden
        preg_match_all('#data-key="(\d+)"[^>]*data-deep-link( hidden)?>.*?<p class="next-lead" data-next-lead>([^<]*)</p>#s', $html, $cards, PREG_SET_ORDER);
        self::assertSame(
            [
                ['5', ' hidden', ''],
                ['10', ' hidden', ''],
                ['26', ' hidden', ''],
                ['31', '', 'Za 30 min · 14:00'],
                ['45', '', '11:00 · Nástěnka'],
                ['50', '', '16:00'],
            ],
            array_map(static fn(array $card): array => [$card[1], $card[2], $card[3]], $cards),
        );
        self::assertStringContainsString('<section class="next-up" aria-label="Tvůj program" data-next-up>', $html);
        self::assertStringContainsString('<h2>Můj program</h2>', $html);
        // 45: Street magic, 11:00–15:00 on 19 Sep at Nástěnka, in the section Kulturní
        self::assertMatchesRegularExpression('#<a class="link-card is-highlight next-card" href="/korbo26/programy/moje\#section-3-program-45" data-key="45" data-start="2026-09-19T11:00:00\+02:00" data-end="2026-09-19T15:00:00\+02:00" data-time="11:00" data-until="do 15:00" data-location="Nástěnka" data-deep-link>#', $html);
        self::assertMatchesRegularExpression('#data-key="45".*?<p class="next-lead" data-next-lead>11:00 · Nástěnka</p>.*?<p class="next-section">Kulturní</p>#s', $html);
        // 31 has no location: no attribute, so the shell leaves the place out
        self::assertMatchesRegularExpression('#data-key="31" data-start="[^"]+" data-end="[^"]+" data-time="14:00" data-until="do 15:00" data-deep-link>#', $html);
        // after today's notifications, before the device card
        self::assertLessThan(strpos($html, 'data-device-card'), strpos($html, 'data-next-up'));
        self::assertGreaterThan(strpos($html, 'home-date'), strpos($html, 'data-next-up'));
    }

    /** kissj stores no enrolment for an auto-enrolled programme: it is in no list, yet the reader's. */
    public function testNextUpCanBeAnAutoenrolledProgramme(): void
    {
        $app = $this->createApp('korbo26', [
            ClockInterface::class => new FixedClock(new DateTimeImmutable('2026-09-16T09:30:00+02:00')),
            ProgramProviderInterface::class => $this->autoenrolledProvider(),
        ]);
        $this->pair($app);
        $html = (string) $this->request($app, 'GET', '/')->getBody();

        self::assertMatchesRegularExpression('#<a class="link-card is-highlight next-card" href="[^"]*" data-key="900" data-start="2026-09-16T10:00:00\+02:00"[^>]* data-deep-link>#', $html);
        self::assertMatchesRegularExpression('#data-key="900"[^>]*data-deep-link>.*?<p class="next-lead" data-next-lead>Za 30 min#s', $html);
    }

    /** A message to a programme the reader is auto-enrolled in is listed on Domů and on Nástěnka alike. */
    public function testAMessageToAnAutoenrolledProgrammeShowsOnHomeAndInfo(): void
    {
        $messages = new MessageRepository(self::memoryDb());
        $messages->add(event: 'korbo26', programmeId: 900, role: null, subcamp: null, pending: null, targetLabel: 'Program', title: 'Sraz před nástupem', body: 'a', signature: 'Lung', sent: 0, removed: 0, unreached: 0);
        $app = $this->createApp('korbo26', [
            MessageRepository::class => $messages,
            ProgramProviderInterface::class => $this->autoenrolledProvider(),
        ]);
        $this->pair($app);

        foreach (['/', '/nastenka'] as $path) {
            $html = (string) $this->request($app, 'GET', $path)->getBody();
            self::assertStringContainsString('Sraz před nástupem', $html, $path);
            self::assertStringContainsString('Slavnostní nástup', $html, $path);
        }
    }

    private function autoenrolledProvider(): DelegatingProvider
    {
        return new class (new LocalProgramProvider(dirname(__DIR__, 2) . '/events/korbo26/fixtures', $this->stubState)) extends DelegatingProvider {
            public function getPrograms(): array
            {
                return [...parent::getPrograms(), Programme::fromArray([
                    'id' => 900,
                    'name' => 'Slavnostní nástup',
                    'section' => ['id' => 2],
                    'start' => ['date' => '2026-09-16 10:00:00'],
                    'end' => ['date' => '2026-09-16 11:00:00'],
                    'preregistered' => true,
                    'targetRoles' => ['tp'],
                ]) ?? throw new LogicException('not a programme row')];
            }

            public function getParticipant(string $sessionToken): Participant
            {
                $participant = parent::getParticipant($sessionToken);

                return new Participant($participant->id, $participant->nickname, $participant->programmes, 'tp', null);
            }
        };
    }

    public function testOnceEverythingIsOverTheBoxAndEveryCardWaitForTheDeviceClock(): void
    {
        $app = $this->createApp('korbo26');
        $this->pair($app);
        $html = (string) $this->request($app, 'GET', '/')->getBody();

        // korbo26 is over: the server hides the box and every card, the shell shows them for a clock in the camp
        self::assertStringContainsString('<section class="next-up" aria-label="Tvůj program" data-next-up hidden>', $html);
        self::assertSame(6, preg_match_all('#class="link-card is-highlight next-card"[^>]* data-deep-link hidden>#', $html));
        self::assertSame(6, substr_count($html, '<p class="next-lead" data-next-lead></p>'));
    }

    public function testLoggedOutThereIsNoNextProgramme(): void
    {
        $html = (string) $this->request($this->createApp('korbo26'), 'GET', '/')->getBody();

        self::assertStringNotContainsString('data-next-up', $html);
    }

    /** kissj's 401 on the participant read: the reader is logged out and Profil says why. */
    public function testAnExpiredSessionLogsOutAndProfilSaysWhy(): void
    {
        $provider = new class (new \App\Program\LocalProgramProvider(dirname(__DIR__, 2) . '/events/korbo26/fixtures', $this->stubState)) extends DelegatingProvider {
            public bool $expired = false;

            public function getParticipant(string $sessionToken): \App\Program\Participant
            {
                if ($this->expired) {
                    throw new \App\Program\SessionExpiredException();
                }

                return parent::getParticipant($sessionToken);
            }
        };
        $app = $this->createApp('korbo26', [\App\Program\ProgramProviderInterface::class => $provider]);
        $this->pair($app);
        $provider->expired = true;

        $response = $this->request($app, 'GET', '/');
        $html = (string) $response->getBody();
        // marked, so the worker keeps this page out of the offline copy
        self::assertSame('1', $response->getHeaderLine('X-Toast'));
        self::assertStringNotContainsString('data-next-up', $html);
        self::assertStringNotContainsString('tab-avatar', $html);
        // the page renders logged out, and says why in a toast (Task 13 left it to Task 14)
        self::assertSame([['login', 'todo', 'Přihlas se do aplikace', '/korbo26/profil']], self::checklist($html));
        self::assertStringContainsString('<p><strong>Odhlášeno</strong><span>Propojení s KissJ už neplatí, přihlas se znovu.</span></p>', $html);
        // the loader's warm-up (a fragment) reads Profil first; the reader's own visit still sees the line
        $fragment = (string) $this->request($app, 'GET', '/profil', headers: ['X-Screen' => '1'])->getBody();
        self::assertStringContainsString('Propojení s KissJ už neplatí, přihlas se znovu.', $fragment);
        $profile = (string) $this->request($app, 'GET', '/profil')->getBody();
        self::assertStringContainsString('Propojení s KissJ už neplatí, přihlas se znovu.', $profile);
        self::assertStringContainsString('Nejsi přihlášen', $profile);

        // a new pairing start is the reader acting on it: the line goes
        $this->request($app, 'POST', '/profil/propojit');
        self::assertStringNotContainsString('Propojení s KissJ už neplatí', (string) $this->request($app, 'GET', '/profil')->getBody());
    }

    /** An outage is not a logout: the cards are left out and the reader stays paired. */
    public function testAnOutageKeepsTheReaderPaired(): void
    {
        $provider = new class (new \App\Program\LocalProgramProvider(dirname(__DIR__, 2) . '/events/korbo26/fixtures', $this->stubState)) extends DelegatingProvider {
            public bool $down = false;

            public function getParticipant(string $sessionToken): \App\Program\Participant
            {
                if ($this->down) {
                    throw new \App\Program\ProgramUnavailableException('down');
                }

                return parent::getParticipant($sessionToken);
            }

            public function getSections(): array
            {
                if ($this->down) {
                    throw new \App\Program\ProgramUnavailableException('down');
                }

                return parent::getSections();
            }

            public function getRegistrationWindow(): \App\Program\RegistrationWindow
            {
                if ($this->down) {
                    throw new \App\Program\ProgramUnavailableException('down');
                }

                return parent::getRegistrationWindow();
            }
        };
        $app = $this->createApp('korbo26', [\App\Program\ProgramProviderInterface::class => $provider]);
        $this->pair($app);
        $provider->down = true;

        $response = $this->request($app, 'GET', '/');
        $html = (string) $response->getBody();
        self::assertSame(200, $response->getStatusCode());
        self::assertStringNotContainsString('data-next-up', $html);
        self::assertStringContainsString('<span class="tab-avatar" aria-hidden="true">JN</span>', $html);
    }
}
