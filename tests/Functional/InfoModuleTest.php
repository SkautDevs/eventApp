<?php

declare(strict_types=1);

namespace Tests\Functional;

use App\Program\ProgramProviderInterface;
use App\Program\LocalProgramProvider;
use App\Push\MessageRepository;
use App\Toast\Toasts;
use LogicException;
use Psr\Clock\ClockInterface;
use Tests\FixedClock;

/** Nástěnka: the notifications under day headings, Rozcestník (the crisis contact, the quick links, the FAQ) and the pill between the views. */
final class InfoModuleTest extends AppTestCase
{
    private MessageRepository $messages;

    protected function setUp(): void
    {
        parent::setUp();
        $this->messages = new MessageRepository(self::memoryDb());
    }

    private function app(string $slug = 'obrok27', array $overrides = []): \Slim\App
    {
        return $this->createApp($slug, overrides: $overrides + [MessageRepository::class => $this->messages]);
    }

    private function registeredId(string $slug): int
    {
        return json_decode((string) file_get_contents(dirname(__DIR__, 2) . '/events/' . $slug . '/fixtures/registered.json'), true)['1'][0];
    }

    /** A provider whose participant read can be made to fail after the pairing went through. */
    private function failingAfterPairing(string $slug, bool $fixtureEvent = false): DelegatingProvider
    {
        $events = $fixtureEvent ? dirname(__DIR__) . '/fixtures/events' : dirname(__DIR__, 2) . '/events';

        return new class (new LocalProgramProvider($events . '/' . $slug . '/fixtures', $this->stubState)) extends DelegatingProvider {
            public ?\Throwable $failure = null;

            public function getParticipant(string $sessionToken): \App\Program\Participant
            {
                if ($this->failure !== null) {
                    throw $this->failure;
                }

                return parent::getParticipant($sessionToken);
            }
        };
    }

    /** The first view is the notifications alone: the contact and the links are Rozcestník's. */
    public function testNastenkaShowsNotifikaceFirst(): void
    {
        $app = $this->createApp('blocks', [MessageRepository::class => $this->messages], fixtureEvent: true);
        $this->messages->add(event: 'blocks', programmeId: null, role: null, subcamp: null, pending: null, targetLabel: 'Všem', title: 'Pro všechny', body: 'a', signature: 'Lung', sent: 0, removed: 0, unreached: null);

        $html = (string) $this->request($app, 'GET', '/nastenka')->getBody();

        self::assertStringContainsString('<title>Nástěnka · Blocks Test Event</title>', $html);
        self::assertStringContainsString('<span class="appbar-title">Nástěnka</span>', $html);
        self::assertMatchesRegularExpression('#<a class="tab is-active" href="/blocks/nastenka"[^>]*>\s*<i class="fas fa-thumbtack" aria-hidden="true"></i>\s*<span>Nástěnka</span>#', $html);
        self::assertStringContainsString('<div class="infoview" data-info-root data-view="news" data-morph-keep="data-view">', $html);
        $news = self::panes($html)['news'];
        self::assertStringContainsString('<h2>Notifikace</h2>', $news);
        self::assertSame(1, preg_match('#<section class="news-day" data-key="news-\d{8}">#', $news));
        self::assertStringContainsString('Pro všechny', $news);
        self::assertStringNotContainsString('link-card', $news);
        self::assertStringNotContainsString('Časté otázky', $news);

        // blocks has no crisis contact to keep out, this event has
        $panes = self::panes((string) $this->request($this->createApp('emergency', fixtureEvent: true), 'GET', '/nastenka')->getBody());
        self::assertStringContainsString('class="emergency', $panes['links']);
        self::assertStringNotContainsString('class="emergency', $panes['news']);
    }

    public function testTheCrisisContactCallsAtOneTap(): void
    {
        $html = self::panes((string) $this->request($this->app(), 'GET', '/nastenka/rozcestnik')->getBody())['links'];

        self::assertStringContainsString('<section class="emergency info-contact" aria-labelledby="info-contact-title">', $html);
        self::assertStringContainsString('<h2 id="info-contact-title">Krizový kontakt akce</h2>', $html);
        self::assertStringContainsString('+420 704 444 015', $html);
        self::assertMatchesRegularExpression('#<a class="btn btn-primary emergency-call" href="tel:\+420704444015">\s*Zavolat#', $html);
    }

    /** In this order: whom to call, where to go, what is asked often. */
    public function testRozcestnikHoldsTheContactTheLinksAndTheFaq(): void
    {
        $html = (string) $this->request($this->app(), 'GET', '/nastenka/rozcestnik')->getBody();

        self::assertStringContainsString('data-info-root data-view="links"', $html);
        self::assertStringContainsString('data-screen="/obrok27/nastenka"', $html);
        preg_match_all('#<h2[^>]*>([^<]+)</h2>#', self::panes($html)['links'], $headings);
        self::assertSame(['Krizový kontakt akce', 'Rychlé odkazy', 'Časté otázky'], $headings[1]);
    }

    /** The reader's own registration is the first card; it needs a login and the event's kissjUrl. */
    public function testAPairedReaderGetsTheirKissjRegistrationFirst(): void
    {
        $app = $this->app();
        self::assertStringNotContainsString('Moje registrace v KissJ', (string) $this->request($app, 'GET', '/nastenka/rozcestnik')->getBody());

        $this->loginAs($app, 1);
        $html = self::panes((string) $this->request($app, 'GET', '/nastenka/rozcestnik')->getBody())['links'];
        self::assertMatchesRegularExpression('#<ul class="link-list">\s*<li data-key="link-kissj">\s*<a class="link-card is-highlight" href="https://kissj.net/v2/event/obrok27" target="_blank" rel="noopener">.*?Moje registrace v KissJ.*?</li>\s*<li data-key="link-handbook">#s', $html);

        $_SESSION = [];
        $without = $this->createApp('emergency', [MessageRepository::class => $this->messages], fixtureEvent: true);
        $this->loginAs($without, 1);
        self::assertStringNotContainsString('Moje registrace v KissJ', (string) $this->request($without, 'GET', '/nastenka/rozcestnik')->getBody());
    }

