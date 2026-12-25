<?php

declare(strict_types=1);

namespace Tests\Functional;

use App\Module\Programs\RegistrationWriter;
use App\Module\Programs\SheetBuilder;
use App\Module\Programs\View\Sheet;
use App\Module\Programs\View\SheetFooter;
use App\Program\Occupancy;
use App\Program\Participant;
use App\Program\ProgramProviderInterface;
use App\Program\RegistrationRefusedException;
use App\Program\RegistrationWindow;
use App\Program\SessionExpiredException;
use App\Program\LocalProgramProvider;
use App\Program\Programme;
use App\Program\ProgramUnavailableException;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Clock\ClockInterface;
use Psr\Http\Message\ResponseInterface;
use RuntimeException;
use Slim\App;
use Tests\FixedClock;

/**
 * Registration from the programme's sheet: a form POST that calls the provider, leaves a
 * toast in the session and redirects to the programme's deep link, where the next full
 * Program document says what happened. The `blocks` fixture event's participant 1 is
 * registered for 10; 1 is preregistered, and as in kissj in nobody's list; the clock stands
 * in its window and before the event, because nobody registers for a programme that has started.
 */
final class ProgramRegistrationTest extends AppTestCase
{
    /** Improliga, čt 20. 5. 16:00–18:00 on Louka, section 3 (Semináře): not the participant's. */
    private const int FREE = 22;

    /** One of the participant's own, not preregistered. */
    private const int MINE = 10;

    private const int PREREGISTERED = 1;

    /** Koupání, all day in the plain section: open, anyone can come. */
    private const int ANYBODYS = 30;

    private const string NO_ENROLMENT = '<p class="sheet-line" data-key="open">Bez zápisu, stačí přijít.</p>';

    private const string FIXTURES = __DIR__ . '/../fixtures/events/blocks/fixtures';

    private const string OPEN = '2027-04-01T12:00:00+02:00';

    /**
     * The `blocks` event on the local source, with any of its calls replaced: `$write` runs instead of
     * register and unregister, `$window` instead of the window read and `$participant`
     * instead of the participant read.
     */
    private function event(?\Closure $write = null, ?\Closure $window = null, ?\Closure $participant = null): App
    {
        $clock = new FixedClock(new \DateTimeImmutable(self::OPEN));
        if ($write === null && $window === null && $participant === null) {
            return $this->createApp('blocks', [ClockInterface::class => $clock], fixtureEvent: true);
        }
        $inner = new LocalProgramProvider(self::FIXTURES, $this->stubState, $clock);
        $provider = new class ($inner, $write, $window, $participant) extends DelegatingProvider {
            public function __construct(
                ProgramProviderInterface $inner,
                private readonly ?\Closure $write,
                private readonly ?\Closure $window,
                private readonly ?\Closure $participant,
            ) {
                parent::__construct($inner);
            }

            public function register(string $sessionToken, int $programmeId): void
            {
                $this->write === null ? parent::register($sessionToken, $programmeId) : ($this->write)();
            }

            public function unregister(string $sessionToken, int $programmeId): void
            {
                $this->write === null ? parent::unregister($sessionToken, $programmeId) : ($this->write)();
            }

            public function getRegistrationWindow(): RegistrationWindow
            {
                return $this->window === null ? parent::getRegistrationWindow() : ($this->window)();
            }

            public function getParticipant(string $sessionToken): Participant
            {
                return $this->participant === null ? parent::getParticipant($sessionToken) : ($this->participant)();
            }
        };

        return $this->createApp('blocks', [ProgramProviderInterface::class => $provider, ClockInterface::class => $clock], fixtureEvent: true);
    }

    private function html(App $app, string $path = '/programy', array $headers = []): string
    {
        return (string) $this->request($app, 'GET', $path, null, $headers)->getBody();
    }

    /** The toast markup of a page, or null when it carries none. */
    private static function toast(string $html): ?string
    {
        return preg_match('#<div class="toast" role="status" data-toast data-key="toast">.*?</div>#s', $html, $m) === 1 ? $m[0] : null;
    }

    /**
     * The sheet footer's content of one programme, exactly as rendered: not trimmed, because
     * whitespace in an empty footer is what would stop `.sheet-footer:empty` hiding it.
     */
    private static function sheet(string $html, int $id): string
    {
        self::assertSame(1, preg_match('#<div class="sheet-body" id="section-\d+-program-' . $id . '" data-key="' . $id . '" data-pg-detail="' . $id . '".*?<div class="sheet-footer">(.*?)</div>#s', $html, $m), "no footer for {$id}");

        return $m[1];
    }

    private static function cardClasses(string $html, int $id): string
    {
        self::assertSame(1, preg_match('#<a class="(tl-card[^"]*)" href="[^"]*" data-key="' . $id . '"#', $html, $m));

        return $m[1];
    }

    private function programmeName(int $id): string
    {
        foreach (json_decode((string) file_get_contents(self::FIXTURES . '/programs.json'), true) as $programme) {
            if ($programme['id'] === $id) {
                return $programme['name'];
            }
        }
        self::fail("no programme {$id}");
    }

    private function programme(int $id): Programme
    {
        return array_find(
            (new LocalProgramProvider(self::FIXTURES, $this->stubState))->getPrograms(),
            static fn(Programme $programme): bool => $programme->id === $id,
        ) ?? throw new \LogicException("no programme {$id}");
    }

    /** @param array<string, string> $body */
    private function post(App $app, int $id, string $action = 'prihlasit', array $headers = [], array $body = []): ResponseInterface
    {
        return $this->request($app, 'POST', '/programy/' . $id . '/' . $action, $body, $headers);
    }

