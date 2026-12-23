<?php

declare(strict_types=1);

namespace Tests\Functional;

use App\Auth\Authenticator;
use App\Kernel;
use App\Program\LocalProgramProvider;
use App\Program\PairingPoll;
use App\Program\PairingStatus;
use App\Program\Participant;
use App\Program\ProgramProviderInterface;
use App\Program\ProgramUnavailableException;
use App\Program\SessionExpiredException;
use App\Telemetry\Scrubber;
use Monolog\Handler\TestHandler;
use Monolog\Logger;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Clock\ClockInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Log\LoggerInterface;
use Slim\App;
use Tests\FixedClock;

/**
 * The login by an address from KissJ (`/prihlaseni?kod=…`): the page that asks for one tap,
 * and the tap, which trades the one-time token for a device session and then logs in as an
 * approved pairing does. On `blocks`, before its start, with invented tokens. An assertion
 * about a token never prints it: it compares booleans.
 */
final class LoginLinkTest extends AppTestCase
{
    /** A well-formed token, which the local source takes for participant 1. */
    private const string TOKEN = 'ab12ab12ab12ab12ab12ab12ab12ab12ab12ab12ab12ab12ab12ab12ab12ab12';

    /** The token the local source answers as expired. */
    private const string EXPIRED = '0000000000000000000000000000000000000000000000000000000000000000';

    private const string EXPIRED_LINE = 'Přihlašovací odkaz už neplatí. Otevři si v KissJ nový, nebo se přihlas kódem.';

    private const string OUTAGE_LINE = 'Přihlášení se teď nedaří, zkus to prosím později.';

    private const string ALREADY_LINE = 'Na tomhle zařízení už jsi přihlášen. Pokračováním se přihlásíš podle odkazu.';

    /** @param array<string, mixed> $overrides */
    private function blocks(?ProgramProviderInterface $provider = null, array $overrides = []): App
    {
        return $this->createApp('blocks', $overrides + [
            ClockInterface::class => new FixedClock(new \DateTimeImmutable('2027-04-01T12:00:00+02:00')),
            ProgramProviderInterface::class => $provider ?? $this->counted(),
        ], fixtureEvent: true);
    }

    private function local(): LocalProgramProvider
    {
        return new LocalProgramProvider(dirname(__DIR__) . '/fixtures/events/blocks/fixtures', $this->stubState);
    }

    private function counted(): CountingProgramProvider
    {
        return new CountingProgramProvider($this->local());
    }

    /** @param array<string, string> $headers */
    private function confirm(App $app, string $token = self::TOKEN, array $headers = []): ResponseInterface
    {
        return $this->request($app, 'POST', '/prihlaseni', ['kod' => $token], $headers);
    }

    private function profil(App $app): string
    {
        return (string) $this->request($app, 'GET', '/profil')->getBody();
    }

    private function participantId(App $app): ?int
    {
        return $app->getContainer()->get(Authenticator::class)->identity()?->participantId;
    }

    private static function assertPrivate(ResponseInterface $response): void
    {
        self::assertStringContainsString('no-store', $response->getHeaderLine('Cache-Control'));
        self::assertSame('no-referrer', $response->getHeaderLine('Referrer-Policy'));
    }

    // --- the page ---