    /** Native <details>, keyed by the question so a reordered list keeps the open ones open; the answer is plain text. */
    public function testTheFaqIsGroupsOfQuestions(): void
    {
        $html = self::panes((string) $this->request($this->createApp('blocks', fixtureEvent: true), 'GET', '/nastenka/rozcestnik')->getBody())['links'];

        self::assertStringContainsString('<h2>Časté otázky</h2>', $html);
        self::assertMatchesRegularExpression('#<h3>Na akci</h3>\s*<details class="faq-item" data-key="faq-Kde se platí\?" data-morph-keep="open">\s*<summary>Kde se platí\?</summary>\s*<p class="faq-answer">U stánku.\nJen hotově, &lt;b&gt;ne&lt;/b&gt; kartou: https://platby.example/</p>\s*</details>#u', $html);
        self::assertSame(2, substr_count($html, '<details class="faq-item"'));
        self::assertStringNotContainsString('<details class="faq-item" open', $html);

        $without = (string) $this->request($this->app('korbo26'), 'GET', '/nastenka/rozcestnik')->getBody();
        self::assertStringNotContainsString('Časté otázky', $without);
        self::assertStringNotContainsString('faq-', $without);
    }

    /** Two siblings under one data-key would be one to the morph: a repeated title, question or address gets its number. */
    public function testRepeatedContentHasKeysOfItsOwn(): void
    {
        $app = $this->createApp('repeated', fixtureEvent: true);
        $links = self::panes((string) $this->request($app, 'GET', '/nastenka/rozcestnik')->getBody())['links'];

        preg_match_all('#<(?:section class="faq-group"|details class="faq-item"|li) data-key="([^"]*)"#', $links, $keys);
        self::assertSame([
            'link-https://web.example/', 'link-https://web.example/-2',
            'faq-Jídlo', 'faq-Kdy?', 'faq-Kde?', 'faq-Kdy?-2',
            'faq-Jídlo-2', 'faq-Kdy?',
        ], $keys[1]);

        preg_match_all('#<p data-key="(link-[^"]*)">#', (string) $this->request($app, 'GET', '/')->getBody(), $highlights);
        self::assertSame(['link-https://web.example/', 'link-https://web.example/-2'], $highlights[1]);
    }

    /** The pill is always there, so a Rozcestník with nothing to list says so; with anything it does not. */
    public function testAnEmptyRozcestnikSaysSo(): void
    {
        $empty = self::panes((string) $this->request($this->createApp('minimal', fixtureEvent: true), 'GET', '/nastenka/rozcestnik')->getBody())['links'];
        self::assertMatchesRegularExpression('#^\s*<p class="empty">Zatím tu nic není\.</p>\s*</div>\s*$#u', $empty);

        foreach (['emergency', 'blocks'] as $slug) {
            self::assertStringNotContainsString('Zatím tu nic není.', (string) $this->request($this->createApp($slug, fixtureEvent: true), 'GET', '/nastenka/rozcestnik')->getBody(), $slug);
        }
    }

    /** No redirect: the old addresses are gone. */
    public function testInformaceIsGone(): void
    {
        self::assertSame(404, $this->request($this->app(), 'GET', '/informace')->getStatusCode());
        self::assertSame(404, $this->request($this->app(), 'GET', '/informace/zpravy')->getStatusCode());
    }

    public function testZpravyKeepsTheContactAboveTheForm(): void
    {
        $app = $this->createApp('inbox', fixtureEvent: true);
        $this->loginAs($app, 1, 'Kája');

        $html = self::panes((string) $this->request($app, 'GET', '/nastenka/zpravy')->getBody())['inbox'];

        self::assertStringContainsString('emergency-call', $html);
        self::assertLessThan((int) strpos($html, 'data-inbox-form'), (int) strpos($html, 'emergency-call'));
    }

    /** The spaces of a number written the way people write it go; the + stays. */
    public function testThePhoneNumberIsDialable(): void
    {
        $html = (string) $this->request($this->createApp('emergency', fixtureEvent: true), 'GET', '/nastenka/rozcestnik')->getBody();

        self::assertStringContainsString('href="tel:+420000000000"', $html);
        self::assertStringContainsString('<span class="emergency-number">+420 000 000 000</span>', $html);
    }

    public function testAnEventWithoutAnEmergencyFileShowsNoContact(): void
    {
        $html = (string) $this->request($this->app('miquik26'), 'GET', '/nastenka')->getBody();

        self::assertSame(200, $this->request($this->app('miquik26'), 'GET', '/nastenka')->getStatusCode());
        self::assertStringNotContainsString('class="emergency', $html);
        self::assertStringContainsString('<h2>Notifikace</h2>', $html);
    }

