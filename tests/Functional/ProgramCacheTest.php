<?php

declare(strict_types=1);

namespace Tests\Functional;

use App\Cache\FileCache;
use App\Program\CachingProgramProvider;
use App\Program\Freshness;
use App\Program\KissjProgramProvider;
use App\Program\ProgramProviderInterface;
use App\Program\LocalProgramProvider;
use App\Program\Programme;
use App\Program\Section;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use Psr\Clock\ClockInterface;
use Psr\Container\ContainerInterface;
use Slim\App;
use Tests\FixedClock;
use Tests\KorboResponses;

/** The decorator end to end: a kissj outage behind a stale entry, and a refusal that shows an entry out of date, as a reader sees them. */
final class ProgramCacheTest extends AppTestCase
{
    private string $dir;

    /** @var list<\Throwable> */
    private array $reported = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir() . '/program-cache-' . bin2hex(random_bytes(4));
        $this->reported = [];
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir . '/*') ?: [] as $file) {
            unlink($file);
        }
        @rmdir($this->dir);
        parent::tearDown();
    }

    /** obrok19's own programme, cached on 1 October at 09:15, and a kissj that no longer answers. */
    private function appDuringAnOutage(bool $withEntry = true, ?ThrowingProgramProvider $down = null): App
    {
        if ($withEntry) {
            $stub = new LocalProgramProvider(dirname(__DIR__, 2) . '/events/obrok19/fixtures', $this->stubState);
            $written = new \DateTimeImmutable('2026-10-01 09:15:00', new \DateTimeZone('Europe/Prague'));
            (new FileCache($this->dir, new FixedClock($written)))
                ->set(CachingProgramProvider::LIST_KEY, [
                    // the entry as the decorator stores it: rows, sections keyed by id
                    'sections' => array_map(static fn(Section $section): array => $section->toArray(), $stub->getSections()),
                    'programmes' => array_map(static fn(Programme $programme): array => $programme->toArray(), $stub->getPrograms()),
                    // obrok19 has no registration.json: no window
                    'registration' => ['start' => null, 'end' => null],
                ]);
        }
        $down ??= new ThrowingProgramProvider(programsException: new \App\Program\ProgramUnavailableException('down'));

        return $this->createApp(overrides: [
            ProgramProviderInterface::class => fn(ContainerInterface $c): ProgramProviderInterface => new CachingProgramProvider(
                inner: $down,
                cache: new FileCache($this->dir),
                freshness: $c->get(Freshness::class),
                ttl: 300,
                report: function (\Throwable $e): void {
                    $this->reported[] = $e;
                },
            ),
        ]);
    }

    public function testAStaleEntryIsServedWithoutTheOutageNoticeAndMarkedStale(): void
    {
        $response = $this->request($this->appDuringAnOutage(), 'GET', '/programy');
        $html = (string) $response->getBody();

        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('Ukázková vycházka', $html);
        self::assertStringNotContainsString('Programy se nepodařilo načíst', $html);
        self::assertMatchesRegularExpression('/<section class="screen"[^>]*\sdata-stale="1"/', $html);
        self::assertCount(1, $this->reported, 'Sentry sees kissj failing while the reader sees nothing wrong');
    }

    /**
     * The deploy of contract 6.1 during an outage: the reader's session entry has no
     * `registration`, so it is not served, and kissj does not answer. Every screen still
     * comes, the programme unpersonalised with its notice, and the reader stays logged in.
     */
    public function testAnEntryWithoutARegistrationInAnOutageIsNoErrorPage(): void
    {
        $token = 'stub-1-0000000000000000';
        $entry = ['id' => 1, 'nickname' => 'Jana', 'programmes' => [], 'role' => 'ist', 'subcamp' => null];
        (new FileCache($this->dir))->set(CachingProgramProvider::sessionKey($token), $entry);
        $app = $this->appDuringAnOutage(down: new ThrowingProgramProvider(
            programsException: new \App\Program\ProgramUnavailableException('down'),
            identityException: new \App\Program\ProgramUnavailableException('down'),
        ));
        $this->loginAs($app, 1, 'Jana Nováková');

        foreach (['/', '/programy', '/programy/moje', '/nastenka', '/profil'] as $path) {
            $response = $this->request($app, 'GET', $path);
            self::assertSame(200, $response->getStatusCode(), $path);
            self::assertStringContainsString('<span class="tab-avatar" aria-hidden="true">JN</span>', (string) $response->getBody(), $path . ': still logged in');
        }
        $html = (string) $this->request($app, 'GET', '/programy')->getBody();
        self::assertStringContainsString('Osobní program se nepodařilo načíst.', $html);
        self::assertStringContainsString('Ukázková vycházka', $html);
    }

    /** The entry holds the registration's secrets: a logout deletes it even when kissj cannot be told. */
    public function testALogoutDeletesTheSessionsEntry(): void
    {
        $cache = new FileCache($this->dir);
        $key = CachingProgramProvider::sessionKey('stub-1-0000000000000000');
        $cache->set($key, ['id' => 1]);
        $app = $this->appDuringAnOutage();
        $this->loginAs($app, 1, 'Jana Nováková');

        self::assertSame(302, $this->request($app, 'POST', '/profil/odpojit')->getStatusCode());

        self::assertNull($cache->get($key));
    }

    public function testTheTimestampIsTheEntrysFetchTimeInPrague(): void
    {
        foreach ([[], ['X-Screen' => '1']] as $headers) {
            $html = (string) $this->request($this->appDuringAnOutage(), 'GET', '/programy', null, $headers)->getBody();

            self::assertStringContainsString('data-fetched-at="2026-10-01T09:15:00+02:00"', $html);
        }
    }

    public function testTheNextRequestDoesNotInheritTheStaleFlag(): void
    {
        $app = $this->appDuringAnOutage();
        $this->request($app, 'GET', '/programy');

        // the same container, as in a long-lived app: the homepage used no provider data
        $html = (string) $this->request($app, 'GET', '/')->getBody();

        self::assertStringNotContainsString('data-stale', $html);
        self::assertStringNotContainsString('data-fetched-at="2026-10-01T09:15:00+02:00"', $html);
    }

    public function testWithoutAnEntryTheOutageNoticeStillShows(): void
    {
        $html = (string) $this->request($this->appDuringAnOutage(withEntry: false), 'GET', '/programy')->getBody();

        self::assertStringContainsString('Programy se nepodařilo načíst, zkus to prosím později.', $html);
        self::assertStringNotContainsString('data-stale', $html);
        self::assertSame([], $this->reported);
    }

    /**
     * Carry-over: with nothing cached the screen carries the request time and no data-stale
     * beside the outage notice, so the network banner says nothing while online. A stale
     * entry marks the section data-stale, which the banner reads ("Nepodařilo se načíst
     * aktuální data").
     */
    public function testAnOutageWithoutAnEntryIsNotMarkedStale(): void
    {
        foreach ([[], ['X-Screen' => '1']] as $headers) {
            $html = (string) $this->request($this->appDuringAnOutage(withEntry: false), 'GET', '/programy', null, $headers)->getBody();
            self::assertStringContainsString('Programy se nepodařilo načíst', $html);
            self::assertStringNotContainsString('data-stale', $html);
            self::assertStringNotContainsString('freshness', $html);
        }

        foreach ([[], ['X-Screen' => '1']] as $headers) {
            $stale = (string) $this->request($this->appDuringAnOutage(), 'GET', '/programy', null, $headers)->getBody();
            self::assertMatchesRegularExpression('~<section class="screen"[^>]*\sdata-stale="1"[^>]*>~', $stale);
        }
    }

    /**
     * The reader picked programme 5 on another device after this one cached their list, and
     * registers here for 1, which overlaps it: kissj refuses with `conflict`, and the page
     * after it already offers the swap, not the same register again for the cache's lifetime.
     */
    public function testAConflictBringsTheSwapForThePickMadeElsewhere(): void
    {
        $list = KorboResponses::decoded(KorboResponses::LIST);
        self::assertIsArray($list['sections']);
        $list['sections'] = array_map(static fn(array $section): array => ['isRequired' => true] + $section, $list['sections']);
        $withEnrolment = static fn(array $programme): array => ['isOpen' => false] + $programme;
        self::assertIsArray($list['programmes']);
        $list['programmes'] = array_map($withEnrolment, $list['programmes']);
        $before = KorboResponses::decoded(KorboResponses::PARTICIPANT);
        self::assertIsArray($before['programmes']);
        $before['programmes'] = array_map($withEnrolment, $before['programmes']);
        $after = ['programmes' => array_values(array_filter($before['programmes'], static fn(array $row): bool => $row['id'] === 5))] + $before;
        $before['programmes'] = [];
        $json = static fn(array $body, int $status = 200): Response => new Response($status, ['Content-Type' => 'application/json'], json_encode($body, JSON_THROW_ON_ERROR));
        $occupancy = $json(['programmes' => []]);
        // every call to kissj in order: one more, or one fewer, and the page is not what is asserted
        $queue = new MockHandler([
            $json($before), $json($list), $occupancy,
            // the register, and the list again for the programme's section in the redirect
            $json(['error' => 'conflict'], 400), $json($list),
            $json($after), $occupancy,
        ]);
        $clock = new FixedClock(new \DateTimeImmutable('2026-09-10T12:00:00+02:00'));
        // one per request, as PHP serves them: the kissj provider keeps its list for its own life,
        // and only the files carry anything over
        $app = fn(): App => $this->createApp('programs', [
            ClockInterface::class => $clock,
            ProgramProviderInterface::class => fn(ContainerInterface $c): ProgramProviderInterface => new CachingProgramProvider(
                inner: new KissjProgramProvider(
                    http: new Client(['handler' => HandlerStack::create($queue), 'base_uri' => 'https://kissj.example/']),
                    apiKey: 'secret-key',
                    origin: 'https://kissj.example',
                ),
                cache: new FileCache($this->dir, $clock),
                freshness: $c->get(Freshness::class),
                ttl: 300,
                clock: $clock,
            ),
        ], fixtureEvent: true);
        $this->loginAs($app());
        self::assertStringContainsString('action="/programs/programy/1/prihlasit"', (string) $this->request($app(), 'GET', '/programy')->getBody());

        $this->request($app(), 'POST', '/programy/1/prihlasit', []);
        $html = (string) $this->request($app(), 'GET', '/programy')->getBody();

        self::assertStringContainsString('Koliduje s programem, který už máš ve stejném bloku.', $html);
        self::assertStringNotContainsString('action="/programs/programy/1/prihlasit"', $html);
        self::assertMatchesRegularExpression('~action="/programs/programy/1/vymenit".*?name="misto\[\]" value="5"~', $html);
        self::assertCount(0, $queue, 'every answer was asked for');
    }
}