    public function testTheLinkPageAsksForOneTap(): void
    {
        $provider = $this->counted();
        $app = $this->blocks($provider);

        $response = $this->request($app, 'GET', '/prihlaseni?kod=' . self::TOKEN);

        self::assertSame(200, $response->getStatusCode());
        self::assertPrivate($response);
        $html = (string) $response->getBody();
        self::assertSame(1, preg_match('#<title>Přihlášení · Blocks Test Event</title>#', $html));
        self::assertTrue(str_contains($html, 'Tímhle odkazem z KissJ se přihlásíš do aplikace.'), 'the sentence');
        self::assertFalse(str_contains($html, self::ALREADY_LINE), 'nobody is logged in');
        self::assertSame(1, preg_match('#<form method="post" action="/blocks/prihlaseni"[^>]*>.*?</form>#s', $html, $form));
        self::assertTrue(str_contains($form[0], '<input type="hidden" name="kod" value="' . self::TOKEN . '">'), 'the code goes with the form');
        self::assertSame(1, preg_match('#<button type="submit"[^>]*>Přihlásit se</button>#', $form[0]));
        self::assertSame(0, $provider->loginExchanges, 'a look at the page uses nothing up');
        self::assertSame(0, $provider->participantCalls);
        self::assertNull($this->participantId($app));
    }

    /** The token is in the form's field and nowhere else, and the page is no screen of the loader's. */
    public function testThePageIsNoScreenAndNamesTheCodeOnce(): void
    {
        foreach ([[], ['X-Screen' => '1']] as $headers) {
            $html = (string) $this->request($this->blocks(), 'GET', '/prihlaseni?kod=' . self::TOKEN, null, $headers)->getBody();

            self::assertSame(1, substr_count($html, self::TOKEN));
            self::assertTrue(str_contains($html, 'data-screen="/blocks/prihlaseni" data-standalone'), 'the loader does not start on it');
            self::assertTrue(str_contains($html, '<nav class="tabbar"'), 'the whole document, even for a fragment request');
            self::assertFalse(str_contains($html, 'aria-current'), 'no tab is the current one');
            self::assertFalse(str_contains($html, 'tab is-active'));
        }
    }

    /** @return iterable<string, array{string}> */
    public static function badCodes(): iterable
    {
        yield 'none' => [''];
        yield 'empty' => ['?kod='];
        yield '63 characters' => ['?kod=' . substr(self::TOKEN, 1)];
        yield '65 characters' => ['?kod=' . self::TOKEN . 'a'];
        yield 'a line end after it' => ['?kod=' . self::TOKEN . '%0A'];
        yield 'upper case' => ['?kod=' . strtoupper(self::TOKEN)];
        yield 'an array' => ['?kod[]=' . self::TOKEN];
    }

    #[DataProvider('badCodes')]
    public function testAMissingOrMalformedCodeGoesToProfil(string $query): void
    {
        $provider = $this->counted();
        $app = $this->blocks($provider);

        $response = $this->request($app, 'GET', '/prihlaseni' . $query);

        self::assertSame(302, $response->getStatusCode());
        self::assertSame('/blocks/profil', $response->getHeaderLine('Location'));
        self::assertPrivate($response);
        self::assertStringContainsString('<p class="notice">' . self::EXPIRED_LINE . '</p>', $this->profil($app));
        self::assertSame(0, $provider->loginExchanges);
    }

    public function testAMalformedCodeInTheFormIsNotSentToTheSource(): void
    {
        $provider = $this->counted();
        $app = $this->blocks($provider);

        foreach ([null, ['kod' => 'x'], ['kod' => [self::TOKEN]]] as $body) {
            $response = $this->request($app, 'POST', '/prihlaseni', $body);

            self::assertSame(303, $response->getStatusCode());
            self::assertSame('/blocks/profil', $response->getHeaderLine('Location'));
        }
        self::assertSame(0, $provider->loginExchanges);
        self::assertStringContainsString(self::EXPIRED_LINE, $this->profil($app));
    }

    // --- the address of whoever is logged in here already ---

    public function testALoggedInPhoneOpensStraightAway(): void
    {
        $app = $this->blocks();
        $this->loginAs($app, 3);
        $session = $_SESSION;

        $response = $this->request($app, 'GET', '/prihlaseni?kod=' . self::TOKEN . '&ucastnik=3');

        self::assertSame(302, $response->getStatusCode());
        self::assertSame('/blocks/programy', $response->getHeaderLine('Location'));
        self::assertPrivate($response);
        self::assertSame(3, $this->participantId($app));
        self::assertTrue($session === $_SESSION, 'the session is as it was');
    }