    public function testTheQuickLinksAreCardsWithTheHandbookFirst(): void
    {
        $html = (string) $this->request($this->app(), 'GET', '/nastenka')->getBody();

        self::assertStringContainsString('<h2>Rychlé odkazy</h2>', $html);
        self::assertMatchesRegularExpression('#<ul class="link-list">\s*<li data-key="link-handbook">\s*<a class="link-card is-highlight" href="/obrok27/handbook/download"#', $html);
        // an external link opens in a new tab and carries the outward mark, hidden from the accessibility tree
        self::assertStringContainsString('href="https://obrok.skaut.cz/" target="_blank" rel="noopener"', $html);
        self::assertStringContainsString('obrok.skaut.cz', $html);
        self::assertStringContainsString('<span class="sr-only"> (otevře se v nové záložce)</span>', $html);
        self::assertStringContainsString('class="link-card-out fas fa-external-link-alt" aria-hidden="true"', $html);
        self::assertDoesNotMatchRegularExpression('#href="[^"]*handbook[^"]*" target=#', $html);
    }

    public function testNoMessagesSaysSo(): void
    {
        $html = (string) $this->request($this->app(), 'GET', '/nastenka')->getBody();

        self::assertStringContainsString('Zatím žádné notifikace.', $html);
        self::assertStringNotContainsString('news-day', $html);
    }

    public function testMessagesAreGroupedByDayNewestFirst(): void
    {
        // first: the app sets the process's zone to Prague, which the stamps are written in
        $app = $this->app();
        $this->messages->add(event: 'obrok27', programmeId: null, role: null, subcamp: null, pending: null, targetLabel: 'Všem', title: 'Starší zpráva', body: 'a', signature: 'Lung', sent: 0, removed: 0, unreached: null, at: new \DateTimeImmutable('-2 days'));
        $this->messages->add(event: 'obrok27', programmeId: null, role: null, subcamp: null, pending: null, targetLabel: 'Všem', title: 'Novější zpráva', body: "řádek\nřádek", signature: 'Lung', sent: 0, removed: 0, unreached: null);

        $html = (string) $this->request($app, 'GET', '/nastenka')->getBody();

        self::assertSame(2, preg_match_all('#<section class="news-day" data-key="news-(\d{8})">\s*<h3>[^<]+</h3>#', $html, $days));
        self::assertSame(
            [(new \DateTimeImmutable())->format('Ymd'), (new \DateTimeImmutable('-2 days'))->format('Ymd')],
            $days[1],
        );
        self::assertLessThan(strpos($html, 'Starší zpráva'), strpos($html, 'Novější zpráva'));
        self::assertMatchesRegularExpression('#<div class="news" data-key="message-\d+">#', $html);
        // the server's relative time, and the instant www/js/ui/reltime.js redraws it from
        self::assertMatchesRegularExpression('#<small class="news-when" data-sent-at="\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d\+0[12]:00">právě teď</small>#', $html);
        // the full body, its line breaks kept for the CSS
        self::assertStringContainsString("<p class=\"news-body\">řádek\nřádek</p>", $html);
        // the signature is the log's, never the reader's
        self::assertStringNotContainsString('Lung', $html);
        self::assertStringNotContainsString('Zatím žádné notifikace.', $html);
    }

    public function testHiddenMessagesAreNotShownAndMarkupIsText(): void
    {
        $hidden = $this->messages->add(event: 'obrok27', programmeId: null, role: null, subcamp: null, pending: null, targetLabel: 'Všem', title: 'Překlep', body: 'a', signature: 'Lung', sent: 0, removed: 0, unreached: null);
        $this->messages->setHidden('obrok27', $hidden, true, 'Lung');
        $this->messages->add(event: 'obrok27', programmeId: null, role: null, subcamp: null, pending: null, targetLabel: 'Všem', title: '<b>tučně</b>', body: 'a', signature: 'Lung', sent: 0, removed: 0, unreached: null);

        $html = (string) $this->request($this->app(), 'GET', '/nastenka')->getBody();

        self::assertStringNotContainsString('Překlep', $html);
        self::assertStringContainsString('&lt;b&gt;tučně&lt;/b&gt;', $html);
    }

    public function testAProgrammeMessageIsOnlyForItsRegisteredParticipants(): void
    {
        $this->messages->add(event: 'obrok27', programmeId: $this->registeredId('obrok27'), role: null, subcamp: null, pending: null, targetLabel: 'Program', title: 'Jen pro přihlášené', body: 'a', signature: 'Lung', sent: 0, removed: 0, unreached: 0);
        $this->messages->add(event: 'obrok27', programmeId: 999999, role: null, subcamp: null, pending: null, targetLabel: 'Cizí', title: 'Cizí program', body: 'a', signature: 'Lung', sent: 0, removed: 0, unreached: 0);
        $app = $this->app();

        self::assertStringNotContainsString('Jen pro přihlášené', (string) $this->request($app, 'GET', '/nastenka')->getBody());

        $this->pair($app);
        $html = (string) $this->request($app, 'GET', '/nastenka')->getBody();
        self::assertStringContainsString('Jen pro přihlášené', $html);
        self::assertStringNotContainsString('Cizí program', $html);
    }