    public function testARegistrationRedirectsToTheDeepLinkAndSaysSoOnce(): void
    {
        $app = $this->event();
        $this->pair($app);

        $response = $this->post($app, self::FREE);
        self::assertSame(302, $response->getStatusCode());
        self::assertSame('/blocks/programy/harmonogram#section-3-program-22', $response->getHeaderLine('Location'));

        $page = $this->request($app, 'GET', '/programy/harmonogram');
        $html = (string) $page->getBody();
        $toast = self::toast($html);
        self::assertSame(
            '<div class="toast" role="status" data-toast data-key="toast"><p><strong>Zapsáno: Improliga</strong><span>Čt 20. 5. · 16:00–18:00 · Louka</span></p><button type="button" class="toast-close" data-toast-close aria-label="Zavřít">✕</button></div>',
            $toast,
        );
        // the section is the sheet's business, not the toast's
        self::assertStringNotContainsString('Semináře', (string) $toast);
        // the worker keeps no copy of a page that carries a toast
        self::assertSame('1', $page->getHeaderLine('X-Toast'));
        self::assertStringContainsString('is-registered', self::cardClasses($html, self::FREE));
        // the toast is the first child of the Program root, before the strips
        self::assertMatchesRegularExpression('#data-view="timeline" data-step="next"[^>]*>\s*<div class="toast"#', $html);

        $again = $this->request($app, 'GET', '/programy/harmonogram');
        self::assertNull(self::toast((string) $again->getBody()));
        self::assertSame('', $again->getHeaderLine('X-Toast'));
    }

    /** @return array<string, array{string, string}> */
    public static function writeViews(): array
    {
        return [
            'Seznam' => ['overview', '/programy/seznam'],
            'Harmonogram' => ['timeline', '/programy/harmonogram'],
            'Výběr' => ['choice', '/programy/vyber'],
            'Moje' => ['list', '/programy/moje'],
        ];
    }

    /** The `pohled` field names the view the write was sent from, and the redirect lands on its address. */
    #[DataProvider('writeViews')]
    public function testAWriteLandsOnItsViewsPath(string $view, string $path): void
    {
        $app = $this->event();
        $this->pair($app);

        $register = $this->post($app, self::FREE, body: ['pohled' => $view]);
        self::assertSame(302, $register->getStatusCode());
        self::assertSame('/blocks' . $path . '#section-3-program-22', $register->getHeaderLine('Location'));

        $unregister = $this->post($app, self::MINE, 'odhlasit', body: ['pohled' => $view]);
        self::assertSame('/blocks' . $path . '#section-2-program-10', $unregister->getHeaderLine('Location'));
    }

    /** A view that is none, or no field (a page cached before it existed), lands on Harmonogram. */
    public function testAWriteWithoutAViewLandsOnHarmonogram(): void
    {
        $app = $this->event();
        $this->pair($app);

        foreach ([['pohled' => 'nonsense'], []] as $body) {
            self::assertSame(
                '/blocks/programy/harmonogram#section-3-program-22',
                $this->post($app, self::FREE, body: $body)->getHeaderLine('Location'),
            );
        }
    }

    /**
     * shell/write.js sends the form with `X-Write: 1`: the answer names the programme's
     * address and whether the provider took the write (`ok`), and the script refreshes the
     * screens in place; the toast waits in the session as after a redirect.
     */
    public function testAScriptedWriteGetsItsNextAsJson(): void
    {
        $app = $this->event();
        $this->pair($app);

        $response = $this->post($app, self::FREE, headers: ['X-Write' => '1'], body: ['pohled' => 'list']);
        self::assertSame(200, $response->getStatusCode());
        self::assertSame('application/json', $response->getHeaderLine('Content-Type'));
        self::assertSame('no-store', $response->getHeaderLine('Cache-Control'));
        self::assertSame('', $response->getHeaderLine('Location'));
        self::assertSame('{"next":"/blocks/programy/moje#section-3-program-22","ok":true}', (string) $response->getBody());

        self::assertStringContainsString('Zapsáno: ', (string) self::toast($this->html($app, '/programy/moje')));
    }

    /** A refusal and an outage are answered `"ok": false`: the button stays as it was. */
    public function testARefusedScriptedWriteAnswersNotOk(): void
    {
        foreach ([
            'refusal' => new RegistrationRefusedException('full'),
            'outage' => new ProgramUnavailableException('kissj is down'),
        ] as $case => $failure) {
            $app = $this->event(static fn() => throw $failure);
            $this->loginAs($app);

            $response = $this->post($app, self::FREE, headers: ['X-Write' => '1']);
            self::assertSame(200, $response->getStatusCode(), $case);
            self::assertSame('{"next":"/blocks/programy/harmonogram#section-3-program-22","ok":false}', (string) $response->getBody(), $case);
        }
        $unregister = $this->post($this->event(static fn() => throw new RegistrationRefusedException('closed')), self::MINE, 'odhlasit', ['X-Write' => '1']);
        self::assertSame('{"next":"/blocks/programy/harmonogram#section-2-program-10","ok":false}', (string) $unregister->getBody());
        $plain = $this->post($this->event(static fn() => throw new RegistrationRefusedException('full')), self::FREE);
        self::assertSame(302, $plain->getStatusCode());
        self::assertSame('', (string) $plain->getBody());
    }

    /**
     * A session kissj no longer knows logs the reader out, which changes the tab bar and the
     * identity: the answer carries no `ok`, so the script lands on `next` with a full load.
     */
    public function testAScriptedWriteOnAGoneSessionCarriesNoOk(): void
    {
        $app = $this->event(static fn() => throw new SessionExpiredException());
        $this->pair($app);

        $response = $this->post($app, self::FREE, headers: ['X-Write' => '1']);
        self::assertSame('{"next":"/blocks/programy/harmonogram#section-3-program-22"}', (string) $response->getBody());
    }

    /**
     * The loader's refresh after an in-place write (`X-Write-Landing: 1`) is the landing: that
     * fragment takes the toast, marked so the worker does not store it. A plain fragment
     * still leaves it.
     */
    public function testTheLandingFragmentTakesTheToast(): void
    {
        $app = $this->event();
        $this->pair($app);
        $this->post($app, self::FREE, headers: ['X-Write' => '1']);

        self::assertNull(self::toast($this->html($app, '/programy', ['X-Screen' => '1'])));
        $landing = $this->request($app, 'GET', '/programy', null, ['X-Screen' => '1', 'X-Write-Landing' => '1']);
        $html = (string) $landing->getBody();
        self::assertStringContainsString('Zapsáno: Improliga', (string) self::toast($html));
        self::assertSame('1', $landing->getHeaderLine('X-Toast'));
        self::assertStringNotContainsString('<html', $html);
        self::assertNull(self::toast($this->html($app)));
    }