    public function testTheSkipAsksTheSourceNothing(): void
    {
        $untouched = $this->createMock(ProgramProviderInterface::class);
        $untouched->expects(self::never())->method(self::anything());
        $app = $this->blocks($untouched);
        $this->loginAs($app, 1);

        self::assertSame(302, $this->request($app, 'GET', '/prihlaseni?kod=' . self::TOKEN . '&ucastnik=1')->getStatusCode());

        // the token was not used: the tap in a browser where nobody is logged in still works
        $_SESSION = [];
        $provider = $this->counted();
        $other = $this->blocks($provider);
        self::assertSame('/blocks/programy/vyber', $this->confirm($other)->getHeaderLine('Location'));
        self::assertSame(1, $provider->loginExchanges);
        self::assertSame(1, $this->participantId($other));
    }

    public function testAnotherParticipantsIdStillAsks(): void
    {
        $provider = $this->counted();
        $app = $this->blocks($provider);
        $this->loginAs($app, 3);

        $response = $this->request($app, 'GET', '/prihlaseni?kod=' . self::TOKEN . '&ucastnik=4');

        self::assertSame(200, $response->getStatusCode());
        self::assertTrue(str_contains((string) $response->getBody(), self::ALREADY_LINE));
        self::assertSame(3, $this->participantId($app));
        self::assertSame(0, $provider->loginExchanges);
    }

    public function testALoggedOutPhoneStillAsks(): void
    {
        $app = $this->blocks();

        $response = $this->request($app, 'GET', '/prihlaseni?kod=' . self::TOKEN . '&ucastnik=3');

        self::assertSame(200, $response->getStatusCode());
        $html = (string) $response->getBody();
        self::assertTrue(str_contains($html, '<input type="hidden" name="kod" value="' . self::TOKEN . '">'));
        self::assertFalse(str_contains($html, self::ALREADY_LINE), 'nobody is logged in');
        self::assertNull($this->participantId($app));
    }

    /** @return iterable<string, array{string, int}> the query's part, and the participant a loose reading would match */
    public static function brokenIds(): iterable
    {
        yield 'zero' => ['ucastnik=0', 12];
        yield 'a minus' => ['ucastnik=-5', 5];
        yield 'a plus' => ['ucastnik=%2B5', 5];
        yield 'letters after it' => ['ucastnik=12abc', 12];
        yield 'a space before it' => ['ucastnik=%2012', 12];
        yield 'a line end after it' => ['ucastnik=12%0A', 12];
        yield 'eleven digits' => ['ucastnik=12345678901', 12345678901];
        yield 'an array' => ['ucastnik[]=12', 12];
        yield 'empty' => ['ucastnik=', 12];
    }

    #[DataProvider('brokenIds')]
    public function testABrokenIdCountsAsAbsent(string $query, int $loggedIn): void
    {
        $app = $this->blocks();
        $this->loginAs($app, $loggedIn);

        $response = $this->request($app, 'GET', '/prihlaseni?kod=' . self::TOKEN . '&' . $query);

        self::assertSame(200, $response->getStatusCode());
        self::assertTrue(str_contains((string) $response->getBody(), self::ALREADY_LINE));
        self::assertSame($loggedIn, $this->participantId($app));
    }

    public function testAMalformedCodeIsStillRefusedWithAMatchingId(): void
    {
        $provider = $this->counted();
        $app = $this->blocks($provider);
        $this->loginAs($app, 3);

        $response = $this->request($app, 'GET', '/prihlaseni?kod=abc&ucastnik=3');

        self::assertSame(302, $response->getStatusCode());
        self::assertSame('/blocks/profil', $response->getHeaderLine('Location'));
        self::assertPrivate($response);
        self::assertStringContainsString('<p class="notice" data-key="outcome">' . self::EXPIRED_LINE . '</p>', $this->profil($app));
        self::assertSame(0, $provider->loginExchanges);
    }