    /**
     * The roles fixture event: participants 1 and 2 hold `ist`, participant 3 `tl`. A role
     * message is for a paired reader of that role only, under a `Pro:` line.
     */
    public function testARoleMessageIsShownOnlyToThatRole(): void
    {
        // the app first: it sets the process's zone to Prague, which the stamps are written in
        $ist = $this->createApp('roles', [MessageRepository::class => $this->messages], fixtureEvent: true);
        $this->messages->add(event: 'roles', programmeId: null, role: 'ist', subcamp: null, pending: null, targetLabel: 'IST', title: 'Jen IST', body: 'a', signature: 'Lung', sent: 0, removed: 0, unreached: 0);
        $this->messages->add(event: 'roles', programmeId: null, role: null, subcamp: null, pending: null, targetLabel: 'Všem', title: 'Pro všechny', body: 'b', signature: 'Lung', sent: 0, removed: 0, unreached: null);

        $this->loginAs($ist, 1);
        $html = (string) $this->request($ist, 'GET', '/nastenka')->getBody();
        self::assertMatchesRegularExpression('#<p><strong>Jen IST</strong> <small[^>]*>[^<]*</small></p>\s*<p class="news-programme">Pro: IST</p>#u', $html);
        self::assertStringContainsString('Pro všechny', $html);
        self::assertSame(1, substr_count($html, 'class="news-programme"'), 'the message for everyone has no Pro: line');

        foreach (['tl' => 3, 'logged out' => null] as $reader => $participant) {
            $_SESSION = [];
            $app = $this->createApp('roles', [MessageRepository::class => $this->messages], fixtureEvent: true);
            if ($participant !== null) {
                $this->loginAs($app, $participant);
            }
            $html = (string) $this->request($app, 'GET', '/nastenka')->getBody();
            self::assertStringContainsString('Pro všechny', $html, $reader);
            self::assertStringNotContainsString('Jen IST', $html, $reader);
            self::assertStringNotContainsString('Pro: ', $html, $reader);
        }
    }

    /**
     * The roles fixture event: participant 1 is in `orange`, 2 in `green`, 4 is `ot` in no
     * subcamp. A subcamp message is for a paired reader of that subcamp only, under
     * `Pro: <name> subcamp`; `ot` sees every programme but not another subcamp's message.
     */
    public function testASubcampMessageIsShownOnlyToThatSubcamp(): void
    {
        // the app first: it sets the process's zone to Prague, which the stamps are written in
        $orange = $this->createApp('roles', [MessageRepository::class => $this->messages], fixtureEvent: true);
        $this->messages->add(event: 'roles', programmeId: null, role: null, subcamp: 'orange', pending: null, targetLabel: 'Oranžový subcamp', title: 'Jen oranžoví', body: 'a', signature: 'Lung', sent: 0, removed: 0, unreached: 0);
        $this->messages->add(event: 'roles', programmeId: null, role: null, subcamp: null, pending: null, targetLabel: 'Všem', title: 'Pro všechny', body: 'b', signature: 'Lung', sent: 0, removed: 0, unreached: null);

        $this->loginAs($orange, 1);
        $html = (string) $this->request($orange, 'GET', '/nastenka')->getBody();
        self::assertMatchesRegularExpression('#<p><strong>Jen oranžoví</strong> <small[^>]*>[^<]*</small></p>\s*<p class="news-programme">Pro: Oranžový subcamp</p>#u', $html);
        self::assertStringContainsString('Pro všechny', $html);
        self::assertSame(1, substr_count($html, 'class="news-programme"'), 'the message for everyone has no Pro: line');

        foreach (['green' => 2, 'ot' => 4, 'logged out' => null] as $reader => $participant) {
            $_SESSION = [];
            $app = $this->createApp('roles', [MessageRepository::class => $this->messages], fixtureEvent: true);
            if ($participant !== null) {
                $this->loginAs($app, $participant);
            }
            $html = (string) $this->request($app, 'GET', '/nastenka')->getBody();
            self::assertStringContainsString('Pro všechny', $html, $reader);
            self::assertStringNotContainsString('Jen oranžoví', $html, $reader);
            self::assertStringNotContainsString('Pro: ', $html, $reader);
        }
    }

    private const string WINDOW_OPEN = '2027-04-01T12:00:00+02:00';

    /**
     * The `blocks` fixture event with one reminder of each kind, one for a deal nobody has, and
     * a message for everyone, as $participant reads Nástěnka; the titles in the page's order.
     *
     * @return list<string>
     */
    private function reminderTitles(?int $participant, string $at = self::WINDOW_OPEN, ?ProgramProviderInterface $provider = null): array
    {
        $_SESSION = [];
        // the app first: it sets the process's zone to Prague, which the stamps are written in
        $app = $this->createApp('blocks', [
            MessageRepository::class => $this->messages,
            ClockInterface::class => new FixedClock(new \DateTimeImmutable($at)),
        ] + ($provider === null ? [] : [ProgramProviderInterface::class => $provider]), fixtureEvent: true);
        if ($this->messages->count('blocks') === 0) {
            foreach (['Pro všechny' => null, 'Vyber si programy' => 'programmes', 'Dodělej kurz' => 'deal:sfh', 'Neznámý kurz' => 'deal:nope'] as $title => $pending) {
                $this->messages->add(event: 'blocks', programmeId: null, role: null, subcamp: null, pending: $pending, targetLabel: 'Komu', title: $title, body: 'a', signature: 'Lung', sent: 0, removed: 0, unreached: null);
            }
        }
        if ($participant !== null) {
            $this->loginAs($app, $participant);
        }
        $response = $this->request($app, 'GET', '/nastenka');
        self::assertSame(200, $response->getStatusCode());
        $html = (string) $response->getBody();
        self::assertStringNotContainsString('Pro: ', $html);
        self::assertStringNotContainsString('news-programme', $html);
        preg_match_all('#<div class="news"[^>]*>\s*<p><strong>([^<]+)</strong>#u', $html, $m);

        return $m[1];
    }

    /** Participant 1 has blocks to pick and owes the deal, 2 has not paid and has it done, 3 has every block. */
    public function testAReminderIsListedOnlyWhileItHolds(): void
    {
        self::assertSame(['Dodělej kurz', 'Vyber si programy', 'Pro všechny'], $this->reminderTitles(1));
        self::assertSame(['Pro všechny'], $this->reminderTitles(2));
        self::assertSame(['Pro všechny'], $this->reminderTitles(3));
        self::assertSame(['Pro všechny'], $this->reminderTitles(null));
    }

