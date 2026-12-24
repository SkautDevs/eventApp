<?php

declare(strict_types=1);

namespace Tests\Functional;

use App\Program\LocalProgramProvider;
use App\Program\ProgramProviderInterface;
use App\Program\Programme;
use App\Program\Section;
use App\Push\MessageRepository;
use App\Push\PushSenderInterface;
use App\Push\SubscriptionRepository;
use Psr\Clock\ClockInterface;
use Tests\FixedClock;

final class AdminNotifyTest extends AppTestCase
{
    private SpyPushSender $sender;

    private \PDO $pdo;

    private MessageRepository $messages;

    private const string STALE_FORM = 'Tento formulář už byl jednou odeslán, nebo je zastaralý';

    private const array SEND = ['title' => 'Změna', 'body' => 'Začínáme v 15:00', 'signature' => 'Lung'];

    protected function setUp(): void
    {
        parent::setUp();
        $_ENV['ADMIN_TOKEN_OBROK19'] = 'tajny-token';
        $_ENV['ADMIN_TOKEN_KORBO26'] = 'korbo-token';
        $_ENV['ADMIN_TOKEN_ROLES'] = 'roles-token';
        $_ENV['ADMIN_TOKEN_BLOCKS'] = 'blocks-token';
        $this->sender = new SpyPushSender();
        $this->pdo = self::memoryDb();
        $this->messages = new MessageRepository($this->pdo);
    }

    protected function tearDown(): void
    {
        unset($_ENV['ADMIN_TOKEN_OBROK19'], $_ENV['ADMIN_TOKEN_OBROK27'], $_ENV['ADMIN_TOKEN_KORBO26'], $_ENV['ADMIN_TOKEN_MIQUIK26'], $_ENV['ADMIN_TOKEN_ROLES'], $_ENV['ADMIN_TOKEN_BLOCKS']);
        parent::tearDown();
    }

    private function app(): \Slim\App
    {
        return $this->createApp(overrides: [PushSenderInterface::class => $this->sender, \PDO::class => $this->pdo]);
    }

    private function korbo(array $overrides = []): \Slim\App
    {
        return $this->createApp('korbo26', overrides: $overrides + [
            PushSenderInterface::class => $this->sender,
            \PDO::class => $this->pdo,
        ]);
    }

    /**
     * The `roles` fixture event: participants 1 and 2 are `ist`, 3 is `tl`, 4 is `ot`;
     * 1 and 3 are in the `orange` subcamp (Oranžový), 2 in `green` (Zelený).
     */
    private function rolesApp(array $overrides = []): \Slim\App
    {
        return $this->createApp('roles', overrides: $overrides + [
            PushSenderInterface::class => $this->sender,
            \PDO::class => $this->pdo,
        ], fixtureEvent: true);
    }

    /**
     * The roles event's local source with korbo26's programmes, so Komu has programme groups
     * beside the roles; `rolesDown` makes getRoles() fail as a kissj outage does, and
     * `rolesCalls` counts every getRoles(), failed or not; `subcampsDown`,
     * `subcampsCalls` and `namesDown` do the same for getSubcampGroups() and getSubcampNames().
     */
    private function rolesProvider(): DelegatingProvider
    {
        $roles = new LocalProgramProvider(dirname(__DIR__) . '/fixtures/events/roles/fixtures', $this->stubState);
        $korbo = new LocalProgramProvider(dirname(__DIR__, 2) . '/events/korbo26/fixtures', $this->stubState);

        return new class ($roles, $korbo) extends DelegatingProvider {
            public bool $rolesDown = false;

            public int $rolesCalls = 0;

            public bool $subcampsDown = false;

            public int $subcampsCalls = 0;

            public bool $namesDown = false;

            public function __construct(ProgramProviderInterface $roles, private readonly ProgramProviderInterface $korbo)
            {
                parent::__construct($roles);
            }

            public function getPrograms(): array
            {
                return $this->korbo->getPrograms();
            }

            public function getRoles(): array
            {
                $this->rolesCalls++;
                if ($this->rolesDown) {
                    throw new \App\Program\ProgramUnavailableException('kissj down');
                }

                return parent::getRoles();
            }

            public function getSubcampGroups(): array
            {
                $this->subcampsCalls++;
                if ($this->subcampsDown) {
                    throw new \App\Program\ProgramUnavailableException('kissj answered HTTP 404 on the subcamps endpoint');
                }

                return parent::getSubcampGroups();
            }

            public function getSubcampNames(): array
            {
                if ($this->namesDown) {
                    throw new \App\Program\ProgramUnavailableException('kissj down');
                }

                return parent::getSubcampNames();
            }
        };
    }

    /** Saves a subscription of $event, logged in as $participantId (null: not logged in). */
    private function subscribe(string $event, string $endpoint, ?int $participantId): void
    {
        (new SubscriptionRepository($this->pdo))->save(
            ['endpoint' => 'https://push.example/' . $endpoint, 'keys' => ['p256dh' => 'PK', 'auth' => 'AT']],
            $event,
            $participantId,
        );
    }

    /**
     * The Dosah table's rows, the header row first, each cell's text with its whitespace collapsed.
     *
     * @return list<list<string>>
     */
    private static function reach(string $html): array
    {
        $document = \Dom\HTMLDocument::createFromString($html, \LIBXML_NOERROR, 'UTF-8');
        $table = null;
        foreach ($document->querySelectorAll('table') as $candidate) {
            if (trim($candidate->querySelector('caption')?->textContent ?? '') === 'Dosah') {
                $table = $candidate;
            }
        }
        self::assertNotNull($table, 'the page has the Dosah table');
        $rows = [];
        foreach ($table->querySelectorAll('tr') as $row) {
            $cells = [];
            foreach ($row->querySelectorAll('th, td') as $cell) {
                $cells[] = trim((string) preg_replace('/\s+/u', ' ', $cell->textContent));
            }
            $rows[] = $cells;
        }

        return $rows;
    }

    /** Opens the shared link as an organiser does; returns the CSRF token the forms now carry. */
    private function logIn(\Slim\App $app, string $token): string
    {
        $response = $this->request($app, 'GET', '/admin/notify?token=' . $token);
        self::assertSame(303, $response->getStatusCode());

        return (string) $_SESSION[ltrim($app->getBasePath(), '/')]['csrf'];
    }

    private function nonceOnPage(\Slim\App $app): string
    {
        $html = (string) $this->request($app, 'GET', '/admin/notify')->getBody();
        self::assertSame(1, preg_match('/name="nonce" value="([0-9a-f]{32})"/', $html, $m), 'the send form carries a one-time nonce');

        return $m[1];
    }

    /** A programme participant 1 is registered for, read from the fixture rather than hardcoded. */
    private function korboProgramme(): array
    {
        $dir = dirname(__DIR__, 2) . '/events/korbo26/fixtures';
        $id = json_decode((string) file_get_contents($dir . '/registered.json'), true)['1'][0];
        foreach (json_decode((string) file_get_contents($dir . '/programs.json'), true) as $programme) {
            if ($programme['id'] === $id) {
                return $programme;
            }
        }
        self::fail('fixture programme not found');
    }

    public function testTheLinkLogsTheBrowserInAndRedirectsToTheBareUrl(): void
    {
        $app = $this->app();

        $response = $this->request($app, 'GET', '/admin/notify?token=tajny-token');

        self::assertSame(303, $response->getStatusCode());
        self::assertSame('/obrok19/admin/notify', $response->getHeaderLine('Location'));
        $page = $this->request($app, 'GET', '/admin/notify');
        self::assertSame(200, $page->getStatusCode());
        self::assertStringContainsString('Odeslat notifikaci', (string) $page->getBody());
    }

    public function testTheBareUrlWithoutTheFlagIs403(): void
    {
        self::assertSame(403, $this->request($this->app(), 'GET', '/admin/notify')->getStatusCode());
    }