    /** Without the header (no JavaScript, or its fallback after a failed answer) the write still redirects. */
    public function testAPlainWriteStillRedirects(): void
    {
        $app = $this->event();
        $this->pair($app);

        $response = $this->post($app, self::FREE, body: ['pohled' => 'list']);
        self::assertSame(302, $response->getStatusCode());
        self::assertSame('/blocks/programy/moje#section-3-program-22', $response->getHeaderLine('Location'));
    }

    /** Both sheet forms are shell/write.js's. */
    public function testTheSheetFormsCarryDataWrite(): void
    {
        $app = $this->event();
        $this->pair($app);
        $html = $this->html($app);

        self::assertStringContainsString(' data-write', self::sheet($html, self::FREE));
        self::assertStringContainsString(' data-write', self::sheet($html, self::MINE));
        self::assertStringNotContainsString('data-pg-write', $html);
    }

    /**
     * The sheet holds both pairs of footer forms as a template, rendered from the same partial as the
     * footers: shell/write.js switches a footer from it, so the markup has one source.
     */
    public function testTheSheetCarriesTheFooterFormsAsATemplate(): void
    {
        $app = $this->event();
        $this->pair($app);
        $html = $this->html($app, '/programy/moje');

        self::assertSame(1, preg_match('#<template data-pg-sheet-forms data-key="sheet-forms">(.*?)</template>#s', $html, $template));
        $register = str_replace('action="/blocks/programy/' . self::FREE . '/prihlasit"', 'action=""', self::sheet($html, self::FREE));
        $unregister = str_replace('action="/blocks/programy/' . self::MINE . '/odhlasit"', 'action=""', self::sheet($html, self::MINE));
        $open = str_replace(['/blocks/programy/30/prihlasit', '/blocks/programy/30/odhlasit'], '', self::openForm('add', 'list') . self::openForm('remove', 'list'));
        self::assertSame($register . $unregister . $open, $template[1]);
        self::assertStringContainsString('data-key="register"', $register);
        self::assertStringContainsString('data-key="unregister"', $unregister);

        // logged out there is nothing to switch
        $_SESSION = [];
        self::assertStringNotContainsString('data-pg-sheet-forms', $this->html($this->event(), '/programy'));
    }

    /** The forms carry the view the server rendered, so a write without JavaScript keeps it too. */
    public function testTheFormsCarryTheRenderedView(): void
    {
        $app = $this->event();
        $this->pair($app);

        self::assertStringContainsString(
            '<input type="hidden" name="pohled" value="list">',
            self::sheet($this->html($app, '/programy/moje'), self::FREE),
        );
        self::assertStringContainsString(
            '<input type="hidden" name="pohled" value="overview">',
            self::sheet($this->html($app, '/programy/seznam'), self::MINE),
        );
    }

    /**
     * A render that fails while it reads kissj (an outage it does not expect, a request the
     * reader's 8 s deadline aborted) has shown nothing, so it must not have taken the toast:
     * the toast is taken after the reads, and the next page still says it.
     */
    public function testARenderThatFailsMidReadLeavesTheToast(): void
    {
        $app = $this->event();
        $this->pair($app);
        $this->post($app, self::FREE, headers: ['X-Write' => '1']);

        $failing = $this->event(participant: static fn() => throw new RuntimeException('the read never finished'));
        $landing = $this->request($failing, 'GET', '/programy', null, ['X-Screen' => '1', 'X-Write-Landing' => '1']);
        self::assertSame(500, $landing->getStatusCode());

        self::assertStringContainsString('Zapsáno: Improliga', (string) self::toast($this->html($app)));
    }

    public function testAFragmentBetweenTheRedirectAndTheDocumentLeavesTheToast(): void
    {
        $app = $this->event();
        $this->pair($app);
        $this->post($app, self::FREE);

        self::assertNull(self::toast($this->html($app, '/programy', ['X-Screen' => '1'])));
        self::assertNull(self::toast($this->html($app, '/programy', ['X-Worker-Fill' => '1'])));
        self::assertStringContainsString('Zapsáno: Improliga', (string) self::toast($this->html($app)));
    }

    public function testAnUnregistrationSaysTheSeatIsFree(): void
    {
        $app = $this->event();
        $this->pair($app);
        self::assertStringContainsString('is-registered', self::cardClasses($this->html($app), self::MINE));

        $response = $this->post($app, self::MINE, 'odhlasit');
        self::assertSame(302, $response->getStatusCode());
        self::assertStringEndsWith('-program-' . self::MINE, $response->getHeaderLine('Location'));

        $html = $this->html($app);
        self::assertStringContainsString('<strong>Zápis zrušen: ' . htmlspecialchars($this->programmeName(self::MINE)) . '</strong><span>Místo jsme uvolnili</span>', (string) self::toast($html));
        self::assertStringNotContainsString('is-registered', self::cardClasses($html, self::MINE));
    }

    public function testASecondRegistrationIsRefusedInCzech(): void
    {
        $app = $this->event();
        $this->pair($app);
        $this->post($app, self::FREE);
        $this->html($app);

        $this->post($app, self::FREE);
        self::assertStringContainsString('<p><strong>Tenhle program už máš.</strong></p>', (string) self::toast($this->html($app)));
    }

    public function testTheSheetFooterOffersWhatThePairedReaderCanDo(): void
    {
        $app = $this->event();
        $this->pair($app);
        $html = $this->html($app, '/programy/harmonogram');

        self::assertSame(
            '<form method="post" action="/blocks/programy/22/prihlasit" data-key="register" data-write><input type="hidden" name="pohled" value="timeline"><button class="btn btn-primary">Zapsat program</button></form>',
            self::sheet($html, self::FREE),
        );
        self::assertSame(
            '<form method="post" action="/blocks/programy/10/odhlasit" data-key="unregister" data-write><input type="hidden" name="pohled" value="timeline"><button class="btn" data-confirm="Opravdu zrušit zápis?">Zrušit zápis</button></form>',
            self::sheet($html, self::MINE),
        );
        // a preregistered programme shows no button, and is not dimmed
        self::assertSame('', self::sheet($html, self::PREREGISTERED));
        self::assertStringNotContainsString('/programy/1/', $html);
        self::assertStringNotContainsString('is-dimmed', self::cardClasses($html, self::PREREGISTERED));
        self::assertStringContainsString('is-dimmed', self::cardClasses($html, self::FREE));
    }