    /**
     * In the fixture every block has started before the window ends, so here it ends earlier,
     * with blocks still ahead: the reminder sent while it was open is no longer listed after it.
     */
    public function testTheProgrammesReminderEndsWithTheWindow(): void
    {
        $provider = new class (new LocalProgramProvider(dirname(__DIR__) . '/fixtures/events/blocks/fixtures', $this->stubState)) extends DelegatingProvider {
            public function getRegistrationWindow(): \App\Program\RegistrationWindow
            {
                return new \App\Program\RegistrationWindow(new \DateTimeImmutable('2027-03-15T18:00:00+01:00'), new \DateTimeImmutable('2027-05-01T00:00:00+02:00'));
            }
        };

        self::assertSame(['Dodělej kurz', 'Vyber si programy', 'Pro všechny'], $this->reminderTitles(1, '2027-03-01T12:00:00+01:00', $provider));
        self::assertSame(['Dodělej kurz', 'Vyber si programy', 'Pro všechny'], $this->reminderTitles(1, '2027-04-30T23:59:59+02:00', $provider));
        self::assertSame(['Dodělej kurz', 'Pro všechny'], $this->reminderTitles(1, '2027-05-01T00:00:00+02:00', $provider));
    }

    /** @return iterable<string, array{string}> */
    public static function listReads(): iterable
    {
        yield 'the programmes' => ['getPrograms'];
        yield 'the sections' => ['getSections'];
        yield 'the window' => ['getRegistrationWindow'];
    }

    /** A reminder that cannot be known to hold is not listed; the deal's hangs on the participant alone. */
    #[\PHPUnit\Framework\Attributes\DataProvider('listReads')]
    public function testAFailedReadHidesOnlyTheProgrammesReminder(string $read): void
    {
        $provider = new class (new LocalProgramProvider(dirname(__DIR__) . '/fixtures/events/blocks/fixtures', $this->stubState), $read) extends DelegatingProvider {
            public function __construct(ProgramProviderInterface $inner, private readonly string $read)
            {
                parent::__construct($inner);
            }

            public function getPrograms(): array
            {
                return $this->read === __FUNCTION__ ? throw new \App\Program\ProgramUnavailableException('down') : parent::getPrograms();
            }

            public function getSections(): array
            {
                return $this->read === __FUNCTION__ ? throw new \App\Program\ProgramDataException('nonsense') : parent::getSections();
            }

            public function getRegistrationWindow(): \App\Program\RegistrationWindow
            {
                return $this->read === __FUNCTION__ ? throw new \App\Program\ProgramUnavailableException('down') : parent::getRegistrationWindow();
            }
        };

        self::assertSame(['Dodělej kurz', 'Pro všechny'], $this->reminderTitles(1, provider: $provider));
    }

    /** With the participant not read nothing is known to hold. */
    public function testRemindersAreLeftOutWhenTheParticipantReadFails(): void
    {
        $provider = $this->failingAfterPairing('blocks', fixtureEvent: true);
        $provider->failure = new \App\Program\ProgramUnavailableException('kissj is down');

        self::assertSame(['Pro všechny'], $this->reminderTitles(1, provider: $provider));
    }

    /** kissj's 401 on the participant read: logged out, the message is everybody's view again, and Profil says why. */
    public function testAnExpiredSessionLogsOutAndProfilSaysWhy(): void
    {
        $this->messages->add(event: 'korbo26', programmeId: $this->registeredId('korbo26'), role: null, subcamp: null, pending: null, targetLabel: 'Program', title: 'Jen pro přihlášené', body: 'a', signature: 'Lung', sent: 0, removed: 0, unreached: 0);
        $provider = $this->failingAfterPairing('korbo26');
        $app = $this->app('korbo26', [ProgramProviderInterface::class => $provider]);
        $this->pair($app);
        $provider->failure = new \App\Program\SessionExpiredException();

        $html = (string) $this->request($app, 'GET', '/nastenka')->getBody();
        self::assertStringNotContainsString('Jen pro přihlášené', $html);
        self::assertStringNotContainsString('tab-avatar', $html);
        self::assertStringContainsString('Propojení s KissJ už neplatí, přihlas se znovu.', (string) $this->request($app, 'GET', '/profil')->getBody());
    }

    /** An outage logs nobody out: the programme messages are simply left out. */
    public function testAnOutageKeepsTheReaderLoggedIn(): void
    {
        $this->messages->add(event: 'korbo26', programmeId: $this->registeredId('korbo26'), role: null, subcamp: null, pending: null, targetLabel: 'Program', title: 'Jen pro přihlášené', body: 'a', signature: 'Lung', sent: 0, removed: 0, unreached: 0);
        $this->messages->add(event: 'korbo26', programmeId: null, role: null, subcamp: null, pending: null, targetLabel: 'Všem', title: 'Pro všechny', body: 'a', signature: 'Lung', sent: 0, removed: 0, unreached: null);
        $provider = $this->failingAfterPairing('korbo26');
        $app = $this->app('korbo26', [ProgramProviderInterface::class => $provider]);
        $this->pair($app);
        $provider->failure = new \App\Program\ProgramUnavailableException('kissj is down');

        $response = $this->request($app, 'GET', '/nastenka');
        $html = (string) $response->getBody();
        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('Pro všechny', $html);
        self::assertStringNotContainsString('Jen pro přihlášené', $html);
        self::assertStringContainsString('tab-avatar', $html);
        self::assertStringNotContainsString('Propojení s KissJ už neplatí', (string) $this->request($app, 'GET', '/profil')->getBody());
    }