    public function testTheSkipLandsOnProfilWithoutProgram(): void
    {
        $app = $this->createApp('minimal', fixtureEvent: true);
        $this->loginAs($app, 1);

        $response = $this->request($app, 'GET', '/prihlaseni?kod=' . self::TOKEN . '&ucastnik=1');

        self::assertSame(302, $response->getStatusCode());
        self::assertSame('/minimal/profil', $response->getHeaderLine('Location'));
        self::assertPrivate($response);
    }

    // --- the tap ---

    public function testConfirmingLogsThePhoneIn(): void
    {
        $provider = $this->counted();
        $app = $this->blocks($provider);

        $response = $this->confirm($app);

        self::assertSame(303, $response->getStatusCode());
        self::assertSame('/blocks/programy/vyber', $response->getHeaderLine('Location'));
        self::assertPrivate($response);
        self::assertSame(1, $provider->loginExchanges);
        self::assertSame(0, $provider->revokes, 'there was no earlier login to end');
        $landing = (string) $this->request($app, 'GET', '/programy/vyber')->getBody();
        self::assertStringContainsString('<strong>Jsi přihlášen</strong>', $landing);
        self::assertSame(1, $this->participantId($app));
        $profil = $this->profil($app);
        self::assertStringContainsString('class="profile-who"', $profil);
        self::assertStringNotContainsString('data-key="outcome"', $profil);
    }

    public function testAScriptedConfirmGetsItsLandingAsJson(): void
    {
        $response = $this->confirm($this->blocks(), headers: ['X-Write' => '1']);

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('{"next":"/blocks/programy/vyber"}', (string) $response->getBody());
        self::assertPrivate($response);
    }

    /** The token works once, so the script must not send the form again when it cannot read the answer. */
    public function testTheFormIsNeverSentTwiceByTheScript(): void
    {
        $html = (string) $this->request($this->blocks(), 'GET', '/prihlaseni?kod=' . self::TOKEN)->getBody();

        self::assertSame(1, preg_match('#<form method="post" action="/blocks/prihlaseni"[^>]* data-write data-write-once="/blocks/profil">#', $html));
    }

    public function testAnExpiredTokenLeavesTheReaderLoggedOut(): void
    {
        $app = $this->blocks();

        $response = $this->confirm($app, self::EXPIRED);

        self::assertSame(303, $response->getStatusCode());
        self::assertSame('/blocks/profil', $response->getHeaderLine('Location'));
        self::assertPrivate($response);
        $html = $this->profil($app);
        self::assertStringContainsString(self::EXPIRED_LINE, $html);
        self::assertStringContainsString('Nejsi přihlášen', $html);
        self::assertNull($this->participantId($app));
    }