    /**
     * A window that cannot be read leaves the footers empty: "register" would be a guess. An
     * open programme has no window, so it keeps its own.
     */
    public function testAnUnreadableWindowOffersNoButton(): void
    {
        $app = $this->event(window: static fn() => throw new ProgramUnavailableException('kissj is down'));
        $this->pair($app);
        $html = $this->html($app);

        foreach ([self::FREE, self::MINE, self::PREREGISTERED] as $id) {
            self::assertSame('', self::sheet($html, $id), "programme {$id}");
        }
        self::assertSame(self::openForm('add'), self::sheet($html, self::ANYBODYS));
        self::assertSame(1, substr_count($html, '/prihlasit"'));
        self::assertStringNotContainsString('/odhlasit"', $html);
    }

    /** Paired, but the participant's own list could not be read: whose is what is a guess, so no button. */
    public function testAnUnreadPersonalListOffersNoButton(): void
    {
        $app = $this->event(participant: static fn() => throw new ProgramUnavailableException('kissj is down'));
        // a pairing reads the participant, so the identity is stored directly
        $this->loginAs($app);
        $html = $this->html($app);

        self::assertStringContainsString('Osobní program se nepodařilo načíst.', $html);
        foreach ([self::FREE, self::MINE, self::PREREGISTERED] as $id) {
            self::assertSame('', self::sheet($html, $id), "programme {$id}");
        }
        self::assertStringNotContainsString('/prihlasit"', $html);
        self::assertStringNotContainsString('/odhlasit"', $html);
    }

    /**
     * A double tap: both POSTs leave before the redirect is followed, and kissj refuses the
     * second as already done. The success the reader has not seen yet stays the toast.
     */
    public function testADoubleTapKeepsTheSuccessToast(): void
    {
        $app = $this->event();
        $this->pair($app);

        $this->post($app, self::FREE);
        self::assertSame(302, $this->post($app, self::FREE)->getStatusCode());
        self::assertStringContainsString('<strong>Zapsáno: Improliga</strong>', (string) self::toast($this->html($app)));

        $this->post($app, self::FREE, 'odhlasit');
        $this->post($app, self::FREE, 'odhlasit');
        self::assertStringContainsString('<strong>Zápis zrušen: Improliga</strong>', (string) self::toast($this->html($app)));
    }

    /** Only a repeat of the very write is quiet: another programme's refusal is still said. */
    public function testAnotherProgrammesRefusalReplacesTheWaitingToast(): void
    {
        $app = $this->event();
        $this->pair($app);

        $this->post($app, self::FREE);
        $this->post($app, self::MINE);
        self::assertStringContainsString('<p><strong>Tenhle program už máš.</strong></p>', (string) self::toast($this->html($app)));
    }

    /** Every footer but an open programme's (testAnOpenProgrammesSheetTakesNoEnrolmentAndHasNoPlaces()). */
    public function testLoggedOutEveryFooterLinksToProfil(): void
    {
        $html = $this->html($this->event());

        foreach ([self::FREE, self::MINE, self::PREREGISTERED] as $id) {
            // not paired comes first, even before "preregistered"
            self::assertSame('<a class="btn" href="/blocks/profil?program=' . $id . '" data-key="unpaired">Pro zápis na programy se přihlas</a>', self::sheet($html, $id), "programme {$id}");
        }
        self::assertStringNotContainsString('/prihlasit"', $html);
    }

    public function testNotPairedAPostIsRefused(): void
    {
        $response = $this->post($this->event(), self::FREE);

        self::assertSame(403, $response->getStatusCode());
        self::assertStringContainsString('Pro zápis na programy se přihlas.', (string) $response->getBody());
    }

    public function testACrossSitePostIsRefused(): void
    {
        $app = $this->event();
        $this->pair($app);

        $response = $this->post($app, self::FREE, 'prihlasit', ['Sec-Fetch-Site' => 'cross-site']);
        self::assertSame(403, $response->getStatusCode());
        self::assertStringNotContainsString('is-registered', self::cardClasses($this->html($app), self::FREE));

        $unregister = $this->post($app, self::MINE, 'odhlasit', ['Sec-Fetch-Site' => 'cross-site']);
        self::assertSame(403, $unregister->getStatusCode());
        self::assertStringContainsString('Zrušení zápisu se nepodařilo. Načti stránku a zkus to znovu.', (string) $unregister->getBody());
        self::assertStringContainsString('is-registered', self::cardClasses($this->html($app), self::MINE));
    }

    public function testBeforeTheWindowEveryFooterSaysWhenItOpens(): void
    {
        $app = $this->createApp('window-before', fixtureEvent: true);
        $this->pair($app);
        $html = $this->html($app);

        foreach ([1, 2] as $id) {
            self::assertSame('<p class="sheet-line" data-key="before">Přihlašování začne 15. 3. 2097 v 18:00</p>', self::sheet($html, $id), "programme {$id}");
        }
    }

    public function testBeforeTheWindowLoggedOutTheFooterLinksToProfil(): void
    {
        $html = $this->html($this->createApp('window-before', fixtureEvent: true));

        self::assertSame('<a class="btn" href="/window-before/profil?program=1" data-key="unpaired">Pro zápis na programy se přihlas</a>', self::sheet($html, 1));
    }

    /** @return iterable<string, array{RegistrationWindow, string, string}> */
    public static function closedWindows(): iterable
    {
        yield 'after' => [new RegistrationWindow(new \DateTimeImmutable('2001-01-01T00:00:00+01:00'), new \DateTimeImmutable('2002-01-01T00:00:00+01:00')), 'after', 'Přihlašování skončilo'];
        yield 'none' => [new RegistrationWindow(null, null), 'none', 'Přihlašování zatím není otevřené'];
        yield 'before' => [new RegistrationWindow(new \DateTimeImmutable('2097-03-15T18:00:00+01:00'), new \DateTimeImmutable('2097-04-15T20:00:00+02:00')), 'before', 'Přihlašování začne 15. 3. 2097 v 18:00'];
    }