    /** @return iterable<string, array{\Throwable}> */
    public static function participantReadFailures(): iterable
    {
        yield 'an outage' => [new \App\Program\ProgramUnavailableException('kissj is down')];
        yield 'an expired session' => [new \App\Program\SessionExpiredException()];
    }

    /**
     * Fail closed: a role message needs the reader's role, which comes with the participant
     * read. When that read fails, an outage or kissj's 401, Nástěnka and Domů leave the role
     * message out and keep the message for everyone.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('participantReadFailures')]
    public function testARoleMessageIsLeftOutWhenTheParticipantReadFails(\Throwable $failure): void
    {
        $provider = $this->failingAfterPairing('roles', fixtureEvent: true);
        // the app first: it sets the process's zone to Prague, which the stamps are written in
        $app = $this->createApp('roles', [MessageRepository::class => $this->messages, ProgramProviderInterface::class => $provider], fixtureEvent: true);
        $this->messages->add(event: 'roles', programmeId: null, role: 'ist', subcamp: null, pending: null, targetLabel: 'IST', title: 'Jen IST', body: 'a', signature: 'Lung', sent: 0, removed: 0, unreached: 0);
        $this->messages->add(event: 'roles', programmeId: null, role: null, subcamp: null, pending: null, targetLabel: 'Všem', title: 'Pro všechny', body: 'b', signature: 'Lung', sent: 0, removed: 0, unreached: null);
        $this->loginAs($app, 1);
        self::assertStringContainsString('Jen IST', (string) $this->request($app, 'GET', '/nastenka')->getBody(), 'participant 1 holds ist');

        $provider->failure = $failure;

        foreach (['/nastenka', '/'] as $path) {
            $response = $this->request($app, 'GET', $path);
            self::assertSame(200, $response->getStatusCode(), $path);
            $html = (string) $response->getBody();
            self::assertStringContainsString('Pro všechny', $html, $path);
            self::assertStringNotContainsString('Jen IST', $html, $path);
            self::assertStringNotContainsString('Pro: IST', $html, $path);
        }
    }

    /** The toast markup of a page, or null when it carries none. */
    private static function toast(string $html): ?string
    {
        return preg_match('#<div class="toast" role="status" data-toast data-key="toast">.*?</div>#s', $html, $m) === 1 ? $m[0] : null;
    }

    /** Leaves a toast in the test's session, as a write does before its redirect. */
    private static function leaveToast(\Slim\App $app): void
    {
        $toasts = $app->getContainer()?->get(Toasts::class);
        self::assertInstanceOf(Toasts::class, $toasts);
        $toasts->put('Uloženo', 'Druhý řádek');
    }

    /**
     * The loader's warm-up (X-Screen) and the worker's fill (X-Worker-Fill) read Nástěnka
     * too, the worker because it is in the precache; neither is the reader looking, so the
     * toast waits for the next full page.
     */
    public function testAFragmentOrTheWorkersFillLeavesTheToastForTheNextFullPage(): void
    {
        $app = $this->app();
        self::leaveToast($app);

        foreach (['X-Screen', Toasts::WORKER_FILL_HEADER] as $header) {
            $response = $this->request($app, 'GET', '/nastenka', null, [$header => '1']);
            self::assertSame(200, $response->getStatusCode(), $header);
            self::assertNull(self::toast((string) $response->getBody()), $header);
            self::assertSame('', $response->getHeaderLine(Toasts::HEADER), $header);
        }

        self::assertStringContainsString('<strong>Uloženo</strong><span>Druhý řádek</span>', (string) self::toast((string) $this->request($app, 'GET', '/nastenka')->getBody()));
    }

    /** Any write's toast, not only a sent message's, is said on the first full Nástěnka, once. */
    public function testAnotherWritesToastIsShownOnceOnTheFirstFullPage(): void
    {
        $app = $this->app();
        $toasts = $app->getContainer()?->get(Toasts::class);
        self::assertInstanceOf(Toasts::class, $toasts);
        $toasts->loggedIn();

        $first = $this->request($app, 'GET', '/nastenka');
        self::assertStringContainsString('<p><strong>Jsi přihlášen</strong></p>', (string) self::toast((string) $first->getBody()));
        self::assertSame('1', $first->getHeaderLine(Toasts::HEADER));

        $second = $this->request($app, 'GET', '/nastenka');
        self::assertNull(self::toast((string) $second->getBody()));
        self::assertSame('', $second->getHeaderLine(Toasts::HEADER));
    }

    /**
     * The toast is taken before the participant read: a read that finds the session gone
     * clears whatever waits in the session, and the toast the write left must still be said.
     */
    public function testAToastWaitingWhenTheSessionIsGoneIsStillShown(): void
    {
        $provider = $this->failingAfterPairing('korbo26');
        $app = $this->app('korbo26', [ProgramProviderInterface::class => $provider]);
        $this->pair($app);
        $this->request($app, 'GET', '/programy'); // the login's own toast, said
        $provider->failure = new \App\Program\SessionExpiredException();
        self::leaveToast($app);

        $response = $this->request($app, 'GET', '/nastenka');
        $html = (string) $response->getBody();

        self::assertStringContainsString('<strong>Uloženo</strong><span>Druhý řádek</span>', (string) self::toast($html));
        self::assertSame('1', $response->getHeaderLine(Toasts::HEADER));
        self::assertStringNotContainsString('tab-avatar', $html, 'the page itself renders logged out');
    }