    public function testTheFormCarriesACsrfFieldAndNoToken(): void
    {
        $app = $this->app();
        $csrf = $this->logIn($app, 'tajny-token');

        $html = (string) $this->request($app, 'GET', '/admin/notify')->getBody();

        self::assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $csrf);
        self::assertStringContainsString('name="csrf" value="' . $csrf . '"', $html);
        self::assertStringNotContainsString('name="token"', $html);
        self::assertStringNotContainsString('tajny-token', $html);
    }

    public function testAWrongTokenIs403AndFlagsNothing(): void
    {
        $app = $this->app();

        self::assertSame(403, $this->request($app, 'GET', '/admin/notify?token=spatny')->getStatusCode());
        self::assertArrayNotHasKey('admin', $_SESSION['obrok19'] ?? []);
        self::assertSame(403, $this->request($app, 'GET', '/admin/notify')->getStatusCode());
    }

    public function testAPostWithoutCsrfIs403AndNothingIsSent(): void
    {
        $app = $this->app();
        $this->logIn($app, 'tajny-token');

        $response = $this->request($app, 'POST', '/admin/notify', self::SEND);

        self::assertSame(403, $response->getStatusCode());
        self::assertSame([], $this->sender->calls);
    }

    public function testAPostWithTheWrongCsrfIs403AndNothingIsSent(): void
    {
        $app = $this->app();
        $this->logIn($app, 'tajny-token');

        $response = $this->request($app, 'POST', '/admin/notify', self::SEND + ['csrf' => str_repeat('0', 32)]);

        self::assertSame(403, $response->getStatusCode());
        self::assertSame([], $this->sender->calls);
    }

    public function testReopeningTheLinkKeepsTheCsrfTokenOfTheFormAlreadyOpen(): void
    {
        $app = $this->app();
        $this->logIn($app, 'tajny-token');
        $first = $this->csrfOnPage($app);

        $this->logIn($app, 'tajny-token');
        $second = $this->csrfOnPage($app);

        self::assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $first);
        self::assertSame($first, $second);
        $response = $this->request($app, 'POST', '/admin/notify', self::SEND + ['csrf' => $first, 'target' => '', 'nonce' => $this->nonceOnPage($app)]);
        self::assertSame(303, $response->getStatusCode());
        self::assertCount(1, $this->sender->calls);
    }

    public function testAMalformedCsrfInTheSessionIsReplacedOnTheHop(): void
    {
        $app = $this->app();
        $_SESSION['obrok19'] = ['csrf' => 'abc'];

        $csrf = $this->logIn($app, 'tajny-token');

        self::assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $csrf);
    }

    public function testARefusedSendEchoesTheMessageOnAnExpiredLinkPage(): void
    {
        $app = $this->korbo();
        $csrf = $this->logIn($app, 'korbo-token');
        $_SESSION['korbo26']['admin']['since'] = time() - 86400;

        $response = $this->request($app, 'POST', '/admin/notify', [
            'title' => 'Bouřka <b>', 'body' => 'Schovejte se & čekejte', 'signature' => 'Lung', 'target' => '', 'csrf' => $csrf,
        ]);

        self::assertSame(403, $response->getStatusCode());
        self::assertSame('no-store', $response->getHeaderLine('Cache-Control'));
        self::assertSame('no-referrer', $response->getHeaderLine('Referrer-Policy'));
        $html = (string) $response->getBody();
        self::assertStringContainsString('Odkaz vypršel. Otevři prosím sdílený odkaz znovu.', $html);
        self::assertStringContainsString('Tvoje zpráva (zkopíruj si ji):', $html);
        self::assertStringContainsString('Bouřka &lt;b&gt;', $html);
        self::assertStringNotContainsString('Bouřka <b>', $html);
        self::assertStringContainsString('Schovejte se &amp; čekejte', $html);
        self::assertStringNotContainsString('name="csrf"', $html);
        self::assertSame([], $this->sender->calls);
    }

    public function testASendWithoutAnySessionShowsTheExpiredLinkPage(): void
    {
        $response = $this->request($this->app(), 'POST', '/admin/notify', self::SEND + ['csrf' => 'abc']);

        self::assertSame(403, $response->getStatusCode());
        $html = (string) $response->getBody();
        self::assertStringContainsString('Odkaz vypršel. Otevři prosím sdílený odkaz znovu.', $html);
        self::assertStringContainsString('Změna', $html);
        self::assertStringContainsString('Začínáme v 15:00', $html);
    }

    public function testACsrfMismatchShowsTheExpiredLinkPageWithTheMessage(): void
    {
        $app = $this->app();
        $this->logIn($app, 'tajny-token');

        $response = $this->request($app, 'POST', '/admin/notify', self::SEND + ['csrf' => str_repeat('0', 32)]);

        self::assertSame(403, $response->getStatusCode());
        self::assertSame('no-store', $response->getHeaderLine('Cache-Control'));
        self::assertSame('no-referrer', $response->getHeaderLine('Referrer-Policy'));
        $html = (string) $response->getBody();
        self::assertStringContainsString('Odkaz vypršel. Otevři prosím sdílený odkaz znovu.', $html);
        self::assertStringContainsString('Tvoje zpráva (zkopíruj si ji):', $html);
        self::assertStringContainsString('Začínáme v 15:00', $html);
        self::assertSame([], $this->sender->calls);
    }

    public function testARefusedHideShowsTheExpiredLinkPageWithoutAnEcho(): void
    {
        $id = $this->messages->add(event: 'obrok19', programmeId: null, role: null, subcamp: null, pending: null, targetLabel: 'Všem', title: 'T', body: 'B', signature: 'Lung', sent: 1, removed: 0, unreached: null);

        $response = $this->request($this->app(), 'POST', '/admin/notify/' . $id . '/hidden', ['csrf' => 'abc', 'hidden' => '1', 'signature' => 'Lung']);

        self::assertSame(403, $response->getStatusCode());
        self::assertSame('no-store', $response->getHeaderLine('Cache-Control'));
        self::assertSame('no-referrer', $response->getHeaderLine('Referrer-Policy'));
        $html = (string) $response->getBody();
        self::assertStringContainsString('Odkaz vypršel. Otevři prosím sdílený odkaz znovu.', $html);
        self::assertStringNotContainsString('Tvoje zpráva', $html);
    }

    /** The CSRF token the rendered admin page carries in its send form. */
    private function csrfOnPage(\Slim\App $app): string
    {
        $html = (string) $this->request($app, 'GET', '/admin/notify')->getBody();
        self::assertSame(1, preg_match('/name="csrf" value="([^"]*)"/', $html, $m));

        return $m[1];
    }

    public function testAPostWithoutTheFlagIs403(): void
    {
        $_SESSION['obrok19'] = ['csrf' => 'abc'];

        $response = $this->request($this->app(), 'POST', '/admin/notify', self::SEND + ['csrf' => 'abc']);

        self::assertSame(403, $response->getStatusCode());
        self::assertSame([], $this->sender->calls);
    }

    public function testAFlagOlderThanADayIs403(): void
    {
        $app = $this->korbo();
        $csrf = $this->logIn($app, 'korbo-token');
        $_SESSION['korbo26']['admin']['since'] = time() - 86400;

        self::assertSame(403, $this->request($app, 'GET', '/admin/notify')->getStatusCode());
        self::assertSame(403, $this->request($app, 'POST', '/admin/notify', self::SEND + ['csrf' => $csrf, 'target' => ''])->getStatusCode());
        self::assertSame([], $this->sender->calls);

        $_SESSION['korbo26']['admin']['since'] = time() - 86000;
        self::assertSame(200, $this->request($app, 'GET', '/admin/notify')->getStatusCode());
    }

    /** @return iterable<string, array{mixed}> */
    public static function malformedFlags(): iterable
    {
        yield 'since as a string' => [['since' => (string) time()]];
        yield 'a bare true' => [true];
        yield 'since missing' => [[]];
        yield 'since null' => [['since' => null]];
        yield 'since in the future' => [['since' => time() + 3600]];
    }

    /** Review Focus 4 */
    #[\PHPUnit\Framework\Attributes\DataProvider('malformedFlags')]
    public function testAMalformedFlagIs403(mixed $flag): void
    {
        $_SESSION['korbo26'] = ['admin' => $flag, 'csrf' => 'abc'];
        $app = $this->korbo();

        self::assertSame(403, $this->request($app, 'GET', '/admin/notify')->getStatusCode());
        self::assertSame(403, $this->request($app, 'POST', '/admin/notify', self::SEND + ['csrf' => 'abc', 'target' => ''])->getStatusCode());
        self::assertSame([], $this->sender->calls);
    }

    public function testMissingAdminTokenConfigIs403(): void
    {
        $_ENV['ADMIN_TOKEN_OBROK19'] = '';

        self::assertSame(403, $this->request($this->app(), 'GET', '/admin/notify?token=')->getStatusCode());
    }

    public function testUnsetAdminTokenConfigIs403(): void
    {
        unset($_ENV['ADMIN_TOKEN_OBROK19']);

        self::assertSame(403, $this->request($this->app(), 'GET', '/admin/notify?token=')->getStatusCode());
    }

    public function testAFlagStopsWorkingWhenTheTokenIsRemovedFromTheConfig(): void
    {
        $this->logIn($this->app(), 'tajny-token');
        $_ENV['ADMIN_TOKEN_OBROK19'] = '';

        // an app reads its environment once, when it is built, as a request does in production;
        // the session is shared under the CLI, so the login carries over
        self::assertSame(403, $this->request($this->app(), 'GET', '/admin/notify')->getStatusCode());
    }

    public function testALoggedInSessionSends(): void
    {
        $app = $this->app();
        $csrf = $this->logIn($app, 'tajny-token');

        $response = $this->request($app, 'POST', '/admin/notify', [
            'csrf' => $csrf, 'title' => 'Zmena programu', 'body' => 'Koncert na stagi!', 'signature' => 'Lung', 'nonce' => $this->nonceOnPage($app),
        ]);

        self::assertSame(303, $response->getStatusCode());
        self::assertSame('/obrok19/admin/notify', $response->getHeaderLine('Location'));
        self::assertCount(1, $this->sender->calls);
        self::assertSame('Zmena programu', $this->sender->calls[0][0]);
        self::assertSame('obrok19', $this->sender->calls[0][3]);
    }

    public function testOneEventsTokenDoesNotOpenAnother(): void
    {
        $_ENV['ADMIN_TOKEN_OBROK27'] = 'other-token';

        self::assertSame(403, $this->request($this->app(), 'GET', '/admin/notify?token=other-token')->getStatusCode());
    }

    public function testOneEventsFlagDoesNotOpenAnother(): void
    {
        $this->logIn($this->korbo(), 'korbo-token');

        self::assertSame(403, $this->request($this->app(), 'GET', '/admin/notify')->getStatusCode());
    }

    /** @return iterable<string, array{string}> */
    public static function eventsWithPush(): iterable
    {
        yield 'korbo26' => ['korbo26'];
        yield 'miquik26' => ['miquik26'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('eventsWithPush')]
    public function testTheEventSendsToItsOwnSubscribers(string $slug): void
    {
        $_ENV['ADMIN_TOKEN_' . strtoupper($slug)] = 'event-token';
        $app = $this->createApp($slug, overrides: [PushSenderInterface::class => $this->sender]);
        $csrf = $this->logIn($app, 'event-token');

        $response = $this->request($app, 'POST', '/admin/notify', [
            'csrf' => $csrf, 'title' => 'Zmena programu', 'body' => 'Koncert na stagi!', 'signature' => 'Lung', 'nonce' => $this->nonceOnPage($app),
        ]);

        self::assertSame(303, $response->getStatusCode());
        self::assertSame($slug, $this->sender->calls[0][3]);
    }

    public function testAnEventWideSendIsLoggedAndLinksToNews(): void
    {
        $app = $this->korbo();
        $csrf = $this->logIn($app, 'korbo-token');

        $response = $this->request($app, 'POST', '/admin/notify', self::SEND + ['target' => '', 'csrf' => $csrf, 'nonce' => $this->nonceOnPage($app)]);

        self::assertSame(303, $response->getStatusCode());
        self::assertNull($this->sender->calls[0][5]);
        self::assertSame('/korbo26/nastenka', $this->sender->calls[0][4]);
        self::assertCount(10, $this->sender->calls[0]);
        self::assertNull($this->sender->calls[0][6], 'a message for everyone names no programme');
        self::assertNull($this->sender->calls[0][7], 'nor a role');
        self::assertNull($this->sender->calls[0][8], 'nor a subcamp');
        self::assertNull($this->sender->calls[0][9], 'nor a reminder');
        $logged = $this->messages->page('korbo26', 1)[0];
        self::assertSame(['Změna', 'Lung', null, 'Všem'], [$logged->title, $logged->signature, $logged->programmeId, $logged->targetLabel]);
        self::assertNull($logged->unreached);
        $html = (string) $this->request($app, 'GET', '/admin/notify')->getBody();
        self::assertStringContainsString('Odesláno: 2', $html);
        self::assertStringNotContainsString('bez notifikací', $html);
        // the form comes back empty except Podpis
        self::assertStringContainsString('value="Lung"', $html);
        self::assertStringNotContainsString('value="Změna"', $html);
    }

    public function testAProgrammeSendReachesOnlyItsRegisteredParticipants(): void
    {
        $programme = $this->korboProgramme();
        $app = $this->korbo();
        $csrf = $this->logIn($app, 'korbo-token');

        $response = $this->request($app, 'POST', '/admin/notify', self::SEND + ['target' => (string) $programme['id'], 'csrf' => $csrf, 'nonce' => $this->nonceOnPage($app)]);

        self::assertSame(303, $response->getStatusCode());
        self::assertContains(1, $this->sender->calls[0][5]);
        self::assertSame(sprintf('/korbo26/programy#section-%d-program-%d', $programme['section']['id'], $programme['id']), $this->sender->calls[0][4]);
        self::assertCount(10, $this->sender->calls[0]);
        self::assertSame($programme['id'], $this->sender->calls[0][6], 'the payload names the programme');
        self::assertNull($this->sender->calls[0][7], 'a programme send names no role');
        self::assertNull($this->sender->calls[0][8], 'nor a subcamp');
        self::assertNull($this->sender->calls[0][9], 'nor a reminder');
        $logged = $this->messages->page('korbo26', 1)[0];
        self::assertSame($programme['id'], $logged->programmeId);
        self::assertSame($programme['name'], $logged->targetLabel);
        // the in-memory subscription store is empty, so every registered participant is unreached
        self::assertSame(count($this->sender->calls[0][5]), $logged->unreached);
    }

    public function testAProgrammeSendCountsItsUnreachedAsAdresati(): void
    {
        $programme = $this->korboProgramme();
        $app = $this->korbo();
        $csrf = $this->logIn($app, 'korbo-token');

        $this->request($app, 'POST', '/admin/notify', self::SEND + ['target' => (string) $programme['id'], 'csrf' => $csrf, 'nonce' => $this->nonceOnPage($app)]);

        $unreached = count($this->sender->calls[0][5]);
        $html = (string) $this->request($app, 'GET', '/admin/notify')->getBody();
        self::assertMatchesRegularExpression('#<strong>Odesláno: 2</strong>[^<]*, adresátů bez notifikací: ' . $unreached . '</p>#', $html);
        self::assertStringContainsString('odstraněno neplatných odběrů: 1, adresátů bez notifikací: ' . $unreached . '</p>', $html, 'the log entry too');
        self::assertStringNotContainsString('přihlášených bez notifikací', $html);
    }

    public function testTheResultIsShownOnceAfterTheRedirectAndARefreshSendsNothing(): void
    {
        $app = $this->korbo();
        $csrf = $this->logIn($app, 'korbo-token');

        $post = $this->request($app, 'POST', '/admin/notify', self::SEND + ['target' => '', 'csrf' => $csrf, 'nonce' => $this->nonceOnPage($app)]);
        self::assertSame(303, $post->getStatusCode());
        self::assertSame('/korbo26/admin/notify', $post->getHeaderLine('Location'));

        $first = (string) $this->request($app, 'GET', '/admin/notify')->getBody();
        // the result line is the <strong> one; the log below carries the same numbers in plain text
        self::assertStringContainsString('<strong>Odesláno: 2</strong>', $first);
        self::assertStringContainsString('value="Lung"', $first);

        $second = (string) $this->request($app, 'GET', '/admin/notify')->getBody();
        self::assertStringNotContainsString('<strong>Odesláno: 2</strong>', $second);
        self::assertStringContainsString('Odesláno: 2', $second);
        self::assertStringNotContainsString('value="Lung"', $second);
        self::assertCount(1, $this->sender->calls);
        self::assertSame(1, $this->messages->count('korbo26'));
    }

    public function testAForgedProgrammeIsRejectedAndNothingIsSentOrLogged(): void
    {
        $app = $this->korbo();
        $csrf = $this->logIn($app, 'korbo-token');

        $response = $this->request($app, 'POST', '/admin/notify', self::SEND + ['target' => '999999', 'csrf' => $csrf]);

        self::assertSame(422, $response->getStatusCode());
        self::assertStringContainsString('Vybraný program neexistuje.', (string) $response->getBody());
        self::assertSame([], $this->sender->calls);
        self::assertSame(0, $this->messages->count('korbo26'));
    }

    /** An array is not "everyone": the target reads as 'Array', a programme that does not exist. */
    public function testAnArrayTargetIsRejectedAsAForgedProgramme(): void
    {
        $app = $this->korbo();
        $csrf = $this->logIn($app, 'korbo-token');

        $response = @$this->request($app, 'POST', '/admin/notify', self::SEND + ['target' => ['1'], 'csrf' => $csrf]);

        self::assertSame(422, $response->getStatusCode());
        self::assertStringContainsString('Vybraný program neexistuje.', (string) $response->getBody());
        self::assertSame([], $this->sender->calls);
        self::assertSame(0, $this->messages->count('korbo26'));
    }

    public function testTheLimitsAreEnforcedAndTheTextIsKept(): void
    {
        $app = $this->korbo();
        $csrf = $this->logIn($app, 'korbo-token');

        $response = $this->request($app, 'POST', '/admin/notify', ['title' => str_repeat('a', 61), 'target' => '', 'csrf' => $csrf] + self::SEND);

        self::assertSame(422, $response->getStatusCode());
        $html = (string) $response->getBody();
        self::assertStringContainsString('Titulek je povinný a smí mít nejvýš 60 znaků.', $html);
        self::assertStringNotContainsString('Zpráva je povinná', $html);
        self::assertMatchesRegularExpression('~<textarea[^>]*name="body"[^>]*>Začínáme v 15:00</textarea>~', $html);
        self::assertStringContainsString('value="' . str_repeat('a', 61) . '"', $html);
        self::assertSame([], $this->sender->calls);
        self::assertSame(0, $this->messages->count('korbo26'));
    }

    public function testPodpisIsRequired(): void
    {
        $app = $this->korbo();
        $csrf = $this->logIn($app, 'korbo-token');

        $response = $this->request($app, 'POST', '/admin/notify', ['signature' => '', 'target' => '', 'csrf' => $csrf] + self::SEND);

        self::assertSame(422, $response->getStatusCode());
        self::assertStringContainsString('Podpis je povinný a smí mít nejvýš 40 znaků.', (string) $response->getBody());
        self::assertSame([], $this->sender->calls);
    }

    public function testKissjFailingToListParticipantsSendsNothing(): void
    {
        $stub = new \App\Program\LocalProgramProvider(dirname(__DIR__, 2) . '/events/korbo26/fixtures', $this->stubState);
        $provider = new class ($stub) implements \App\Program\ProgramProviderInterface {
            public function __construct(private readonly \App\Program\LocalProgramProvider $stub) {}

            public function getPrograms(): array
            {
                return $this->stub->getPrograms();
            }

            public function getSections(): array
            {
                return $this->stub->getSections();
            }

            public function getPlaces(): array
            {
                return [];
            }

            public function getRegistrationWindow(): \App\Program\RegistrationWindow
            {
                return $this->stub->getRegistrationWindow();
            }

            public function getParticipant(string $sessionToken): \App\Program\Participant
            {
                return $this->stub->getParticipant($sessionToken);
            }

            public function getParticipantIdsForProgramme(int $programmeId): array
            {
                throw new \App\Program\ProgramUnavailableException('down');
            }

            public function getRoles(): array
            {
                return [];
            }

            public function getSubcampNames(): array
            {
                return [];
            }

            public function getSubcampGroups(): array
            {
                return [];
            }

            public function getPendingDeals(): array
            {
                return [];
            }

            public function getEnrolments(): array
            {
                return [];
            }

            public function getOccupancy(): array
            {
                return [];
            }

            public function startPairing(string $deviceId): \App\Program\Pairing
            {
                return $this->stub->startPairing($deviceId);
            }

            public function pollPairing(string $deviceCode): \App\Program\PairingPoll
            {
                return $this->stub->pollPairing($deviceCode);
            }

            public function exchangeLogin(#[\SensitiveParameter] string $loginToken): \App\Program\PairingPoll
            {
                return $this->stub->exchangeLogin($loginToken);
            }

            public function register(string $sessionToken, int $programmeId): void
            {
                $this->stub->register($sessionToken, $programmeId);
            }

            public function unregister(string $sessionToken, int $programmeId): void
            {
                $this->stub->unregister($sessionToken, $programmeId);
            }

            public function swap(string $sessionToken, int $programmeId, array $withdrawFrom): void
            {
                throw new \LogicException('not used by this test');
            }

            public function revokeSession(string $sessionToken): void
            {
                $this->stub->revokeSession($sessionToken);
            }
        };
        $programme = $this->korboProgramme();
        $app = $this->korbo([\App\Program\ProgramProviderInterface::class => $provider]);
        $csrf = $this->logIn($app, 'korbo-token');

        $response = $this->request($app, 'POST', '/admin/notify', self::SEND + ['target' => (string) $programme['id'], 'csrf' => $csrf]);

        self::assertSame(502, $response->getStatusCode());
        $html = (string) $response->getBody();
        self::assertStringContainsString('Nepodařilo se načíst přihlášené z KissJ, nic nebylo odesláno.', $html);
        self::assertStringContainsString('Začínáme v 15:00</textarea>', $html);
        self::assertSame([], $this->sender->calls);
        self::assertSame(0, $this->messages->count('korbo26'));
    }

    public function testAProgrammeOutageLeavesOnlyEveryone(): void
    {
        $provider = new ThrowingProgramProvider(
            programsException: new \App\Program\ProgramUnavailableException('down'),
        );
        $app = $this->korbo([\App\Program\ProgramProviderInterface::class => $provider]);
        $csrf = $this->logIn($app, 'korbo-token');

        $html = (string) $this->request($app, 'GET', '/admin/notify')->getBody();
        self::assertStringContainsString('Programy se nepodařilo načíst, lze poslat jen všem.', $html);
        self::assertStringNotContainsString('<optgroup', $html);

        $response = $this->request($app, 'POST', '/admin/notify', self::SEND + ['target' => '1', 'csrf' => $csrf]);
        self::assertSame(422, $response->getStatusCode());
        self::assertStringContainsString('Vybraný program neexistuje.', (string) $response->getBody());
        self::assertSame([], $this->sender->calls);
    }

    public function testTheProgrammePickerListsTheEventsProgrammes(): void
    {
        $app = $this->korbo();
        $this->logIn($app, 'korbo-token');

        $html = (string) $this->request($app, 'GET', '/admin/notify')->getBody();

        self::assertStringContainsString('<optgroup', $html);
        self::assertStringContainsString('<option value="">Všem</option>', $html);
        self::assertStringContainsString(htmlspecialchars($this->korboProgramme()['name']), $html);
        // korbo26 opens on Wednesday 16. 9. 2026 with Volejbal at 08:00
        self::assertStringContainsString('label="středa 16. 9."', $html);
        self::assertStringContainsString('08:00 Volejbal – Volejbalové hřiště', $html);
    }

    /**
     * No fixture has a programme without a start in an event with push, so the picker's rule
     * for one is pinned here: it is listed first (an empty start sorts before every date),
     * under the day of the injected clock's now (never the real time), and the place follows
     * a dash only when there is one.
     */
    public function testAProgrammeWithoutAStartIsOfferedUnderTodayAndSortedFirst(): void
    {
        $clock = new FixedClock(new \DateTimeImmutable('2027-05-21 10:00:00', new \DateTimeZone('Europe/Prague')));
        $provider = $this->providerWith([
            ['id' => 9, 'name' => 'Bez času', 'section' => ['id' => 1], 'start' => ['date' => ''], 'end' => ['date' => ''], 'lector' => null, 'location' => null, 'perex' => null, 'tools' => null, 'preregistered' => false],
            ['id' => 4, 'name' => 'Lanovka', 'section' => ['id' => 1], 'start' => ['date' => '2027-05-22 09:00:00'], 'end' => ['date' => '2027-05-22 12:00:00'], 'lector' => null, 'location' => 'Žlutý les', 'perex' => null, 'tools' => null, 'preregistered' => false],
        ]);
        $app = $this->korbo([ProgramProviderInterface::class => $provider, ClockInterface::class => $clock]);
        $this->logIn($app, 'korbo-token');
        $html = (string) $this->request($app, 'GET', '/admin/notify')->getBody();

        self::assertLessThan(strpos($html, 'Lanovka'), strpos($html, 'Bez času'));
        self::assertMatchesRegularExpression('#<optgroup label="pátek 21\. 5\.">\s*<option value="9">10:00 Bez času</option>#', $html);
        self::assertStringContainsString('<optgroup label="sobota 22. 5.">', $html);
        self::assertStringContainsString('09:00 Lanovka – Žlutý les', $html);
    }

    private const string OPEN_HELP = 'Zpráva k programu bez zápisu je hlavně v jeho detailu. Upozornění dostanou jen ti, kdo ho mají mezi svými programy.';

    /** A message to one is pushed to the few it was assigned to, or to nobody: Komu says which they are, the log keeps the name. */
    public function testAnOpenProgrammeIsMarkedInKomuAndExplained(): void
    {
        $app = $this->blocksApp();
        $csrf = $this->logIn($app, 'blocks-token');

        $html = (string) $this->request($app, 'GET', '/admin/notify')->getBody();

        self::assertStringContainsString('<option value="30">09:00 Koupání – Louka (bez zápisu)</option>', $html);
        self::assertStringContainsString('<option value="10">09:00 Lezení – Louka</option>', $html);
        self::assertSame(1, substr_count($html, '(bez zápisu)'));
        self::assertMatchesRegularExpression('#<select id="target" name="target" aria-describedby="target-help">.*</select>\s*<p class="notify-help" id="target-help">' . preg_quote(self::OPEN_HELP, '#') . '</p>#s', $html);

        $this->request($app, 'POST', '/admin/notify', self::SEND + ['target' => '30', 'csrf' => $csrf, 'nonce' => $this->nonceOnPage($app)]);
        self::assertSame('Koupání', $this->messages->page('blocks', 1)[0]->targetLabel);
    }

    public function testWithoutAnOpenProgrammeKomuExplainsNothing(): void
    {
        $app = $this->korbo([ProgramProviderInterface::class => $this->providerWith([
            ['id' => 4, 'name' => 'Lanovka', 'section' => ['id' => 1], 'start' => ['date' => '2027-05-22 09:00:00'], 'end' => ['date' => '2027-05-22 12:00:00'], 'location' => 'Žlutý les'],
        ])]);
        $this->logIn($app, 'korbo-token');

        $html = (string) $this->request($app, 'GET', '/admin/notify')->getBody();

        self::assertStringContainsString('<option value="4">09:00 Lanovka – Žlutý les</option>', $html);
        self::assertStringNotContainsString('(bez zápisu)', $html);
        self::assertStringNotContainsString('target-help', $html);
    }

    /** The local korbo26 provider, with these rows as its programme list. */
    private function providerWith(array $rows): ProgramProviderInterface
    {
        return new class (new LocalProgramProvider(dirname(__DIR__, 2) . '/events/korbo26/fixtures', $this->stubState), $rows) extends DelegatingProvider {
            public function __construct(ProgramProviderInterface $inner, private readonly array $rows)
            {
                parent::__construct($inner);
            }

            public function getPrograms(): array
            {
                return array_map(static fn(array $row): Programme => Programme::fromArray($row) ?? throw new \LogicException('not a programme row'), $this->rows);
            }
        };
    }

    public function testTheLogPagesByFifty(): void
    {
        for ($i = 1; $i <= 51; $i++) {
            $this->messages->add(event: 'korbo26', programmeId: null, role: null, subcamp: null, pending: null, targetLabel: 'Všem', title: 'Zpráva č. ' . $i . '.', body: 'text', signature: 'Lung', sent: 1, removed: 0, unreached: null);
        }
        $app = $this->korbo();
        $this->logIn($app, 'korbo-token');

        $first = (string) $this->request($app, 'GET', '/admin/notify')->getBody();
        self::assertStringContainsString('Starší', $first);
        self::assertStringContainsString('href="/korbo26/admin/notify?page=2"', $first);
        self::assertStringNotContainsString('token=', $first);
        self::assertStringContainsString('Zpráva č. 51.', $first);
        self::assertStringNotContainsString('Zpráva č. 1.', $first);
        self::assertStringNotContainsString('Novější', $first);
        self::assertMatchesRegularExpression('/<a class="btn" href="[^"]*page=2[^"]*">Starší<\/a>/', $first);

        $second = (string) $this->request($app, 'GET', '/admin/notify?page=2')->getBody();
        self::assertStringContainsString('Zpráva č. 1.', $second);
        self::assertStringNotContainsString('Zpráva č. 2.', $second);
        self::assertStringContainsString('Novější', $second);
        self::assertStringNotContainsString('Starší', $second);
        self::assertMatchesRegularExpression('/<a class="btn" href="[^"]*">Novější<\/a>/', $second);
    }

    public function testHidingIsRecordedAndReversible(): void
    {
        $id = $this->messages->add(event: 'korbo26', programmeId: null, role: null, subcamp: null, pending: null, targetLabel: 'Všem', title: 'Změna', body: 'text', signature: 'Lung', sent: 1, removed: 0, unreached: null);
        $app = $this->korbo();
        $csrf = $this->logIn($app, 'korbo-token');

        $hide = $this->request($app, 'POST', '/admin/notify/' . $id . '/hidden', ['csrf' => $csrf, 'hidden' => '1', 'signature' => 'Jana', 'page' => '1']);
        self::assertSame(303, $hide->getStatusCode());
        self::assertSame('/korbo26/admin/notify?page=1', $hide->getHeaderLine('Location'));
        self::assertSame([], $this->messages->visible('korbo26'));

        $html = (string) $this->request($app, 'GET', '/admin/notify')->getBody();
        self::assertStringContainsString('Zobrazit na Nástěnce', $html);
        self::assertStringContainsString('Skryto z Nástěnky (Jana', $html);

        $show = $this->request($app, 'POST', '/admin/notify/' . $id . '/hidden', ['csrf' => $csrf, 'hidden' => '0', 'signature' => 'Petr']);
        self::assertSame(303, $show->getStatusCode());
        self::assertCount(1, $this->messages->visible('korbo26'));
        $html = (string) $this->request($app, 'GET', '/admin/notify')->getBody();
        self::assertStringContainsString('Znovu zobrazeno (Petr', $html);
        self::assertStringContainsString('Skrýt z Nástěnky', $html);
    }

    public function testHidingNeedsAPodpis(): void
    {
        $id = $this->messages->add(event: 'korbo26', programmeId: null, role: null, subcamp: null, pending: null, targetLabel: 'Všem', title: 'Změna', body: 'text', signature: 'Lung', sent: 1, removed: 0, unreached: null);
        $app = $this->korbo();
        $csrf = $this->logIn($app, 'korbo-token');

        $response = $this->request($app, 'POST', '/admin/notify/' . $id . '/hidden', ['csrf' => $csrf, 'hidden' => '1', 'signature' => '']);

        self::assertSame(422, $response->getStatusCode());
        self::assertStringContainsString('Podpis je povinný a smí mít nejvýš 40 znaků.', (string) $response->getBody());
        self::assertCount(1, $this->messages->visible('korbo26'));
    }

    public function testHidingNeedsTheSessionAndTheEventsOwnMessage(): void
    {
        $id = $this->messages->add(event: 'korbo26', programmeId: null, role: null, subcamp: null, pending: null, targetLabel: 'Všem', title: 'Změna', body: 'text', signature: 'Lung', sent: 1, removed: 0, unreached: null);
        $app = $this->korbo();
        $csrf = $this->logIn($app, 'korbo-token');

        $forged = $this->request($app, 'POST', '/admin/notify/' . $id . '/hidden', ['csrf' => 'spatny', 'hidden' => '1', 'signature' => 'Jana']);
        self::assertSame(403, $forged->getStatusCode());
        self::assertCount(1, $this->messages->visible('korbo26'));

        $foreign = $this->messages->add(event: 'obrok27', programmeId: null, role: null, subcamp: null, pending: null, targetLabel: 'Všem', title: 'Cizí', body: 'text', signature: 'Lung', sent: 1, removed: 0, unreached: null);
        $response = $this->request($app, 'POST', '/admin/notify/' . $foreign . '/hidden', ['csrf' => $csrf, 'hidden' => '1', 'signature' => 'Jana']);
        self::assertSame(404, $response->getStatusCode());
        self::assertCount(1, $this->messages->visible('obrok27'));
    }

    public function testARoleMessageInTheLogIsMarkedAsARole(): void
    {
        $this->messages->add(event: 'korbo26', programmeId: null, role: 'ist', subcamp: null, pending: null, targetLabel: 'IST', title: 'Pro IST', body: 'text', signature: 'Lung', sent: 1, removed: 0, unreached: 0);
        $this->messages->add(event: 'korbo26', programmeId: 5, role: null, subcamp: null, pending: null, targetLabel: 'Volejbal', title: 'Pro volejbal', body: 'text', signature: 'Lung', sent: 1, removed: 0, unreached: 0);
        $app = $this->korbo();
        $this->logIn($app, 'korbo-token');

        $html = (string) $this->request($app, 'GET', '/admin/notify')->getBody();

        self::assertMatchesRegularExpression('#</strong> · Role: IST</p>#', $html);
        self::assertMatchesRegularExpression('#</strong> · Volejbal</p>#', $html, 'a programme keeps its bare name');
    }

    public function testMarkupInTheLogIsShownAsText(): void
    {
        $this->messages->add(event: 'korbo26', programmeId: null, role: null, subcamp: null, pending: null, targetLabel: 'Všem', title: '<b>x</b>', body: 'text', signature: 'Lung', sent: 1, removed: 0, unreached: null);
        $app = $this->korbo();
        $this->logIn($app, 'korbo-token');

        $html = (string) $this->request($app, 'GET', '/admin/notify')->getBody();

        self::assertStringContainsString('&lt;b&gt;x&lt;/b&gt;', $html);
        self::assertStringNotContainsString('<b>x</b>', $html);
    }

    public function testTheAdminResponsesAreNotCachedNorReferred(): void
    {
        $app = $this->korbo();
        $denied = $this->request($app, 'GET', '/admin/notify');
        $redirect = $this->request($app, 'GET', '/admin/notify?token=korbo-token');
        $csrf = (string) $_SESSION['korbo26']['csrf'];
        $page = $this->request($app, 'GET', '/admin/notify');
        $sent = $this->request($app, 'POST', '/admin/notify', self::SEND + ['target' => '', 'csrf' => $csrf, 'nonce' => $this->nonceOnPage($app)]);

        foreach (['403 denial' => $denied, 'token redirect' => $redirect, 'page' => $page, 'send redirect' => $sent] as $what => $response) {
            self::assertSame('no-store', $response->getHeaderLine('Cache-Control'), $what);
            self::assertSame('no-referrer', $response->getHeaderLine('Referrer-Policy'), $what);
        }
        $news = $this->request($app, 'GET', '/nastenka');
        self::assertSame('same-origin', $news->getHeaderLine('Referrer-Policy'));
        self::assertNotSame('no-store', $news->getHeaderLine('Cache-Control'));
    }

    public function testASendWritesOneLogLineWithoutItsText(): void
    {
        $log = new \Monolog\Handler\TestHandler();
        $app = $this->korbo([\Psr\Log\LoggerInterface::class => new \Monolog\Logger('eventapp', [$log])]);
        $csrf = $this->logIn($app, 'korbo-token');
        $programme = $this->korboProgramme();

        $this->request($app, 'POST', '/admin/notify', self::SEND + ['target' => (string) $programme['id'], 'csrf' => $csrf, 'nonce' => $this->nonceOnPage($app)]);

        $records = $log->getRecords();
        self::assertCount(1, $records);
        self::assertSame('push.sent', $records[0]->message);
        self::assertSame(\Monolog\Level::Info, $records[0]->level);
        // no participant id, no title, no body
        self::assertSame(['event' => 'korbo26', 'sent' => 2, 'removed' => 1, 'failed' => 0, 'programme' => $programme['id'], 'role' => null, 'subcamp' => null, 'pending' => null], $records[0]->context);
    }

    public function testARoleSendIsLoggedWithItsRoleCode(): void
    {
        $log = new \Monolog\Handler\TestHandler();
        $app = $this->rolesApp([\Psr\Log\LoggerInterface::class => new \Monolog\Logger('eventapp', [$log])]);
        $csrf = $this->logIn($app, 'roles-token');

        $this->request($app, 'POST', '/admin/notify', self::SEND + ['target' => 'role:ist', 'csrf' => $csrf, 'nonce' => $this->nonceOnPage($app)]);

        $records = $log->getRecords();
        self::assertCount(1, $records);
        self::assertSame('push.sent', $records[0]->message);
        // a role code, but no participant id, no title, no body
        self::assertSame(['event' => 'roles', 'sent' => 2, 'removed' => 1, 'failed' => 0, 'programme' => null, 'role' => 'ist', 'subcamp' => null, 'pending' => null], $records[0]->context);
    }

    public function testAReusedNonceSendsNothingAndReturnsTheTypedMessage(): void
    {
        $app = $this->korbo();
        $csrf = $this->logIn($app, 'korbo-token');
        $post = self::SEND + ['csrf' => $csrf, 'target' => '', 'nonce' => $this->nonceOnPage($app)];

        self::assertSame(303, $this->request($app, 'POST', '/admin/notify', $post)->getStatusCode());
        $again = $this->request($app, 'POST', '/admin/notify', $post);

        self::assertSame(409, $again->getStatusCode());
        $html = (string) $again->getBody();
        self::assertStringContainsString(self::STALE_FORM, $html);
        self::assertStringContainsString('value="Změna"', $html, 'the typed text comes back');
        self::assertStringContainsString('Začínáme v 15:00</textarea>', $html);
        self::assertMatchesRegularExpression('/name="nonce" value="[0-9a-f]{32}"/', $html, 'with a fresh nonce for a deliberate re-send');
        self::assertSame('no-store', $again->getHeaderLine('Cache-Control'));
        self::assertCount(1, $this->sender->calls);
        self::assertSame(1, $this->messages->count('korbo26'));
    }

    public function testAMissingNonceSendsNothing(): void
    {
        $app = $this->korbo();
        $csrf = $this->logIn($app, 'korbo-token');

        $response = $this->request($app, 'POST', '/admin/notify', self::SEND + ['csrf' => $csrf, 'target' => '']);

        self::assertSame(409, $response->getStatusCode());
        self::assertStringContainsString(self::STALE_FORM, (string) $response->getBody());
        self::assertSame([], $this->sender->calls);
        self::assertSame(0, $this->messages->count('korbo26'));
    }

    /** PF3: only a real send attempt consumes the nonce; a refused form keeps it usable. */
    public function testARejectedFormKeepsItsNonce(): void
    {
        $app = $this->korbo();
        $csrf = $this->logIn($app, 'korbo-token');
        $nonce = $this->nonceOnPage($app);

        $invalid = $this->request($app, 'POST', '/admin/notify', ['signature' => ''] + self::SEND + ['csrf' => $csrf, 'target' => '', 'nonce' => $nonce]);
        self::assertSame(422, $invalid->getStatusCode());

        self::assertSame(303, $this->request($app, 'POST', '/admin/notify', self::SEND + ['csrf' => $csrf, 'target' => '', 'nonce' => $nonce])->getStatusCode());
        self::assertCount(1, $this->sender->calls);
    }

    /** Review Focus 3 */
    public function testTwoOpenFormsEachSendOnce(): void
    {
        $app = $this->korbo();
        $csrf = $this->logIn($app, 'korbo-token');
        $first = $this->nonceOnPage($app);
        $second = $this->nonceOnPage($app);

        foreach ([$first, $second] as $nonce) {
            self::assertSame(303, $this->request($app, 'POST', '/admin/notify', self::SEND + ['csrf' => $csrf, 'target' => '', 'nonce' => $nonce])->getStatusCode());
        }
        self::assertCount(2, $this->sender->calls);
    }

    public function testTheMessageIsLoggedBeforeTheSendAndKeptWhenTheSendThrows(): void
    {
        $pdo = AppTestCase::memoryDb();
        $throwing = new class implements \App\Push\PushSenderInterface {
            public function sendToEvent(string $event, string $title, string $body, ?string $icon = null, ?string $url = null, ?array $participantIds = null, ?int $programme = null, ?string $role = null, ?string $subcamp = null, ?string $pending = null): \App\Push\SendResult
            {
                throw new \RuntimeException('push service exploded');
            }

            public function sendToSubscription(string $event, string $endpoint, string $title, string $body, ?string $icon = null, ?string $url = null): \App\Push\SendOutcome
            {
                return \App\Push\SendOutcome::Failed;
            }
        };
        $app = $this->korbo([\PDO::class => $pdo, \App\Push\PushSenderInterface::class => $throwing]);
        $csrf = $this->logIn($app, 'korbo-token');
        $response = $this->request($app, 'POST', '/admin/notify', self::SEND + ['csrf' => $csrf, 'target' => '', 'nonce' => $this->nonceOnPage($app)]);

        self::assertSame(500, $response->getStatusCode());
        // the error page is an admin response too
        self::assertSame('no-store', $response->getHeaderLine('Cache-Control'));
        self::assertSame('no-referrer', $response->getHeaderLine('Referrer-Policy'));
        self::assertStringContainsString('Něco se pokazilo', (string) $response->getBody());
        $log = (new \App\Push\MessageRepository($pdo))->page('korbo26', 1);
        self::assertCount(1, $log, 'on News even though the send blew up');
        self::assertNull($log[0]->sent);
        self::assertStringContainsString('Odesláno: –', (string) $this->request($app, 'GET', '/admin/notify')->getBody());
    }

    public function testUndeliveredRecipientsAreShownOnlyWhenThereAreAny(): void
    {
        $app = $this->korbo();
        $csrf = $this->logIn($app, 'korbo-token');
        $this->sender->result = new \App\Push\SendResult(5, 2, 1, 2);
        $this->request($app, 'POST', '/admin/notify', self::SEND + ['csrf' => $csrf, 'target' => '', 'nonce' => $this->nonceOnPage($app)]);
        $html = (string) $this->request($app, 'GET', '/admin/notify')->getBody();
        self::assertStringContainsString('nedoručeno: 2', $html);
        self::assertSame(2, $this->messages->page('korbo26', 1)[0]->failed);

        $this->sender->result = new \App\Push\SendResult(3, 2, 1, 0);
        $this->request($app, 'POST', '/admin/notify', self::SEND + ['csrf' => $csrf, 'target' => '', 'nonce' => $this->nonceOnPage($app)]);
        // the newest result line carries no "nedoručeno"; the older log entry still does
        self::assertSame(1, substr_count((string) $this->request($app, 'GET', '/admin/notify')->getBody(), 'nedoručeno:'));
    }

    public function testTheSubmitButtonIsDisabledOnSubmitAndEnabledOnPageshow(): void
    {
        $app = $this->korbo();
        $this->logIn($app, 'korbo-token');
        $html = (string) $this->request($app, 'GET', '/admin/notify')->getBody();
        self::assertStringContainsString('submit.disabled = true;', $html);
        self::assertStringContainsString("addEventListener('pageshow'", $html);
        self::assertStringContainsString('submit.disabled = false;', $html);
    }

    public function testAForgedProgrammeKeepsTheNonce(): void
    {
        $app = $this->korbo();
        $csrf = $this->logIn($app, 'korbo-token');
        $nonce = $this->nonceOnPage($app);

        self::assertSame(422, $this->request($app, 'POST', '/admin/notify', self::SEND + ['csrf' => $csrf, 'target' => '999999', 'nonce' => $nonce])->getStatusCode());
        self::assertSame(303, $this->request($app, 'POST', '/admin/notify', self::SEND + ['csrf' => $csrf, 'target' => '', 'nonce' => $nonce])->getStatusCode());
        self::assertCount(1, $this->sender->calls);
    }

    public function testKissjDownKeepsTheNonce(): void
    {
        $programme = $this->korboProgramme();
        $failing = new class ($programme) implements \App\Program\ProgramProviderInterface {
            public function __construct(private readonly array $programme) {}

            public function getPrograms(): array
            {
                return [Programme::fromArray($this->programme) ?? throw new \LogicException('not a programme row')];
            }

            public function getSections(): array
            {
                return [];
            }

            public function getPlaces(): array
            {
                return [];
            }

            public function getRegistrationWindow(): \App\Program\RegistrationWindow
            {
                return new \App\Program\RegistrationWindow(null, null);
            }

            public function getParticipant(string $sessionToken): \App\Program\Participant
            {
                return new \App\Program\Participant(1, null, []);
            }

            public function getParticipantIdsForProgramme(int $programmeId): array
            {
                throw new \App\Program\ProgramUnavailableException('kissj down');
            }

            public function getRoles(): array
            {
                return [];
            }

            public function getSubcampNames(): array
            {
                return [];
            }

            public function getSubcampGroups(): array
            {
                return [];
            }

            public function getPendingDeals(): array
            {
                return [];
            }

            public function getEnrolments(): array
            {
                return [];
            }

            public function getOccupancy(): array
            {
                return [];
            }

            public function startPairing(string $deviceId): \App\Program\Pairing
            {
                throw new \LogicException('not used by this test');
            }

            public function pollPairing(string $deviceCode): \App\Program\PairingPoll
            {
                throw new \LogicException('not used by this test');
            }

            public function exchangeLogin(#[\SensitiveParameter] string $loginToken): \App\Program\PairingPoll
            {
                throw new \LogicException('not used by this test');
            }

            public function register(string $sessionToken, int $programmeId): void
            {
                throw new \LogicException('not used by this test');
            }

            public function unregister(string $sessionToken, int $programmeId): void
            {
                throw new \LogicException('not used by this test');
            }

            public function swap(string $sessionToken, int $programmeId, array $withdrawFrom): void
            {
                throw new \LogicException('not used by this test');
            }

            public function revokeSession(string $sessionToken): void
            {
                throw new \LogicException('not used by this test');
            }
        };
        $app = $this->korbo([\App\Program\ProgramProviderInterface::class => $failing]);
        $csrf = $this->logIn($app, 'korbo-token');
        $nonce = $this->nonceOnPage($app);

        self::assertSame(502, $this->request($app, 'POST', '/admin/notify', self::SEND + ['csrf' => $csrf, 'target' => (string) $programme['id'], 'nonce' => $nonce])->getStatusCode());
        self::assertSame(303, $this->request($app, 'POST', '/admin/notify', self::SEND + ['csrf' => $csrf, 'target' => '', 'nonce' => $nonce])->getStatusCode());
        self::assertCount(1, $this->sender->calls);
    }

    public function testTheEveryoneOptionReadsVsem(): void
    {
        $app = $this->korbo();
        $this->logIn($app, 'korbo-token');

        $html = (string) $this->request($app, 'GET', '/admin/notify')->getBody();

        self::assertSame(1, preg_match('#<option value="">([^<]*)</option>#', $html, $m));
        self::assertSame('Všem', $m[1]);
        self::assertStringNotContainsString('Všem odběratelům', $html);
    }

    public function testTheSendFormsPodpisSaysItIsNotShown(): void
    {
        $id = $this->messages->add(event: 'korbo26', programmeId: null, role: null, subcamp: null, pending: null, targetLabel: 'Všem', title: 'Změna', body: 'text', signature: 'Lung', sent: 1, removed: 0, unreached: null);
        $app = $this->korbo();
        $this->logIn($app, 'korbo-token');

        $html = (string) $this->request($app, 'GET', '/admin/notify')->getBody();

        self::assertStringContainsString('<label for="signature">Podpis – účastníkům se nezobrazuje</label>', $html);
        self::assertStringContainsString('<label for="signature-' . $id . '">Podpis</label>', $html);
    }

    public function testTheReachTableListsEveryoneAndEachRole(): void
    {
        $this->subscribe('roles', 'a', 1);
        $this->subscribe('roles', 'b', 3);
        $this->subscribe('roles', 'c', 1);
        $this->subscribe('roles', 'd', null);
        $app = $this->rolesApp();
        $this->logIn($app, 'roles-token');

        $html = (string) $this->request($app, 'GET', '/admin/notify')->getBody();

        self::assertSame([
            ['', 'Účastníků', 'S notifikacemi'],
            ['Všem', '4', '2 + 1 nepřihlášených'],
            ['IST', '2', '1'],
            ['Vedoucí oddílů', '1', '1'],
            ['Organizační tým', '1', '0'],
            ['Oranžový subcamp', '2', '2'],
            ['Zelený subcamp', '1', '0'],
        ], self::reach($html));
        self::assertStringContainsString('<th scope="row">Všem</th>', $html);
        self::assertNotFalse(strpos($html, '<label for="target">'));
        self::assertLessThan(strpos($html, '<label for="target">'), strpos($html, '<caption>Dosah</caption>'));
    }

    public function testTheEveryoneRowHasNoPlusWithoutUnpairedSubscriptions(): void
    {
        $this->subscribe('roles', 'a', 1);
        $this->subscribe('roles', 'b', 3);
        $app = $this->rolesApp();
        $this->logIn($app, 'roles-token');

        $rows = self::reach((string) $this->request($app, 'GET', '/admin/notify')->getBody());

        self::assertSame(['Všem', '4', '2'], $rows[1]);
    }

    public function testAnEventWithoutRolesHasOnlyTheEveryoneRow(): void
    {
        $this->subscribe('obrok19', 'a', 5);
        $app = $this->app();
        $this->logIn($app, 'tajny-token');

        $html = (string) $this->request($app, 'GET', '/admin/notify')->getBody();

        self::assertSame([['', 'Účastníků', 'S notifikacemi'], ['Všem', '–', '1']], self::reach($html));
        self::assertStringNotContainsString('<optgroup label="Role">', $html);
    }

    public function testRolesThatCannotBeReadLeaveOnlyTheEveryoneRow(): void
    {
        $provider = new class (new LocalProgramProvider(dirname(__DIR__, 2) . '/events/korbo26/fixtures', $this->stubState)) extends DelegatingProvider {
            public function getRoles(): array
            {
                throw new \App\Program\ProgramUnavailableException('kissj down');
            }
        };
        $app = $this->korbo([ProgramProviderInterface::class => $provider]);
        $this->logIn($app, 'korbo-token');

        $response = $this->request($app, 'GET', '/admin/notify');

        self::assertSame(200, $response->getStatusCode());
        $html = (string) $response->getBody();
        self::assertSame([['', 'Účastníků', 'S notifikacemi'], ['Všem', '–', '0']], self::reach($html));
        self::assertStringNotContainsString('<optgroup label="Role">', $html);
        self::assertStringContainsString('<optgroup label="středa 16. 9.">', $html);
        self::assertStringNotContainsString('class="notice"', $html);
    }

    public function testKomuOffersTheRolesBeforeTheProgrammes(): void
    {
        $app = $this->rolesApp([ProgramProviderInterface::class => $this->rolesProvider()]);
        $csrf = $this->logIn($app, 'roles-token');

        $html = (string) $this->request($app, 'GET', '/admin/notify')->getBody();

        self::assertMatchesRegularExpression('#<optgroup label="Role">\s*<option value="role:ist">IST</option>\s*<option value="role:tl">Vedoucí oddílů</option>\s*<option value="role:ot">Organizační tým</option>\s*</optgroup>#', $html);
        self::assertNotFalse(strpos($html, '<optgroup label="středa 16. 9.">'));
        self::assertLessThan(strpos($html, '<optgroup label="středa 16. 9.">'), strpos($html, '<optgroup label="Role">'));

        $again = $this->request($app, 'POST', '/admin/notify', ['title' => ''] + self::SEND + ['target' => 'role:ist', 'csrf' => $csrf]);
        self::assertSame(422, $again->getStatusCode());
        self::assertStringContainsString('<option value="role:ist" selected>IST</option>', (string) $again->getBody());
        self::assertSame([], $this->sender->calls);
    }

    public function testARoleSendReachesOnlyThatRolesParticipants(): void
    {
        $this->subscribe('roles', 'a', 1);
        $app = $this->rolesApp();
        $csrf = $this->logIn($app, 'roles-token');

        $response = $this->request($app, 'POST', '/admin/notify', self::SEND + ['target' => 'role:ist', 'csrf' => $csrf, 'nonce' => $this->nonceOnPage($app)]);

        self::assertSame(303, $response->getStatusCode());
        self::assertCount(1, $this->sender->calls);
        self::assertSame([1, 2], $this->sender->calls[0][5]);
        self::assertNull($this->sender->calls[0][6], 'a role message names no programme');
        self::assertSame('ist', $this->sender->calls[0][7], 'the sender is told the role, for its target tag');
        self::assertSame('/roles/nastenka', $this->sender->calls[0][4]);
        $logged = $this->messages->page('roles', 1)[0];
        self::assertSame(['ist', null, 'IST', 1], [$logged->role, $logged->programmeId, $logged->targetLabel, $logged->unreached]);
        $html = (string) $this->request($app, 'GET', '/admin/notify')->getBody();
        self::assertMatchesRegularExpression('#<strong>Odesláno: 2</strong>[^<]*, adresátů bez notifikací: 1</p>#', $html);
    }

    /** @return iterable<string, array{string, string}> the target and the label it is offered under */
    public static function forgedRoles(): iterable
    {
        yield 'an unknown code' => ['role:xyz', 'xyz'];
        yield 'no code' => ['role:', 'role:'];
    }

    /**
     * A role kissj does not list (forged, or gone since the page was opened) stays selected on
     * the re-rendered form: a retry hits the same 422 instead of falling back to Všem.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('forgedRoles')]
    public function testAForgedRoleIsRejectedAndNothingIsSentOrLogged(string $target, string $label): void
    {
        $app = $this->rolesApp();
        $csrf = $this->logIn($app, 'roles-token');
        $nonce = $this->nonceOnPage($app);

        $response = $this->request($app, 'POST', '/admin/notify', self::SEND + ['target' => $target, 'csrf' => $csrf, 'nonce' => $nonce]);

        self::assertSame(422, $response->getStatusCode());
        $html = (string) $response->getBody();
        self::assertStringContainsString('Vybraná role neexistuje.', $html);
        self::assertStringNotContainsString('Vybraný program neexistuje.', $html);
        self::assertMatchesRegularExpression('#<optgroup label="Role">\s*<option value="role:ist">IST</option>\s*<option value="role:tl">Vedoucí oddílů</option>\s*<option value="role:ot">Organizační tým</option>\s*<option value="' . preg_quote($target, '#') . '" selected>' . preg_quote($label, '#') . '</option>\s*</optgroup>#', $html);
        self::assertSame(1, substr_count($html, ' selected>'), 'no other option is selected');
        self::assertSame([], $this->sender->calls);
        self::assertSame(0, $this->messages->count('roles'));
        self::assertSame(303, $this->request($app, 'POST', '/admin/notify', self::SEND + ['target' => '', 'csrf' => $csrf, 'nonce' => $nonce])->getStatusCode());
        self::assertCount(1, $this->sender->calls);
    }

    public function testKissjFailingToListARoleSendsNothingAndKeepsTheNonce(): void
    {
        $provider = $this->rolesProvider();
        $app = $this->rolesApp([ProgramProviderInterface::class => $provider]);
        $csrf = $this->logIn($app, 'roles-token');
        $nonce = $this->nonceOnPage($app);
        self::assertSame(1, $provider->rolesCalls, 'one render asks kissj once');
        $provider->rolesDown = true;

        $response = $this->request($app, 'POST', '/admin/notify', self::SEND + ['target' => 'role:ist', 'csrf' => $csrf, 'nonce' => $nonce]);

        self::assertSame(502, $response->getStatusCode());
        $html = (string) $response->getBody();
        self::assertStringContainsString('Nepodařilo se načíst účastníky role z KissJ, nic nebylo odesláno.', $html);
        self::assertSame(2, $provider->rolesCalls, 'the page the 502 renders reuses the failed read instead of asking again');
        // kissj lists no roles now, yet the chosen one stays selected: a retry must not go to Všem
        self::assertMatchesRegularExpression('#<optgroup label="Role">\s*<option value="role:ist" selected>IST</option>\s*</optgroup>#', $html);
        self::assertSame(1, substr_count($html, ' selected>'), 'no other option is selected');
        self::assertStringContainsString('value="Změna"', $html);
        self::assertStringContainsString('Začínáme v 15:00</textarea>', $html);
        self::assertSame([], $this->sender->calls);
        self::assertSame(0, $this->messages->count('roles'));

        $provider->rolesDown = false;
        self::assertSame(303, $this->request($app, 'POST', '/admin/notify', self::SEND + ['target' => 'role:ist', 'csrf' => $csrf, 'nonce' => $nonce])->getStatusCode());
        self::assertCount(1, $this->sender->calls);
        self::assertSame([1, 2], $this->sender->calls[0][5]);
    }

    // --- subcamps ---

    public function testKomuOffersTheSubcampsAfterTheRolesAndBeforeTheProgrammes(): void
    {
        $app = $this->rolesApp([ProgramProviderInterface::class => $this->rolesProvider()]);
        $this->logIn($app, 'roles-token');

        $html = (string) $this->request($app, 'GET', '/admin/notify')->getBody();

        self::assertMatchesRegularExpression('#</optgroup>\s*<optgroup label="Subcamp">\s*<option value="subcamp:orange">Oranžový subcamp</option>\s*<option value="subcamp:green">Zelený subcamp</option>\s*</optgroup>#', $html);
        self::assertLessThan(strpos($html, '<optgroup label="Subcamp">'), strpos($html, '<optgroup label="Role">'));
        self::assertLessThan(strpos($html, '<optgroup label="středa 16. 9.">'), strpos($html, '<optgroup label="Subcamp">'));
        // Fialový has nobody in it: kissj leaves it out, and so does the page
        self::assertStringNotContainsString('Fialový', $html);
    }

    public function testASubcampSendReachesOnlyThatSubcampsParticipants(): void
    {
        $this->subscribe('roles', 'a', 1);
        $log = new \Monolog\Handler\TestHandler();
        $app = $this->rolesApp([\Psr\Log\LoggerInterface::class => new \Monolog\Logger('eventapp', [$log])]);
        $csrf = $this->logIn($app, 'roles-token');

        $response = $this->request($app, 'POST', '/admin/notify', self::SEND + ['target' => 'subcamp:orange', 'csrf' => $csrf, 'nonce' => $this->nonceOnPage($app)]);

        self::assertSame(303, $response->getStatusCode());
        self::assertCount(1, $this->sender->calls);
        self::assertSame([1, 3], $this->sender->calls[0][5]);
        self::assertNull($this->sender->calls[0][6], 'a subcamp message names no programme');
        self::assertNull($this->sender->calls[0][7], 'nor a role');
        self::assertSame('orange', $this->sender->calls[0][8], 'the sender is told the subcamp, for its target tag');
        self::assertSame('/roles/nastenka', $this->sender->calls[0][4]);
        $logged = $this->messages->page('roles', 1)[0];
        self::assertSame(['orange', null, null, 'Oranžový subcamp', 1], [$logged->subcamp, $logged->role, $logged->programmeId, $logged->targetLabel, $logged->unreached]);
        // a subcamp code, but no participant id, no title, no body
        self::assertSame(['event' => 'roles', 'sent' => 2, 'removed' => 1, 'failed' => 0, 'programme' => null, 'role' => null, 'subcamp' => 'orange', 'pending' => null], $log->getRecords()[0]->context);
        $html = (string) $this->request($app, 'GET', '/admin/notify')->getBody();
        self::assertMatchesRegularExpression('#<strong>Odesláno: 2</strong>[^<]*, adresátů bez notifikací: 1</p>#', $html);
        self::assertMatchesRegularExpression('#</strong> · Subcamp: Oranžový subcamp</p>#', $html);
    }

    /** @return iterable<string, array{string, string}> the target and the label it is offered under */
    public static function forgedSubcamps(): iterable
    {
        yield 'an unknown code' => ['subcamp:xyz', 'xyz subcamp'];
        yield 'a subcamp nobody is in' => ['subcamp:purple', 'Fialový subcamp'];
        yield 'no code' => ['subcamp:', 'subcamp:'];
    }

    /** A subcamp kissj does not list stays selected on the re-rendered form, as a forged role does. */
    #[\PHPUnit\Framework\Attributes\DataProvider('forgedSubcamps')]
    public function testAForgedSubcampIsRejectedAndNothingIsSentOrLogged(string $target, string $label): void
    {
        $app = $this->rolesApp();
        $csrf = $this->logIn($app, 'roles-token');
        $nonce = $this->nonceOnPage($app);

        $response = $this->request($app, 'POST', '/admin/notify', self::SEND + ['target' => $target, 'csrf' => $csrf, 'nonce' => $nonce]);

        self::assertSame(422, $response->getStatusCode());
        $html = (string) $response->getBody();
        self::assertStringContainsString('Vybraný subcamp neexistuje.', $html);
        self::assertStringNotContainsString('Vybraný program neexistuje.', $html);
        self::assertMatchesRegularExpression('#<optgroup label="Subcamp">\s*<option value="subcamp:orange">Oranžový subcamp</option>\s*<option value="subcamp:green">Zelený subcamp</option>\s*<option value="' . preg_quote($target, '#') . '" selected>' . preg_quote($label, '#') . '</option>\s*</optgroup>#', $html);
        self::assertSame(1, substr_count($html, ' selected>'), 'no other option is selected');
        self::assertStringContainsString('value="Změna"', $html);
        self::assertSame([], $this->sender->calls);
        self::assertSame(0, $this->messages->count('roles'));
        // the nonce was kept: the same form still sends
        self::assertSame(303, $this->request($app, 'POST', '/admin/notify', self::SEND + ['target' => '', 'csrf' => $csrf, 'nonce' => $nonce])->getStatusCode());
        self::assertCount(1, $this->sender->calls);
    }

    public function testKissjFailingToListASubcampSendsNothingAndKeepsTheNonce(): void
    {
        $provider = $this->rolesProvider();
        $app = $this->rolesApp([ProgramProviderInterface::class => $provider]);
        $csrf = $this->logIn($app, 'roles-token');
        $nonce = $this->nonceOnPage($app);
        self::assertSame(1, $provider->subcampsCalls, 'one render asks kissj once');
        $provider->subcampsDown = true;

        $response = $this->request($app, 'POST', '/admin/notify', self::SEND + ['target' => 'subcamp:orange', 'csrf' => $csrf, 'nonce' => $nonce]);

        self::assertSame(502, $response->getStatusCode());
        $html = (string) $response->getBody();
        self::assertStringContainsString('Nepodařilo se načíst účastníky subcampu z KissJ, nic nebylo odesláno.', $html);
        self::assertSame(2, $provider->subcampsCalls, 'the page the 502 renders reuses the failed read instead of asking again');
        self::assertMatchesRegularExpression('#<optgroup label="Subcamp">\s*<option value="subcamp:orange" selected>Oranžový subcamp</option>\s*</optgroup>#', $html);
        self::assertSame(1, substr_count($html, ' selected>'), 'no other option is selected');
        self::assertStringContainsString('value="Změna"', $html);
        self::assertStringContainsString('Začínáme v 15:00</textarea>', $html);
        self::assertSame([], $this->sender->calls);
        self::assertSame(0, $this->messages->count('roles'));

        $provider->subcampsDown = false;
        self::assertSame(303, $this->request($app, 'POST', '/admin/notify', self::SEND + ['target' => 'subcamp:orange', 'csrf' => $csrf, 'nonce' => $nonce])->getStatusCode());
        self::assertSame([1, 3], $this->sender->calls[0][5]);
    }

    /**
     * Review Focus 5: a kissj 4.1 lists the roles but answers the subcamps with a 404. The
     * page keeps the role rows and options, shows no subcamp row or option and no notice, and
     * asks for the subcamps once per render.
     */
    public function testUnreadableSubcampsLeaveTheRolesAlone(): void
    {
        $this->subscribe('roles', 'a', 1);
        $provider = $this->rolesProvider();
        $provider->subcampsDown = true;
        $app = $this->rolesApp([ProgramProviderInterface::class => $provider]);
        $this->logIn($app, 'roles-token');

        $response = $this->request($app, 'GET', '/admin/notify');

        self::assertSame(200, $response->getStatusCode());
        $html = (string) $response->getBody();
        self::assertSame([
            ['', 'Účastníků', 'S notifikacemi'],
            ['Všem', '4', '1'],
            ['IST', '2', '1'],
            ['Vedoucí oddílů', '1', '0'],
            ['Organizační tým', '1', '0'],
        ], self::reach($html));
        self::assertStringContainsString('<optgroup label="Role">', $html);
        self::assertStringNotContainsString('<optgroup label="Subcamp">', $html);
        self::assertStringNotContainsString('subcamp', $html);
        self::assertStringNotContainsString('class="notice"', $html);
        self::assertSame(1, $provider->subcampsCalls);
    }

    /** Names that cannot be read name every subcamp by its code. */
    public function testUnreadableSubcampNamesShowTheCodes(): void
    {
        $provider = $this->rolesProvider();
        $provider->namesDown = true;
        $app = $this->rolesApp([ProgramProviderInterface::class => $provider]);
        $csrf = $this->logIn($app, 'roles-token');

        $html = (string) $this->request($app, 'GET', '/admin/notify')->getBody();

        self::assertStringContainsString('<option value="subcamp:orange">orange subcamp</option>', $html);
        self::assertContains(['orange subcamp', '2', '0'], self::reach($html));
        $this->request($app, 'POST', '/admin/notify', self::SEND + ['target' => 'subcamp:green', 'csrf' => $csrf, 'nonce' => $this->nonceOnPage($app)]);
        self::assertSame('green subcamp', $this->messages->page('roles', 1)[0]->targetLabel);
    }

    // --- reminders ---

    private const string PROGRAMMES_OPTION = '<option value="pending:programmes">Nemají vybrané programy</option>';

    private const string DEAL_OPTION = '<option value="pending:deal:sfh">Nemají hotové: Bezpečný skauting</option>';

    /**
     * The `blocks` fixture event with its registration window open: participant 1 has blocks to
     * pick and owes the deal `sfh`, 2 (`approved`) has it done, 3 has every block and no deal,
     * 4 is not paid and has no deal.
     */
    private function blocksApp(?ProgramProviderInterface $provider = null, string $at = '2027-04-01T12:00:00+02:00', array $overrides = []): \Slim\App
    {
        return $this->createApp('blocks', overrides: $overrides + [
            ProgramProviderInterface::class => $provider ?? $this->blocksProvider(),
            ClockInterface::class => new FixedClock(new \DateTimeImmutable($at)),
            PushSenderInterface::class => $this->sender,
            \PDO::class => $this->pdo,
        ], fixtureEvent: true);
    }

    /** The local source of `blocks`: `down` names the reads that fail, `calls` counts the reads; `deals` and `sections` replace what is read. */
    private function blocksProvider(): DelegatingProvider
    {
        return new class (new LocalProgramProvider(dirname(__DIR__) . '/fixtures/events/blocks/fixtures', $this->stubState)) extends DelegatingProvider {
            /** @var list<string> */
            public array $down = [];

            /** @var array<string, int> */
            public array $calls = [];

            /** @var list<\App\Program\DealGroup>|null */
            public ?array $deals = null;

            /** @var array<int, Section>|null */
            public ?array $sections = null;

            private function ask(string $read): void
            {
                $this->calls[$read] = ($this->calls[$read] ?? 0) + 1;
                if (in_array($read, $this->down, true)) {
                    throw new \App\Program\ProgramUnavailableException('kissj down');
                }
            }

            public function getPrograms(): array
            {
                $this->ask('programmes');

                return parent::getPrograms();
            }

            public function getSections(): array
            {
                return $this->sections ?? parent::getSections();
            }

            public function getPendingDeals(): array
            {
                $this->ask('deals');

                return $this->deals ?? parent::getPendingDeals();
            }

            public function getEnrolments(): array
            {
                $this->ask('enrolments');

                return parent::getEnrolments();
            }
        };
    }

    public function testKomuOffersTheReminders(): void
    {
        $provider = $this->blocksProvider();
        $app = $this->blocksApp($provider);
        $csrf = $this->logIn($app, 'blocks-token');

        $html = (string) $this->request($app, 'GET', '/admin/notify')->getBody();

        self::assertMatchesRegularExpression('#</optgroup>\s*<optgroup label="Připomenutí">\s*' . preg_quote(self::PROGRAMMES_OPTION, '#') . '\s*' . preg_quote(self::DEAL_OPTION, '#') . '\s*</optgroup>\s*<optgroup label="čtvrtek 20. 5.">#u', $html);
        self::assertSame(1, $provider->calls['deals'], 'one render asks for the deals once');
        self::assertSame(1, $provider->calls['enrolments'], 'and for the enrolments once');
        self::assertStringNotContainsString('deal.example', $html, "a participant's own link is not the organisers'");

        $again = (string) $this->request($app, 'POST', '/admin/notify', ['title' => ''] + self::SEND + ['target' => 'pending:deal:sfh', 'csrf' => $csrf])->getBody();
        self::assertStringContainsString('<option value="pending:deal:sfh" selected>Nemají hotové: Bezpečný skauting</option>', $again);
        self::assertSame(1, substr_count($again, ' selected>'));
    }

    /** The subcamps come before the reminders; the roles event has both, once it is lent a deal. */
    public function testTheRemindersComeAfterTheSubcamps(): void
    {
        $roles = new LocalProgramProvider(dirname(__DIR__) . '/fixtures/events/roles/fixtures', $this->stubState);
        $app = $this->rolesApp([ProgramProviderInterface::class => new class ($roles) extends DelegatingProvider {
            public function getPendingDeals(): array
            {
                return [new \App\Program\DealGroup('sfh', 'Bezpečný skauting', [3])];
            }
        }]);
        $this->logIn($app, 'roles-token');

        $html = (string) $this->request($app, 'GET', '/admin/notify')->getBody();

        self::assertMatchesRegularExpression('#<optgroup label="Subcamp">.*?</optgroup>\s*<optgroup label="Připomenutí">\s*' . preg_quote(self::DEAL_OPTION, '#') . '\s*</optgroup>#su', $html);
        self::assertSame(['Zelený subcamp', 'Nemají hotové: Bezpečný skauting'], array_column(array_slice(self::reach($html), -2), 0));
    }

    public function testAnEventWithoutBlocksOffersNoProgrammeReminder(): void
    {
        $app = $this->rolesApp();
        $this->logIn($app, 'roles-token');

        $html = (string) $this->request($app, 'GET', '/admin/notify')->getBody();

        self::assertStringNotContainsString('Nemají vybrané programy', $html);
        self::assertStringNotContainsString('Připomenutí', $html);
    }

    /** Nobody has to pick in an optional block, so there is nobody to remind and the enrolments are not asked for. */
    public function testAnEventWithOnlyOptionalBlocksOffersNoProgrammeReminder(): void
    {
        $provider = $this->blocksProvider();
        $provider->sections = array_map(
            static fn(Section $section): Section => new Section($section->id, $section->title, $section->description),
            $provider->getSections(),
        );
        $app = $this->blocksApp($provider);
        $csrf = $this->logIn($app, 'blocks-token');

        $html = (string) $this->request($app, 'GET', '/admin/notify')->getBody();
        self::assertStringNotContainsString('Nemají vybrané programy', $html);
        self::assertStringContainsString(self::DEAL_OPTION, $html);
        self::assertSame(0, $provider->calls['enrolments'] ?? 0);

        $response = $this->request($app, 'POST', '/admin/notify', self::SEND + ['target' => 'pending:programmes', 'csrf' => $csrf, 'nonce' => $this->nonceOnPage($app)]);
        self::assertSame(422, $response->getStatusCode());
        self::assertCount(0, $this->sender->calls);
    }

    /** @return iterable<string, array{string, bool}> the clock, and whether the programmes reminder makes sense then */
    public static function windowStates(): iterable
    {
        yield 'before the window' => ['2027-03-01T12:00:00+01:00', true];
        yield 'at its start' => ['2027-03-15T18:00:00+01:00', true];
        yield 'its last second' => ['2027-05-22T23:59:59+02:00', true];
        yield 'at its end' => ['2027-05-23T00:00:00+02:00', false];
    }

    /** After the window nobody can pick any more: not offered, the enrolments not asked for, and a late send refused. */
    #[\PHPUnit\Framework\Attributes\DataProvider('windowStates')]
    public function testTheProgrammeReminderEndsWithTheWindow(string $at, bool $offered): void
    {
        $provider = $this->blocksProvider();
        $app = $this->blocksApp($provider, $at);
        $csrf = $this->logIn($app, 'blocks-token');

        $html = (string) $this->request($app, 'GET', '/admin/notify')->getBody();
        self::assertSame($offered, str_contains($html, self::PROGRAMMES_OPTION));
        self::assertSame($offered ? 1 : 0, $provider->calls['enrolments'] ?? 0);
        self::assertStringContainsString(self::DEAL_OPTION, $html, 'a deal does not depend on the window');

        $response = $this->request($app, 'POST', '/admin/notify', self::SEND + ['target' => 'pending:programmes', 'csrf' => $csrf, 'nonce' => $this->nonceOnPage($app)]);
        self::assertSame($offered ? 303 : 422, $response->getStatusCode());
        self::assertCount($offered ? 1 : 0, $this->sender->calls);
        self::assertSame(!$offered, str_contains((string) $response->getBody(), 'Vybrané připomenutí neexistuje.'));
    }

    public function testDosahHasARowPerReminder(): void
    {
        $this->subscribe('blocks', 'a', 1);
        $this->subscribe('blocks', 'b', 1);
        $this->subscribe('blocks', 'c', 3);
        $this->subscribe('blocks', 'd', null);
        $app = $this->blocksApp();
        $this->logIn($app, 'blocks-token');

        $rows = self::reach((string) $this->request($app, 'GET', '/admin/notify')->getBody());

        self::assertSame([
            ['Všem', '4', '2 + 1 nepřihlášených'],
            ['IST', '2', '1'],
            ['Vedoucí oddílů', '1', '1'],
            ['Hosté', '1', '0'],
            ['Nemají vybrané programy', '1', '1'],
            ['Nemají hotové: Bezpečný skauting', '1', '1'],
        ], array_slice($rows, 1));
    }

    /**
     * Through the sender's own row query: the subscriptions of participant 1 alone, not those of
     * a participant outside the list nor one saved by nobody logged in.
     */
    public function testAProgrammeReminderReachesOnlyThoseWithBlocksToPick(): void
    {
        $this->subscribe('blocks', 'one', 1);
        $this->subscribe('blocks', 'three', 3);
        $this->subscribe('blocks', 'nobody', null);
        $log = new \Monolog\Handler\TestHandler();
        $app = $this->blocksApp(overrides: [\Psr\Log\LoggerInterface::class => new \Monolog\Logger('eventapp', [$log])]);
        $csrf = $this->logIn($app, 'blocks-token');

        $response = $this->request($app, 'POST', '/admin/notify', self::SEND + ['target' => 'pending:programmes', 'csrf' => $csrf, 'nonce' => $this->nonceOnPage($app)]);

        self::assertSame(303, $response->getStatusCode());
        self::assertCount(1, $this->sender->calls);
        $call = $this->sender->calls[0];
        self::assertSame([1], $call[5]);
        self::assertSame(['/blocks/nastenka', null, null, null, 'programmes'], [$call[4], $call[6], $call[7], $call[8], $call[9]]);
        self::assertSame(['https://push.example/one'], array_column((new SubscriptionRepository($this->pdo))->forEvent('blocks', $call[5]), 'endpoint'));
        $logged = $this->messages->page('blocks', 1)[0];
        self::assertSame(['programmes', null, null, null, 'Nemají vybrané programy', 0], [$logged->pending, $logged->programmeId, $logged->role, $logged->subcamp, $logged->targetLabel, $logged->unreached]);
        self::assertMatchesRegularExpression('#</strong> · Připomenutí: Nemají vybrané programy</p>#u', (string) $this->request($app, 'GET', '/admin/notify')->getBody());
        // the label only: no participant id, no link, no text of the message
        self::assertSame(['event' => 'blocks', 'sent' => 2, 'removed' => 1, 'failed' => 0, 'programme' => null, 'role' => null, 'subcamp' => null, 'pending' => 'Nemají vybrané programy'], $log->getRecords()[0]->context);
    }

    public function testADealReminderReachesOnlyThoseWhoOweIt(): void
    {
        $app = $this->blocksApp();
        $csrf = $this->logIn($app, 'blocks-token');

        $response = $this->request($app, 'POST', '/admin/notify', self::SEND + ['target' => 'pending:deal:sfh', 'csrf' => $csrf, 'nonce' => $this->nonceOnPage($app)]);

        self::assertSame(303, $response->getStatusCode());
        self::assertSame([1], $this->sender->calls[0][5]);
        self::assertSame('deal:sfh', $this->sender->calls[0][9]);
        $logged = $this->messages->page('blocks', 1)[0];
        self::assertSame(['deal:sfh', 'Nemají hotové: Bezpečný skauting', 1], [$logged->pending, $logged->targetLabel, $logged->unreached]);
    }

    /** Who has finished it between the page and the send gets nothing: the list is read at the send. */
    public function testTheAudienceIsReadAtTheSend(): void
    {
        $provider = $this->blocksProvider();
        $provider->deals = [new \App\Program\DealGroup('sfh', 'Bezpečný skauting', [1, 2])];
        $app = $this->blocksApp($provider);
        $csrf = $this->logIn($app, 'blocks-token');
        $nonce = $this->nonceOnPage($app);
        $provider->deals = [new \App\Program\DealGroup('sfh', 'Bezpečný skauting', [2])];

        $this->request($app, 'POST', '/admin/notify', self::SEND + ['target' => 'pending:deal:sfh', 'csrf' => $csrf, 'nonce' => $nonce]);

        self::assertSame([2], $this->sender->calls[0][5]);
    }

    /** A deal everybody has finished is offered as an empty role is: the send reaches nobody, never everybody. */
    public function testAReminderNobodyIsInReachesNobody(): void
    {
        $this->subscribe('blocks', 'one', 1);
        $provider = $this->blocksProvider();
        $provider->deals = [new \App\Program\DealGroup('sfh', 'Bezpečný skauting', [])];
        $app = $this->blocksApp($provider);
        $csrf = $this->logIn($app, 'blocks-token');
        $html = (string) $this->request($app, 'GET', '/admin/notify')->getBody();
        self::assertStringContainsString(self::DEAL_OPTION, $html);
        self::assertContains(['Nemají hotové: Bezpečný skauting', '0', '0'], self::reach($html));

        $response = $this->request($app, 'POST', '/admin/notify', self::SEND + ['target' => 'pending:deal:sfh', 'csrf' => $csrf, 'nonce' => $this->nonceOnPage($app)]);

        self::assertSame(303, $response->getStatusCode());
        self::assertSame([], $this->sender->calls[0][5]);
        self::assertSame([], (new SubscriptionRepository($this->pdo))->forEvent('blocks', []));
    }

    /** @return iterable<string, array{string}> */
    public static function oddSlugs(): iterable
    {
        yield 'a colon and a space' => ['práce: s dětmi'];
        yield 'a space at the end' => ['sfh '];
        yield 'a number' => ['42'];
        yield 'markup' => ['"><b>&amp;'];
        yield 'the other kind of reminder' => ['programmes'];
    }

    /** KissJ may send any slug: the value a browser reads from the page is the one the send accepts. */
    #[\PHPUnit\Framework\Attributes\DataProvider('oddSlugs')]
    public function testADealsSlugMayHoldAnyCharacters(string $slug): void
    {
        $provider = $this->blocksProvider();
        $provider->deals = [new \App\Program\DealGroup('sfh', 'Jiný', [3]), new \App\Program\DealGroup($slug, 'Kurz', [2])];
        $app = $this->blocksApp($provider);
        $csrf = $this->logIn($app, 'blocks-token');
        $html = (string) $this->request($app, 'GET', '/admin/notify')->getBody();
        $options = \Dom\HTMLDocument::createFromString($html, \LIBXML_NOERROR)->querySelectorAll('optgroup[label="Připomenutí"] option');
        $value = (string) $options->item($options->length - 1)?->getAttribute('value');
        self::assertSame('pending:deal:' . $slug, $value);

        $response = $this->request($app, 'POST', '/admin/notify', self::SEND + ['target' => $value, 'csrf' => $csrf, 'nonce' => $this->nonceOnPage($app)]);

        self::assertSame(303, $response->getStatusCode());
        self::assertSame([2], $this->sender->calls[0][5]);
        self::assertSame('deal:' . $slug, $this->messages->page('blocks', 1)[0]->pending);
    }

    /** @return iterable<string, array{string, string}> the target and the label it is offered under */
    public static function forgedReminders(): iterable
    {
        yield 'nothing named' => ['pending:', 'pending:'];
        yield 'an unknown kind' => ['pending:xyz', 'pending:xyz'];
        yield 'an unknown deal' => ['pending:deal:nope', 'Nemají hotové: nope'];
        yield 'a deal without a slug' => ['pending:deal:', 'pending:deal:'];
    }

    /** As a forged role: refused, still selected, and the nonce kept for the next try. */
    #[\PHPUnit\Framework\Attributes\DataProvider('forgedReminders')]
    public function testAForgedReminderIsRejected(string $target, string $label): void
    {
        $app = $this->blocksApp();
        $csrf = $this->logIn($app, 'blocks-token');
        $nonce = $this->nonceOnPage($app);

        $response = $this->request($app, 'POST', '/admin/notify', self::SEND + ['target' => $target, 'csrf' => $csrf, 'nonce' => $nonce]);

        self::assertSame(422, $response->getStatusCode());
        $html = (string) $response->getBody();
        self::assertStringContainsString('Vybrané připomenutí neexistuje.', $html);
        self::assertStringNotContainsString('Vybraný program neexistuje.', $html);
        self::assertStringContainsString('<option value="' . $target . '" selected>' . $label . '</option>', $html);
        self::assertSame(1, substr_count($html, ' selected>'), 'no other option is selected');
        self::assertSame([], $this->sender->calls);
        self::assertSame(0, $this->messages->count('blocks'));
        self::assertSame(303, $this->request($app, 'POST', '/admin/notify', self::SEND + ['target' => '', 'csrf' => $csrf, 'nonce' => $nonce])->getStatusCode());
    }

    /** An array is no reminder either: it reads as 'Array', which is refused as every other array target is. */
    public function testAnArrayOfARemindersValueSendsNothing(): void
    {
        $app = $this->blocksApp();
        $csrf = $this->logIn($app, 'blocks-token');

        $response = $this->request($app, 'POST', '/admin/notify', self::SEND + ['target' => ['pending:programmes'], 'csrf' => $csrf, 'nonce' => $this->nonceOnPage($app)]);

        self::assertSame(422, $response->getStatusCode());
        self::assertStringContainsString('Vybraný program neexistuje.', (string) $response->getBody());
        self::assertSame([], $this->sender->calls);
        self::assertSame(0, $this->messages->count('blocks'));
    }

    /** @return iterable<string, array{string, string}> the read that fails, and the target sent */
    public static function reminderReads(): iterable
    {
        yield 'the enrolments' => ['enrolments', 'pending:programmes'];
        yield 'the programmes' => ['programmes', 'pending:programmes'];
        yield 'the deals' => ['deals', 'pending:deal:sfh'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('reminderReads')]
    public function testKissjFailingBetweenThePageAndTheSendSendsNothing(string $read, string $target): void
    {
        $provider = $this->blocksProvider();
        $app = $this->blocksApp($provider);
        $csrf = $this->logIn($app, 'blocks-token');
        $nonce = $this->nonceOnPage($app);
        $provider->down = [$read];
        $provider->calls = [];

        $response = $this->request($app, 'POST', '/admin/notify', self::SEND + ['target' => $target, 'csrf' => $csrf, 'nonce' => $nonce]);

        self::assertSame(502, $response->getStatusCode());
        $html = (string) $response->getBody();
        self::assertStringContainsString('Nepodařilo se načíst účastníky z KissJ, nic nebylo odesláno.', $html);
        self::assertStringContainsString('value="' . $target . '" selected>', $html);
        self::assertStringContainsString('value="Změna"', $html);
        self::assertStringContainsString('Začínáme v 15:00</textarea>', $html);
        self::assertLessThanOrEqual(1, $provider->calls['deals'] ?? 0, 'the page the 502 renders does not ask again');
        self::assertLessThanOrEqual(1, $provider->calls['enrolments'] ?? 0);
        self::assertSame([], $this->sender->calls);
        self::assertSame(0, $this->messages->count('blocks'));

        $provider->down = [];
        self::assertSame(303, $this->request($app, 'POST', '/admin/notify', self::SEND + ['target' => $target, 'csrf' => $csrf, 'nonce' => $nonce])->getStatusCode());
        self::assertSame([1], $this->sender->calls[0][5]);
    }

    public function testRemindersThatCannotBeReadAreNotOffered(): void
    {
        foreach (['enrolments', 'deals'] as $read) {
            $provider = $this->blocksProvider();
            $provider->down = [$read];
            $app = $this->blocksApp($provider);
            $this->logIn($app, 'blocks-token');

            $response = $this->request($app, 'GET', '/admin/notify');

            self::assertSame(200, $response->getStatusCode(), $read);
            $html = (string) $response->getBody();
            self::assertStringNotContainsString('Připomenutí', $html, $read);
            self::assertStringContainsString('<optgroup label="Role">', $html, $read);
            self::assertCount(5, self::reach($html), $read . ': the head, everyone and three roles');
        }
    }
}