    /** Paired, a window that is not open says why, whatever the programme; no trailing period. */
    #[DataProvider('closedWindows')]
    public function testAClosedWindowIsSaidWithoutATrailingPeriod(RegistrationWindow $window, string $state, string $line): void
    {
        $footer = static fn(array $detail): ?SheetFooter => (new \ReflectionMethod(SheetBuilder::class, 'footer'))
            ->invoke(null, new Sheet(1, 'Program', '', null, null, null, null, null, null, 0, $detail['registered'], $detail['preregistered']), true, true, $window, new \DateTimeImmutable('2026-11-17T12:00:00+01:00'));

        self::assertSame(['state' => $state, 'line' => $line, 'swapIds' => []], get_object_vars($footer(['preregistered' => false, 'registered' => false])));
        self::assertSame(['state' => $state, 'line' => $line, 'swapIds' => []], get_object_vars($footer(['preregistered' => true, 'registered' => true])));
    }

    public function testARefusalCodeIsItsCzechLine(): void
    {
        $app = $this->event(static fn() => throw new RegistrationRefusedException('full'));
        $this->pair($app);
        $this->post($app, self::FREE);

        self::assertStringContainsString('<p><strong>Je plno.</strong></p>', (string) self::toast($this->html($app)));
    }

    /** Contract 6.0: a started programme's enrolments no longer change, neither way. */
    public function testAStartedProgrammeIsSaidInCzech(): void
    {
        foreach (['prihlasit', 'odhlasit'] as $action) {
            $_SESSION = [];
            $app = $this->event(static fn() => throw new RegistrationRefusedException('started'));
            $this->pair($app);
            $this->post($app, self::FREE, $action);

            self::assertStringContainsString('<p><strong>Program už začal, zápis už nejde změnit.</strong></p>', (string) self::toast($this->html($app)), $action);
        }
    }

    /** Anyone can come to it, so adding it takes no place: the toasts say Moje, not a pick. */
    public function testAnOpenProgrammeIsAddedToMojeAndRemoved(): void
    {
        $app = $this->blocks('2027-03-01T12:00:00+01:00');
        $this->loginAs($app);
        self::assertSame(self::openForm('add'), self::sheet($this->html($app), self::ANYBODYS));

        $this->post($app, self::ANYBODYS);
        $html = $this->html($app, '/programy/moje');
        self::assertStringContainsString('<strong>Přidáno do Moje: Koupání</strong>', (string) self::toast($html));
        self::assertSame([self::MINE, self::ANYBODYS], $this->held(1));
        self::assertSame(self::openForm('remove', 'list'), self::sheet($html, self::ANYBODYS));

        $this->post($app, self::ANYBODYS, 'odhlasit');
        $toast = (string) self::toast($this->html($app));
        self::assertStringContainsString('<strong>Odebráno z Moje: Koupání</strong>', $toast);
        self::assertStringNotContainsString('Místo jsme uvolnili', $toast);
        self::assertSame([self::MINE], $this->held(1));
    }

    private static function openForm(string $state, string $view = 'choice'): string
    {
        return '<form method="post" action="/blocks/programy/30/' . ($state === 'add' ? 'prihlasit' : 'odhlasit') . '" data-key="' . $state . '" data-write>'
            . '<p class="sheet-line">Bez zápisu, stačí přijít.</p><input type="hidden" name="pohled" value="' . $view . '">'
            . '<button class="btn">' . ($state === 'add' ? 'Přidat do Moje' : 'Odebrat z Moje') . '</button></form>';
    }

    /** Contract 4.2: kissj refuses a programme not offered to the participant's subcamp. */
    public function testAWrongSubcampIsSaidInCzech(): void
    {
        $app = $this->event(static fn() => throw new RegistrationRefusedException('wrongSubcamp'));
        $this->pair($app);
        $this->post($app, self::FREE);

        self::assertStringContainsString('<p><strong>Tenhle program není určený pro tvůj subcamp.</strong></p>', (string) self::toast($this->html($app)));
    }

    public function testAnUnknownRefusalCodeIsTheGenericLine(): void
    {
        $app = $this->event(static fn() => throw new RegistrationRefusedException('somethingNew'));
        $this->pair($app);
        $this->post($app, self::FREE);

        self::assertStringContainsString('<p><strong>Zápis se nepodařil.</strong></p>', (string) self::toast($this->html($app)));
    }

    public function testAnOutageIsSaidAsOne(): void
    {
        $app = $this->event(static fn() => throw new ProgramUnavailableException('kissj is down'));
        $this->pair($app);
        $response = $this->post($app, self::FREE);

        self::assertSame(302, $response->getStatusCode());
        self::assertStringContainsString('<p><strong>Zápis se teď nedaří, zkus to prosím později.</strong></p>', (string) self::toast($this->html($app)));
    }

    /** The unregister side says what it is: zrušení zápisu, not zápis. */
    public function testAnUnregisterFailureIsWordedAsOne(): void
    {
        foreach ([
            'unknown code' => [new RegistrationRefusedException('somethingNew'), 'Zrušení zápisu se nepodařilo.'],
            'known code' => [new RegistrationRefusedException('closed'), 'Přihlašování není otevřené.'],
            'outage' => [new ProgramUnavailableException('kissj is down'), 'Zrušení zápisu se teď nedaří, zkus to prosím později.'],
        ] as $case => [$failure, $title]) {
            $app = $this->event(static fn() => throw $failure);
            // the session outlives the app within a test, so the identity is stored directly
            $this->loginAs($app);
            $response = $this->post($app, self::MINE, 'odhlasit');

            self::assertSame(302, $response->getStatusCode(), $case);
            self::assertStringContainsString('<p><strong>' . $title . '</strong></p>', (string) self::toast($this->html($app)), $case);
        }
    }