    /** @return array<string, string> each pane's content by its view, in the page's order */
    private static function panes(string $html): array
    {
        self::assertSame(1, preg_match('#data-info-root[^>]*>(.*?)<div class="tabs-wrap"#s', $html, $root), 'the panes, then the pills');
        $parts = preg_split('#<div class="info-pane" id="info-view-(\w+)" role="tabpanel" aria-labelledby="info-tab-\1">#', $root[1], -1, PREG_SPLIT_DELIM_CAPTURE);
        self::assertIsArray($parts);
        $panes = [];
        for ($i = 1; $i < count($parts); $i += 2) {
            $panes[$parts[$i]] = $parts[$i + 1];
        }

        return $panes;
    }

    /** @return array<string, string> each pill by its view, in the page's order */
    private static function pills(string $html): array
    {
        self::assertSame(1, preg_match('#<div class="tabs[^"]*" role="tablist" aria-label="Zobrazení nástěnky">\s*<span class="tabs-indicator" aria-hidden="true"></span>(.*?)</div>#s', $html, $tabs), 'the pill');
        preg_match_all('#<a class="tabs-tab"[^>]* data-info-view="(\w+)"[^>]*>.*?</a>#s', $tabs[1], $pills);

        return array_combine($pills[1], $pills[0]);
    }

    /** One screen, an address for each view, the view it names painted. */
    public function testEveryAddressIsTheOneNastenkaScreenOnItsOwnView(): void
    {
        $app = $this->app('obrok19');

        foreach (['/nastenka' => 'news', '/nastenka/rozcestnik' => 'links', '/nastenka/zpravy' => 'inbox'] as $path => $view) {
            $response = $this->request($app, 'GET', $path);
            $html = (string) $response->getBody();

            self::assertSame(200, $response->getStatusCode(), $path);
            self::assertStringContainsString('data-screen="/obrok19/nastenka"', $html, $path);
            self::assertStringContainsString('<div class="infoview" data-info-root data-view="' . $view . '" data-morph-keep="data-view">', $html, $path);
            self::assertSame(1, substr_count($html, 'data-info-root'), $path);
            $panes = self::panes($html);
            self::assertSame(['news', 'links', 'inbox'], array_keys($panes), $path);
            self::assertStringContainsString('<h2>Notifikace</h2>', $panes['news'], $path);
            self::assertStringContainsString('<h2>Rychlé odkazy</h2>', $panes['links'], $path);
            self::assertStringContainsString('Napiš organizátorům</h2>', $panes['inbox'], $path);

            foreach (self::pills($html) as $name => $pill) {
                self::assertStringContainsString('aria-selected="' . ($name === $view ? 'true' : 'false') . '"', $pill, $path);
                self::assertSame($name === $view, str_contains($pill, 'aria-current="page"'), $path . ' ' . $name);
            }
            // the Nástěnka tab is lit on every one
            self::assertStringContainsString('class="tab is-active" href="/obrok19/nastenka"', $html, $path);
        }
    }

    /** The pills are links to the views' addresses, so a reader without JavaScript switches views too. */
    public function testThePillHasItsViews(): void
    {
        $views = [
            'news' => ['', 'fa-bell', 'Notifikace'],
            'links' => ['/rozcestnik', 'fa-map-signs', 'Rozcestník'],
            'inbox' => ['/zpravy', 'fa-envelope', 'Zprávy'],
        ];
        foreach (['obrok19' => 3, 'korbo26' => 2] as $slug => $count) {
            $pills = self::pills((string) $this->request($this->app($slug), 'GET', '/nastenka')->getBody());

            self::assertSame(array_slice(array_keys($views), 0, $count), array_keys($pills), $slug);
            foreach ($pills as $view => $pill) {
                [$path, $icon, $label] = $views[$view];
                self::assertStringStartsWith('<a class="tabs-tab" role="tab" id="info-tab-' . $view . '" href="/' . $slug . '/nastenka' . $path . '" aria-controls="info-view-' . $view . '"', $pill);
                self::assertStringContainsString('data-morph-keep="aria-selected aria-current"', $pill);
                self::assertStringContainsString('<i class="fas ' . $icon . '" aria-hidden="true"></i> <span class="tabs-label">' . $label . '</span>', $pill);
                self::assertStringNotContainsString('tabindex', $pill, 'the roving tabindex is the script\'s');
            }
        }
    }

    /**
     * /nastenka itself carries the paired reader's form in its Zprávy pane: the script's
     * in-place switch shows that pane without a fetch, and offline /nastenka/zpravy opens
     * from the worker's copy of either address.
     */
    public function testTheNastenkaAddressCarriesTheFormOfAPairedReader(): void
    {
        // participant 1 is the one obrok19's fixture knows, so the screen's read keeps them logged in
        $app = $this->app('obrok19');
        $this->loginAs($app, 1, 'Kája');

        $html = (string) $this->request($app, 'GET', '/nastenka')->getBody();

        self::assertStringContainsString('data-view="news"', $html);
        $inbox = self::panes($html)['inbox'];
        self::assertMatchesRegularExpression('#<form method="post" action="/obrok19/nastenka/zpravy" class="stacked-form inbox-form" data-write data-inbox-form>#', $inbox);
        self::assertStringContainsString('Píšeš jako Kája.', $inbox);
    }

    public function testTheNastenkaTabDeclaresItsOtherAddresses(): void
    {
        $html = (string) $this->request($this->app('obrok19'), 'GET', '/programy')->getBody();

        self::assertMatchesRegularExpression('#<a class="tab" href="/obrok19/nastenka" data-screen-aliases="/obrok19/nastenka/rozcestnik /obrok19/nastenka/zpravy">#', $html);
    }