    private function failingExchange(): DelegatingProvider
    {
        return new class ($this->local()) extends DelegatingProvider {
            public int $exchanges = 0;

            public function exchangeLogin(#[\SensitiveParameter] string $loginToken): PairingPoll
            {
                $this->exchanges++;
                throw new ProgramUnavailableException('kissj is down');
            }
        };
    }

    /** Asked once: the token works once, so a second try would only read as expired. */
    public function testAnOutageSaysTryLater(): void
    {
        $provider = $this->failingExchange();
        $app = $this->blocks($provider);

        $response = $this->confirm($app);

        self::assertSame(303, $response->getStatusCode());
        self::assertSame('/blocks/profil', $response->getHeaderLine('Location'));
        self::assertSame(1, $provider->exchanges);
        self::assertStringContainsString(self::OUTAGE_LINE, $this->profil($app));
        self::assertNull($this->participantId($app));
    }

    /** @return iterable<string, array{\Throwable}> */
    public static function participantFailures(): iterable
    {
        yield 'an outage' => [new ProgramUnavailableException('kissj is down')];
        yield 'a session gone at once' => [new SessionExpiredException()];
    }

    /**
     * Nothing is stored and an earlier login stays. The token is spent, so the line asks for a
     * new address; the session it opened is ended, and whether that works is not the reader's
     * concern.
     */
    #[DataProvider('participantFailures')]
    public function testAnApprovalWhoseParticipantCannotBeReadChangesNothing(\Throwable $failure): void
    {
        $revoked = [];
        $provider = new class ($this->local(), $failure, $revoked) extends DelegatingProvider {
            /** @param list<string> $revoked */
            public function __construct(ProgramProviderInterface $inner, private readonly \Throwable $failure, private array &$revoked)
            {
                parent::__construct($inner);
            }

            public function exchangeLogin(#[\SensitiveParameter] string $loginToken): PairingPoll
            {
                return new PairingPoll(PairingStatus::Approved, 'the-unused-session');
            }

            public function revokeSession(string $sessionToken): void
            {
                $this->revoked[] = $sessionToken;
                throw $this->failure;
            }

            public function getParticipant(string $sessionToken): Participant
            {
                // the earlier login's own reads go through
                return str_starts_with($sessionToken, 'stub-3-') ? parent::getParticipant($sessionToken) : throw $this->failure;
            }
        };
        $app = $this->blocks($provider);
        $this->loginAs($app, 3);

        $response = $this->confirm($app);

        self::assertSame('/blocks/profil', $response->getHeaderLine('Location'));
        self::assertSame(3, $this->participantId($app));
        self::assertSame(['the-unused-session'], $revoked);
        $html = $this->profil($app);
        self::assertStringContainsString(self::EXPIRED_LINE, $html);
        self::assertStringNotContainsString(self::OUTAGE_LINE, $html);
    }

    // --- a phone that is logged in already ---

    public function testAPairedPhoneIsWarnedAndItsLoginReplaced(): void
    {
        $revoked = [];
        $provider = new class ($this->local(), $revoked) extends DelegatingProvider {
            /** @param list<string> $revoked */
            public function __construct(ProgramProviderInterface $inner, private array &$revoked)
            {
                parent::__construct($inner);
            }

            public function revokeSession(string $sessionToken): void
            {
                $this->revoked[] = $sessionToken;
                parent::revokeSession($sessionToken);
            }
        };
        $app = $this->blocks($provider);
        $this->loginAs($app, 3);

        self::assertTrue(str_contains((string) $this->request($app, 'GET', '/prihlaseni?kod=' . self::TOKEN)->getBody(), self::ALREADY_LINE));
        self::assertSame([], $revoked);

        self::assertSame('/blocks/programy/vyber', $this->confirm($app)->getHeaderLine('Location'));
        self::assertSame(['stub-3-0000000000000000'], $revoked);
        self::assertSame(1, $this->participantId($app));
    }

    public function testAFailedRevokeOfTheEarlierLoginDoesNotStopTheNewOne(): void
    {
        $app = $this->blocks(new class ($this->local()) extends DelegatingProvider {
            public function revokeSession(string $sessionToken): void
            {
                throw new ProgramUnavailableException('kissj is down');
            }
        });
        $this->loginAs($app, 3);

        self::assertSame('/blocks/programy/vyber', $this->confirm($app)->getHeaderLine('Location'));
        self::assertSame(1, $this->participantId($app));
    }

    /** Also what a reload of a confirmed address, or Back and another tap, comes to. */
    public function testAnExpiredTokenKeepsTheEarlierLogin(): void
    {
        $provider = $this->counted();
        $app = $this->blocks($provider);
        $this->loginAs($app, 3);

        $this->confirm($app, self::EXPIRED);

        self::assertSame(3, $this->participantId($app));
        self::assertSame(0, $provider->revokes);
        $html = $this->profil($app);
        self::assertStringContainsString('class="profile-who"', $html);
        self::assertStringContainsString('<p class="notice" data-key="outcome">' . self::EXPIRED_LINE . '</p>', $html);
        // a login that works takes the line away
        $this->confirm($app);
        self::assertStringNotContainsString(self::EXPIRED_LINE, $this->profil($app));
    }

    // --- a pairing under way ---

    public function testThePendingPairingGoesWithTheLogin(): void
    {
        $provider = $this->counted();
        $app = $this->blocks($provider);
        $this->request($app, 'POST', '/profil/propojit');

        $this->confirm($app);

        $token = $app->getContainer()->get(Authenticator::class)->identity()?->sessionToken;
        $poll = $this->request($app, 'GET', '/profil/propojit/stav');
        self::assertSame('{"status":"expired"}', (string) $poll->getBody());
        self::assertSame(0, $provider->pairingPolls, 'the source is not asked about it again');
        self::assertTrue($token !== null && $token === $app->getContainer()->get(Authenticator::class)->identity()?->sessionToken);
    }

    public function testAnExpiredTokenLeavesAPendingPairingWaiting(): void
    {
        $app = $this->blocks();
        $this->request($app, 'POST', '/profil/propojit');

        $this->confirm($app, self::EXPIRED);

        $html = $this->profil($app);
        self::assertStringContainsString('data-pairing-poll', $html);
        self::assertStringContainsString(self::EXPIRED_LINE, $html);
    }

    // --- refusals ---

    public function testAConfirmFromAnotherOriginIsRefused(): void
    {
        foreach ([['Sec-Fetch-Site' => 'cross-site'], ['Origin' => 'https://evil.example'], ['Origin' => 'null']] as $headers) {
            $provider = $this->counted();
            $app = $this->blocks($provider);

            $response = $this->confirm($app, headers: $headers);

            self::assertSame(403, $response->getStatusCode());
            self::assertPrivate($response);
            $body = (string) $response->getBody();
            self::assertTrue(str_contains($body, 'Přihlášení se nepodařilo. Načti stránku a zkus to znovu.'));
            self::assertFalse(str_contains($body, self::TOKEN));
            self::assertSame(0, $provider->loginExchanges);
            self::assertNull($this->participantId($app));
        }
    }

    /** One count for both ways in: three hundred logins per address in ten minutes, as before. */
    public function testTheThrottleLimitsConfirms(): void
    {
        $provider = $this->counted();
        $app = $this->blocks($provider);
        for ($i = 1; $i <= 150; $i++) {
            $this->request($app, 'POST', '/profil/propojit');
            $this->confirm($app, self::EXPIRED);
        }
        self::assertSame(150, $provider->loginExchanges);
        $_SESSION = [];

        $response = $this->confirm($app);

        self::assertSame(303, $response->getStatusCode());
        self::assertSame('/blocks/profil', $response->getHeaderLine('Location'));
        self::assertSame(150, $provider->loginExchanges, 'the 301st attempt must not reach the source');
        self::assertStringContainsString('Teď se propojuje moc lidí najednou, zkus to za chvíli.', $this->profil($app));
    }

    // --- the token is a secret ---

    public function testNoLogLineCarriesTheToken(): void
    {
        $log = new TestHandler();
        $loggers = [
            LoggerInterface::class => new Logger('test', [$log]),
            Kernel::ERRORS_LOGGER => new Logger('errors', [$log]),
        ];
        $throwing = new class ($this->local()) extends DelegatingProvider {
            public function exchangeLogin(#[\SensitiveParameter] string $loginToken): PairingPoll
            {
                // not an outage: the error handler logs this one, with its trace
                throw new \LogicException('a bug');
            }
        };
        $statuses = [];
        foreach ([$this->local(), $this->failingExchange(), $throwing] as $provider) {
            $_SESSION = [];
            $app = $this->blocks($provider, $loggers);
            $this->request($app, 'GET', '/prihlaseni?kod=' . self::TOKEN);
            $statuses[] = $this->confirm($app)->getStatusCode();
        }
        $this->confirm($this->blocks(overrides: $loggers), self::EXPIRED);

        self::assertSame([303, 303, 500], $statuses);
        self::assertNotSame([], $log->getRecords(), 'the bug was logged');
        foreach ($log->getRecords() as $record) {
            $text = $record->message . json_encode($record->context, JSON_PARTIAL_OUTPUT_ON_ERROR) . print_r(array_map(
                static fn(mixed $value): mixed => $value instanceof \Throwable ? (string) $value : $value,
                $record->context,
            ), true);
            // the first characters are enough: a trace shortens its arguments
            self::assertFalse(str_contains($text, substr(self::TOKEN, 0, 12)), 'a log line carries the token');
        }
    }

    /** An error on the confirm keeps the page's headers: a shared cache or a Referer must not have it either. */
    public function testAnErrorPageIsPrivateToo(): void
    {
        $response = $this->confirm($this->blocks(new class ($this->local()) extends DelegatingProvider {
            public function exchangeLogin(#[\SensitiveParameter] string $loginToken): PairingPoll
            {
                throw new \LogicException('a bug');
            }
        }));

        self::assertSame(500, $response->getStatusCode());
        self::assertPrivate($response);
        self::assertFalse(str_contains((string) $response->getBody(), self::TOKEN));
    }

    /**
     * What the app itself tells Sentry of the link page and of a failed exchange (the
     * transactions, their spans and the exception) has no token in it. The query and the body of
     * the request are not on these events, as the SDK reads them from the PHP globals, which a
     * test's request does not set: that they are scrubbed is ScrubberTest's.
     */
    public function testNoSentryEventCarriesTheToken(): void
    {
        $events = [];
        $options = new \Sentry\Options([
            'dsn' => 'https://key@sentry.example/1',
            'traces_sample_rate' => 1.0,
            // the defaults without the ones that set PHP's error handlers
            'default_integrations' => false,
            'integrations' => [new \Sentry\Integration\RequestIntegration()],
            'before_send' => static function (\Sentry\Event $event) use (&$events): null {
                $events[] = Scrubber::scrub($event);

                return null;
            },
            'before_send_transaction' => static function (\Sentry\Event $event) use (&$events): null {
                $events[] = Scrubber::scrub($event);

                return null;
            },
        ]);
        $previous = \Sentry\SentrySdk::getCurrentHub();
        \Sentry\SentrySdk::setCurrentHub(new \Sentry\State\Hub((new \Sentry\ClientBuilder($options))->getClient()));
        try {
            $this->request($this->blocks(), 'GET', '/prihlaseni?kod=' . self::TOKEN);
            $this->confirm($this->blocks($this->failingExchange()));
        } finally {
            \Sentry\SentrySdk::setCurrentHub($previous);
        }

        $names = array_map(static fn(\Sentry\Event $event): ?string => $event->getTransaction(), $events);
        self::assertContains('GET /prihlaseni', $names);
        self::assertContains('POST /prihlaseni', $names);
        self::assertNotSame([], array_filter($events, static fn(\Sentry\Event $event): bool => $event->getExceptions() !== []), 'the outage is reported');
        foreach ($events as $event) {
            self::assertFalse(str_contains(print_r($event, true), self::TOKEN), 'an event carries the token');
        }
    }

    // --- other events ---

    public function testAnEventWithoutProgramLandsOnProfil(): void
    {
        $app = $this->createApp('minimal', fixtureEvent: true);

        self::assertSame(200, $this->request($app, 'GET', '/prihlaseni?kod=' . self::TOKEN)->getStatusCode());
        $response = $this->confirm($app);

        self::assertSame('/minimal/profil', $response->getHeaderLine('Location'));
        self::assertStringContainsString('Jsi přihlášen', $this->profil($app));
    }
}