    public function testAnUnregisterOnAGoneSessionLogsTheReaderOut(): void
    {
        $app = $this->event(static fn() => throw new SessionExpiredException());
        $this->pair($app);
        $this->post($app, self::MINE, 'odhlasit');

        $html = $this->html($app);
        self::assertStringContainsString('Propojení s KissJ už neplatí, přihlas se znovu.', (string) self::toast($html));
        self::assertSame('<a class="btn" href="/blocks/profil?program=' . self::MINE . '" data-key="unpaired">Pro zápis na programy se přihlas</a>', self::sheet($html, self::MINE));
    }

    /** The local source's state file cannot be written: an outage toast, never a 500. */
    public function testAnUnwritableLocalStateIsAnOutage(): void
    {
        $file = $this->stubState . '/not-a-directory';
        touch($file);
        $clock = new FixedClock(new \DateTimeImmutable(self::OPEN));
        $provider = new LocalProgramProvider(self::FIXTURES, $file . '/state', $clock);
        $app = $this->createApp('blocks', [ProgramProviderInterface::class => $provider, ClockInterface::class => $clock], fixtureEvent: true);
        $this->pair($app);

        $response = $this->post($app, self::FREE);
        self::assertSame(302, $response->getStatusCode());
        self::assertStringContainsString('<p><strong>Zápis se teď nedaří, zkus to prosím později.</strong></p>', (string) self::toast($this->html($app)));
    }

    public function testAGoneSessionLogsTheReaderOut(): void
    {
        $app = $this->event(static fn() => throw new SessionExpiredException());
        $this->pair($app);
        $this->post($app, self::FREE);

        $html = $this->html($app);
        self::assertStringContainsString('Propojení s KissJ už neplatí, přihlas se znovu.', (string) self::toast($html));
        // logged out: the footers send the reader to Profil again
        self::assertSame('<a class="btn" href="/blocks/profil?program=' . self::FREE . '" data-key="unpaired">Pro zápis na programy se přihlas</a>', self::sheet($html, self::FREE));
    }

    /** When and where, as the toast says it: a run past midnight names its start day only. */
    public function testTheToastLine(): void
    {
        $programme = static fn(string $start, string $end, ?string $location): Programme => Programme::fromArray([
            'id' => 9, 'name' => 'X', 'section' => ['id' => 1], 'start' => ['date' => $start], 'end' => ['date' => $end], 'location' => $location,
        ]) ?? throw new \LogicException('not a programme row');

        self::assertSame('Pá 21. 5. · 9:00–12:30 · Žlutý les', RegistrationWriter::toastLine($programme('2027-05-21 09:00:00', '2027-05-21 12:30:00', 'Žlutý les')));
        self::assertSame('Čt 20. 5. · 22:00–1:30', RegistrationWriter::toastLine($programme('2027-05-20 22:00:00', '2027-05-21 01:30:00', null)));
        self::assertSame('Út 18. 5. · 10:00–11:00', RegistrationWriter::toastLine($programme('2027-05-18 10:00:00', '2027-05-18 11:00:00', '')));
    }

    /**
     * The `blocks` fixture event at $at. With $swaps the calls of swap() are recorded there
     * and reach no source.
     *
     * @param \ArrayObject<int, array{int, list<int>}>|null $swaps
     */
    private function blocks(string $at = self::OPEN, ?\ArrayObject $swaps = null): App
    {
        $clock = new FixedClock(new \DateTimeImmutable($at));
        $services = [ClockInterface::class => $clock];
        if ($swaps !== null) {
            $inner = new LocalProgramProvider(self::FIXTURES, $this->stubState, $clock);
            $services[ProgramProviderInterface::class] = new class ($inner, $swaps) extends DelegatingProvider {
                /** @param \ArrayObject<int, array{int, list<int>}> $swaps */
                public function __construct(ProgramProviderInterface $inner, private readonly \ArrayObject $swaps)
                {
                    parent::__construct($inner);
                }

                public function swap(string $sessionToken, int $programmeId, array $withdrawFrom): void
                {
                    $this->swaps->append([$programmeId, $withdrawFrom]);
                }
            };
        }

        return $this->createApp('blocks', $services, fixtureEvent: true);
    }

    /** @return list<int> what participant $id of the blocks event holds, by the source itself */
    private function held(int $id): array
    {
        $source = new LocalProgramProvider(self::FIXTURES, $this->stubState);

        return array_map(
            static fn(Programme $programme): int => $programme->id,
            $source->getParticipant('stub-' . $id . '-0000000000000000')->programmes,
        );
    }

    /** @param array<string, mixed> $body */
    private function swap(App $app, int $id, array $body, array $headers = []): ResponseInterface
    {
        return $this->request($app, 'POST', '/programy/' . $id . '/vymenit', $body, $headers);
    }

    public function testTheSheetOffersASwap(): void
    {
        $app = $this->blocks();
        $this->loginAs($app);

        self::assertSame(
            '<form method="post" action="/blocks/programy/11/vymenit" data-key="swap" data-write>'
            . '<p class="sheet-line">Máš zapsáno: Lezení. Přihlášením sem se z něj odhlásíš.</p>'
            . '<input type="hidden" name="pohled" value="choice"><input type="hidden" name="misto[]" value="10" data-key="misto-10">'
            . '<button class="btn btn-primary">Vyměnit program</button></form>',
            self::sheet($this->html($app, '/programy/vyber'), 11),
        );
    }

    /**
     * A session entry stored by the release before does not say that a held programme is open;
     * the programme list does, and nobody is asked to give an open programme up for another.
     */
    public function testAHeldOpenProgrammeIsNeverGivenUpInASwap(): void
    {
        $row = $this->programme(30)->toArray();
        unset($row['open']);
        $held = Programme::fromArray($row);
        self::assertNotNull($held);
        $app = $this->event(participant: static fn(): Participant => new Participant(1, null, [$held], 'ist'));
        $this->loginAs($app);

        $html = $this->html($app);

        self::assertStringContainsString('action="/blocks/programy/22/prihlasit"', self::sheet($html, 22));
        self::assertStringNotContainsString('/vymenit"', self::sheet($html, 22));
    }

    /** @return iterable<string, array{bool}> */
    public static function assignedRecords(): iterable
    {
        yield 'as the list has it' => [true];
        yield 'as a session entry of the release before has it' => [false];
    }