    /** The pill is the only way to the form: the card that used to lead there is gone. */
    public function testThereIsNoCardToTheForm(): void
    {
        $inbox = $this->createApp('inbox', [MessageRepository::class => $this->messages], fixtureEvent: true);
        foreach ([[$this->app('obrok19'), '/nastenka'], [$this->app('obrok19'), '/nastenka/zpravy'], [$inbox, '/nastenka']] as [$app, $path]) {
            $html = (string) $this->request($app, 'GET', $path)->getBody();

            self::assertStringNotContainsString('info-inbox', $html, $path);
            self::assertStringNotContainsString('inbox-card', $html, $path);
            self::assertStringNotContainsString('Dotaz, problém nebo nápad.', $html, $path);
        }
    }

    /**
     * An event without Program reads no programme list for Nástěnka: its notifications for
     * the reader's programmes go by the registered ones, which the participant read brings.
     */
    public function testWithoutProgramsTheListIsNotRead(): void
    {
        $provider = new class (new LocalProgramProvider(dirname(__DIR__, 2) . '/events/korbo26/fixtures', $this->stubState)) extends DelegatingProvider {
            public function getPrograms(): array
            {
                throw new LogicException('the programme list was read without the programs feature');
            }
        };
        $app = $this->createApp('emergency', [MessageRepository::class => $this->messages, ProgramProviderInterface::class => $provider], fixtureEvent: true);
        $this->messages->add(event: 'emergency', programmeId: 5, role: null, subcamp: null, pending: null, targetLabel: 'Program', title: 'Speed dating posunut', body: 'a', signature: 'Lung', sent: 0, removed: 0, unreached: 0);
        $this->loginAs($app, 1);

        $response = $this->request($app, 'GET', '/nastenka');
        self::assertSame(200, $response->getStatusCode());
        $html = (string) $response->getBody();
        self::assertStringContainsString('Speed dating posunut', $html);
        self::assertStringContainsString('Speed dating (i pro zadané :D)', $html);
    }

    /** An event without the inbox has the two views and no address for the third. */
    public function testAnEventWithoutInboxHasNoZpravyView(): void
    {
        $app = $this->createApp('emergency', [MessageRepository::class => $this->messages], fixtureEvent: true);
        $html = (string) $this->request($app, 'GET', '/nastenka')->getBody();

        self::assertSame(['news', 'links'], array_keys(self::panes($html)));
        self::assertStringContainsString('Krizový kontakt akce', self::panes($html)['links']);
        self::assertStringContainsString('data-screen-aliases="/emergency/nastenka/rozcestnik"', $html);
        self::assertSame(404, $this->request($app, 'GET', '/nastenka/zpravy')->getStatusCode());
        self::assertSame(404, $this->request($app, 'GET', '/zpravy')->getStatusCode());
    }

    /** The view switcher docks at the foot of the column, so the toast stays above both panes. */
    public function testTheToastSitsAboveBothViews(): void
    {
        $app = $this->app('obrok19');
        self::leaveToast($app);

        $html = (string) $this->request($app, 'GET', '/nastenka/zpravy')->getBody();

        self::assertNotNull(self::toast($html));
        self::assertLessThan((int) strpos($html, 'data-info-root'), (int) strpos($html, 'data-toast'));
    }

    public function testNovinkyAndOdkazyAreGone(): void
    {
        $app = $this->app();

        self::assertSame(404, $this->request($app, 'GET', '/novinky')->getStatusCode());
        self::assertSame(404, $this->request($app, 'GET', '/odkazy')->getStatusCode());
    }

    public function testTheTabBarHasFiveTabs(): void
    {
        $html = (string) $this->request($this->app(), 'GET', '/nastenka')->getBody();

        preg_match('#<nav class="tabbar"[^>]*>(.*?)</nav>#s', $html, $nav);
        preg_match_all('#<a class="tab[^"]*" href="([^"]+)"[^>]*>.*?<span>([^<]+)</span>#s', $nav[1], $tabs);
        self::assertSame(['/obrok27/', '/obrok27/programy', '/obrok27/mapa', '/obrok27/nastenka', '/obrok27/profil'], $tabs[1]);
        self::assertSame(['Program', 'Místa', 'Nástěnka', 'Profil'], array_slice($tabs[2], 1));
        self::assertStringContainsString('class="tab is-active" href="/obrok27/nastenka" data-screen-aliases="/obrok27/nastenka/rozcestnik /obrok27/nastenka/zpravy" aria-current="page"', $html);
        self::assertStringContainsString('<i class="fas fa-thumbtack" aria-hidden="true"></i>', $nav[1]);
        // logged out, the Profil tab holds the person icon
        self::assertMatchesRegularExpression('#<a class="tab tab-profile" href="/obrok27/profil">\s*<i class="fas fa-user-circle" aria-hidden="true"></i>#', $nav[1]);
    }

    /** The Zprávy view is an address of Nástěnka, kept under its copy, not a document of its own. */
    public function testThePrecacheNamesTheFourScreensProfilAndOffline(): void
    {
        $list = json_decode((string) $this->request($this->app(), 'GET', '/precache.json')->getBody(), true);

        self::assertSame(
            ['/obrok27/', '/obrok27/programy', '/obrok27/mapa', '/obrok27/nastenka', '/obrok27/profil', '/obrok27/offline'],
            $list['documents'],
        );
        self::assertSame('/obrok27/nastenka', $list['aliases']['/obrok27/nastenka/zpravy']);
    }
}