    /**
     * An open programme the reader holds, added by themselves or assigned by an organiser, is
     * theirs and can be removed.
     */
    #[DataProvider('assignedRecords')]
    public function testAHeldOpenProgrammeIsTheReaders(bool $saysOpen): void
    {
        $row = $this->programme(self::ANYBODYS)->toArray();
        if ($saysOpen === false) {
            unset($row['open']);
        }
        $held = Programme::fromArray($row);
        self::assertNotNull($held);
        $app = $this->event(participant: static fn(): Participant => new Participant(1, null, [$held], 'ist'));
        $this->loginAs($app);

        $html = $this->html($app, '/programy/moje');

        self::assertSame(1, preg_match('#id="pg-view-list".*?<article class="pl-item is-registered" data-key="30".*?</article>#s', $html, $item), 'it is in Moje');
        self::assertStringContainsString('<span class="pl-tag">Přidáno</span>', $item[0]);
        self::assertStringContainsString('is-registered', self::cardClasses($html, self::ANYBODYS));
        self::assertMatchesRegularExpression('#data-pg-detail="30".*?<p class="sheet-mine">.*?Tvůj program</p>.*?<div class="sheet-footer">#s', $html);
        self::assertSame(self::openForm('remove', 'list'), self::sheet($html, self::ANYBODYS));
    }

    /** The time of a programme changed between the two reads: Moje and the sheet read the one record, the session's. */
    public function testAHeldProgrammeHasOneTimeInMojeAndOnItsSheet(): void
    {
        $row = $this->programme(self::MINE)->toArray();
        $row['start']['date'] = '2027-05-20 10:00:00';
        $row['end']['date'] = '2027-05-20 13:00:00';
        $held = Programme::fromArray($row);
        self::assertNotNull($held);
        $app = $this->event(participant: static fn(): Participant => new Participant(1, null, [$held], 'ist'));
        $this->loginAs($app);

        $html = $this->html($app, '/programy/moje');

        self::assertMatchesRegularExpression('#id="pg-view-list".*?<article class="pl-item is-registered" data-key="10"[^>]*>\s*<p class="pl-time">10:00</p>.*?do 13:00#s', $html);
        self::assertMatchesRegularExpression('#data-pg-detail="10".*?<dt>Kdy</dt><dd>čt 20. 5. 10:00–13:00</dd>#s', $html);
    }

    public function testASwapMovesThePick(): void
    {
        $app = $this->blocks();
        $this->loginAs($app);

        $response = $this->swap($app, 11, ['misto' => ['10'], 'pohled' => 'choice']);

        self::assertSame(302, $response->getStatusCode());
        self::assertSame('/blocks/programy/vyber#section-3-program-11', $response->getHeaderLine('Location'));
        self::assertSame([11], $this->held(1));
        $html = $this->html($app, '/programy/vyber');
        self::assertStringContainsString('<strong>Zapsáno: Keramika</strong><span>Čt 20. 5. · 9:30–12:30 · Louka</span>', (string) self::toast($html));
        self::assertStringContainsString('/blocks/programy/11/odhlasit"', self::sheet($html, 11));
        self::assertStringContainsString('/blocks/programy/10/vymenit"', self::sheet($html, 10), 'and the way back is a swap too');
    }

    public function testASwapAnswersInPlace(): void
    {
        $app = $this->blocks();
        $this->loginAs($app);

        $response = $this->swap($app, 11, ['misto' => ['10'], 'pohled' => 'choice'], ['X-Write' => '1']);

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('{"next":"/blocks/programy/vyber#section-3-program-11","ok":true}', (string) $response->getBody());
    }

    /** The source is asked for exactly what the form carried, in its order: nothing is worked out again. */
    public function testASwapSendsTheIdsTheFormCarried(): void
    {
        $swaps = new \ArrayObject();
        $app = $this->blocks(swaps: $swaps);
        $this->loginAs($app);

        $this->swap($app, 11, ['misto' => ['22', '12']]);

        self::assertSame([[11, [22, 12]]], $swaps->getArrayCopy());
    }

    /** @return iterable<string, array{int}> */
    public static function longSwaps(): iterable
    {
        yield 'six' => [6];
        yield 'ten, the most KissJ takes' => [10];
    }

    #[DataProvider('longSwaps')]
    public function testASwapGivesUpAsManyProgrammesAsKissjTakes(int $count): void
    {
        $swaps = new \ArrayObject();
        $app = $this->blocks(swaps: $swaps);
        $this->loginAs($app);
        $ids = range(101, 100 + $count);

        $response = $this->swap($app, 11, ['misto' => array_map(strval(...), $ids)], ['X-Write' => '1']);

        self::assertStringContainsString('"ok":true', (string) $response->getBody());
        self::assertSame([[11, $ids]], $swaps->getArrayCopy());
    }

    public function testASwapIntoAFullProgrammeKeepsThePick(): void
    {
        $app = $this->blocks();
        $this->loginAs($app, 2);

        $response = $this->swap($app, 21, ['misto' => ['20']], ['X-Write' => '1']);

        self::assertStringContainsString('"ok":false', (string) $response->getBody());
        self::assertStringContainsString('<p><strong>Je plno.</strong></p>', (string) self::toast($this->html($app)));
        self::assertSame([20], $this->held(2));
    }

    /** The stored page offers a swap from a programme the reader no longer holds. */
    public function testAStaleSwapIsRefusedAndNothingChanges(): void
    {
        $app = $this->blocks();
        $this->loginAs($app);

        $this->swap($app, 11, ['misto' => ['12']]);

        self::assertStringContainsString('<p><strong>Tenhle program nemáš zapsaný, není co rušit.</strong></p>', (string) self::toast($this->html($app)));
        self::assertSame([10], $this->held(1));
    }

    /** A double tap without a script: the second swap's refusal does not talk over the success still waiting. */
    public function testARepeatedSwapKeepsTheSuccessToast(): void
    {
        $app = $this->blocks();
        $this->loginAs($app);

        $this->swap($app, 11, ['misto' => ['10']]);
        $this->swap($app, 11, ['misto' => ['10']]);

        self::assertStringContainsString('<strong>Zapsáno: Keramika</strong>', (string) self::toast($this->html($app)));
        self::assertSame([11], $this->held(1));
    }

    /** @return array<string, array{array<string, mixed>}> */
    public static function forgedSwaps(): array
    {
        return [
            'no misto' => [[]],
            'an empty list' => [['misto' => []]],
            'no number' => [['misto' => ['abc']]],
            'zero' => [['misto' => ['0']]],
            'a negative number' => [['misto' => ['-10']]],
            'a number and more' => [['misto' => ["10\n"]]],
            'beyond an integer' => [['misto' => ['99999999999999999999']]],
            'a nested list' => [['misto' => [['10']]]],
            'a scalar' => [['misto' => '10']],
            'eleven ids' => [['misto' => array_map(strval(...), range(1, 11))]],
            'a duplicate' => [['misto' => ['10', '10']]],
        ];
    }

    /** @param array<string, mixed> $body */
    #[DataProvider('forgedSwaps')]
    public function testAForgedSwapIsRefused(array $body): void
    {
        $swaps = new \ArrayObject();
        $app = $this->blocks(swaps: $swaps);
        $this->loginAs($app);

        $response = $this->swap($app, 11, $body);

        self::assertSame(302, $response->getStatusCode());
        self::assertSame('/blocks/programy/harmonogram#section-3-program-11', $response->getHeaderLine('Location'));
        self::assertStringContainsString('<p><strong>Zápis se nepodařil.</strong></p>', (string) self::toast($this->html($app)));
        self::assertCount(0, $swaps);
    }

    public function testASwapFromAnotherOriginIsRefused(): void
    {
        $swaps = new \ArrayObject();
        $app = $this->blocks(swaps: $swaps);
        $this->loginAs($app);

        $response = $this->swap($app, 11, ['misto' => ['10']], ['Sec-Fetch-Site' => 'cross-site']);

        self::assertSame(403, $response->getStatusCode());
        self::assertStringContainsString('Zápis na program se nepodařil. Načti stránku a zkus to znovu.', (string) $response->getBody());
        self::assertCount(0, $swaps);
    }

    public function testASwapWithoutAPairingIsRefused(): void
    {
        $swaps = new \ArrayObject();
        $response = $this->swap($this->blocks(swaps: $swaps), 11, ['misto' => ['10']]);

        self::assertSame(403, $response->getStatusCode());
        self::assertStringContainsString('Pro zápis na programy se přihlas.', (string) $response->getBody());
        self::assertCount(0, $swaps);
    }

    /**
     * obrok27's `V areálu` (programme 4 of it), while its registration window is open: whoever
     * reads it, anyone just comes, and a paired reader can keep it in Moje.
     */
    public function testAnOpenProgrammesSheetTakesNoEnrolmentAndHasNoPlaces(): void
    {
        $app = $this->createApp('obrok27', [ClockInterface::class => new FixedClock(new \DateTimeImmutable(self::OPEN))]);
        $loggedOut = $this->html($app);
        $this->loginAs($app);
        $paired = $this->html($app);

        foreach (['logged out' => $loggedOut, 'paired' => $paired] as $reader => $html) {
            self::assertMatchesRegularExpression('#data-pg-detail="4".*?<span class="sheet-chip">V areálu</span>#s', $html, $reader);
            self::assertStringContainsString('Bez zápisu, stačí přijít.', self::sheet($html, 4), $reader);
            self::assertNull(self::placesFact($html, 4), $reader);
        }
        self::assertSame(self::NO_ENROLMENT, self::sheet($loggedOut, 4));
        self::assertStringContainsString('<button class="btn">Přidat do Moje</button>', self::sheet($paired, 4));
        self::assertStringContainsString('Pro zápis na programy se přihlas', self::sheet($loggedOut, 41), 'one that takes enrolment still asks for the login');
        self::assertNotNull(self::placesFact($paired, 41), 'and has its places');
    }

    /** The occupancy may be older than the list, from when the programme still had a capacity. */
    public function testAnOpenProgrammeShowsNoPlacesWhateverTheOccupancySays(): void
    {
        $provider = new class (new LocalProgramProvider(self::FIXTURES, $this->stubState)) extends DelegatingProvider {
            public function getOccupancy(): array
            {
                return [30 => new Occupancy(2, 2)] + parent::getOccupancy();
            }
        };
        $app = $this->createApp('blocks', [ProgramProviderInterface::class => $provider], fixtureEvent: true);

        $html = $this->html($app);

        self::assertNull(self::placesFact($html, self::ANYBODYS));
        self::assertSame('Volno 8 z 30', self::placesFact($html, self::MINE));
    }

    public function testAStartedProgrammeShowsNoForm(): void
    {
        $app = $this->blocks('2027-05-20T10:00:00+02:00');
        $this->loginAs($app);

        self::assertSame('<p class="sheet-line" data-key="started">Program už začal, zápis už nejde změnit.</p>', self::sheet($this->html($app), 10));

        // a page from before the start still has the form
        $this->post($app, 10, 'odhlasit');
        self::assertStringContainsString('<p><strong>Program už začal, zápis už nejde změnit.</strong></p>', (string) self::toast($this->html($app)));
        self::assertSame([10], $this->held(1));
    }

    /** The sheet's fact `Místa`, null when it has none; its label and its value both hide on an old copy. */
    private static function placesFact(string $html, int $id): ?string
    {
        self::assertSame(1, preg_match('#data-pg-detail="' . $id . '".*?<dl class="sheet-facts">(.*?)</dl>#s', $html, $facts));

        return preg_match('#<dt data-key="places-label" data-places>Místa</dt><dd data-key="places" data-places>([^<]*)</dd>#', $facts[1], $places) === 1 ? $places[1] : null;
    }

    public function testTheSheetShowsItsPlaces(): void
    {
        $html = $this->html($this->blocks());

        self::assertSame('Volno 8 z 30', self::placesFact($html, 10));
        self::assertSame('Plno', self::placesFact($html, 21));
        self::assertNull(self::placesFact($html, 30), 'an open programme has no places to count');
        self::assertNull(self::placesFact($html, 1), 'an auto-enrolled one has none');
        // korbo26 has neither blocks nor occupancy.json
        self::assertStringNotContainsString('data-places', $this->html($this->createApp('korbo26')));
    }
}
