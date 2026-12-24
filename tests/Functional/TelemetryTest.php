<?php

declare(strict_types=1);

namespace Tests\Functional;

use App\Environment;
use App\EventConfig;
use App\Kernel;
use App\Telemetry\Telemetry;
use Monolog\Handler\StreamHandler;
use Monolog\Level;
use Monolog\Logger;
use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Sentry\Monolog\LogToSentryIssueHandler;
use Sentry\NoOpClient;
use Sentry\SentrySdk;
use Slim\Psr7\Factory\ResponseFactory;
use Slim\Psr7\Factory\ServerRequestFactory;

/** Runs with Sentry off; the tests of what is sent bind a client of their own that sends nothing. */
final class TelemetryTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/release-' . bin2hex(random_bytes(4));
        mkdir($this->dir . '/.git/refs/heads', 0o777, true);
    }

    protected function tearDown(): void
    {
        unset($_ENV['APP_RELEASE']);
        $_ENV['SENTRY_DSN'] = '';
        @unlink($this->dir . '/.git/refs/heads/master');
        @unlink($this->dir . '/.git/HEAD');
        @rmdir($this->dir . '/.git/refs/heads');
        @rmdir($this->dir . '/.git/refs');
        @rmdir($this->dir . '/.git');
        @rmdir($this->dir);
    }

    public function testWithoutADsnBootBindsNoClient(): void
    {
        $_ENV['SENTRY_DSN'] = '';

        Kernel::boot('/');
        Kernel::boot('/obrok19/');

        self::assertInstanceOf(NoOpClient::class, SentrySdk::getClient());
    }

    /** Arguments never reach a stack trace, whatever the host's ini says: a token is a plain string argument. */
    public function testInitTurnsExceptionArgumentsOff(): void
    {
        $before = ini_get('zend.exception_ignore_args');
        ini_set('zend.exception_ignore_args', '0');
        try {
            Telemetry::init(Environment::fromGlobals());

            self::assertSame('1', ini_get('zend.exception_ignore_args'));
        } finally {
            ini_set('zend.exception_ignore_args', (string) $before);
        }
    }

    public function testAppReleaseWins(): void
    {
        $_ENV['APP_RELEASE'] = 'abc1234';
        file_put_contents($this->dir . '/.git/HEAD', str_repeat('f', 40) . "\n");

        self::assertSame('abc1234', Telemetry::release($this->dir, Environment::fromGlobals()));
    }

    public function testWithoutAppReleaseTheBranchHeadIsUsed(): void
    {
        file_put_contents($this->dir . '/.git/HEAD', "ref: refs/heads/master\n");
        file_put_contents($this->dir . '/.git/refs/heads/master', '1b86114' . str_repeat('0', 33) . "\n");

        self::assertSame('1b86114', Telemetry::release($this->dir, Environment::fromGlobals()));
    }

    public function testADetachedHeadIsUsedAsIs(): void
    {
        file_put_contents($this->dir . '/.git/HEAD', '847e29e' . str_repeat('a', 33) . "\n");

        self::assertSame('847e29e', Telemetry::release($this->dir, Environment::fromGlobals()));
    }

    public function testWithNeitherTheReleaseIsUnknown(): void
    {
        self::assertSame('unknown', Telemetry::release($this->dir . '/nowhere', Environment::fromGlobals()));

        file_put_contents($this->dir . '/.git/HEAD', "ref: refs/heads/gone\n");
        self::assertSame('unknown', Telemetry::release($this->dir, Environment::fromGlobals()), 'a ref file that does not exist (packed refs)');
    }

    public function testCollectingWithoutAClientIsANoOp(): void
    {
        \App\Telemetry\Collector::collect(new \RuntimeException('nobody listens'));

        self::assertInstanceOf(NoOpClient::class, SentrySdk::getClient());
    }

    public function testTheTransactionMiddlewareIsAPassThroughWithoutSentry(): void
    {
        $response = (new ResponseFactory())->createResponse(200);
        $response->getBody()->write('<p>beze změny</p>');
        $handler = new class ($response) implements RequestHandlerInterface {
            public int $calls = 0;

            public function __construct(private readonly ResponseInterface $response) {}

            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                $this->calls++;

                return $this->response;
            }
        };

        $result = (new \App\Telemetry\TransactionMiddleware())->process(
            (new ServerRequestFactory())->createServerRequest('GET', '/obrok19/programy'),
            $handler,
        );

        // the very same object: byte-identical to a stack without the middleware
        self::assertSame($response, $result);
        self::assertSame(1, $handler->calls);
    }

    /** push.sent is a log line, not an issue; issues start at warning. */
    public function testTheEventLoggerFilesOnlyWarningsAndAboveWithSentry(): void
    {
        $app = Kernel::create(EventConfig::load(dirname(__DIR__, 2) . '/events', 'obrok19'), [
            \PDO::class => AppTestCase::memoryDb(),
            \App\Push\PushSenderInterface::class => new SpyPushSender(),
        ]);
        $logger = $app->getContainer()->get(\Psr\Log\LoggerInterface::class);

        self::assertInstanceOf(Logger::class, $logger);
        $levels = [];
        foreach ($logger->getHandlers() as $handler) {
            $levels[$handler::class] = $handler->getLevel();
        }
        self::assertSame([StreamHandler::class => Level::Info, LogToSentryIssueHandler::class => Level::Warning], $levels);
    }

    /** Like kissj: the SDK's default integrations stay, ErrorListenerIntegration among them. */
    public function testTheSdkKeepsItsDefaultIntegrationsLikeKissj(): void
    {
        $options = Telemetry::options('https://public@sentry.example/1', Environment::fromGlobals());

        self::assertSame('https://public@sentry.example/1', $options['dsn']);
        self::assertArrayNotHasKey('default_integrations', $options);
        self::assertArrayNotHasKey('integrations', $options);
        self::assertArrayNotHasKey('error_types', $options);
        self::assertInstanceOf(NoOpClient::class, SentrySdk::getClient(), 'building the options binds nothing');
    }

    /**
     * The SDK's own defaults send the IP, the cookies and more: the options must not. In a
     * process of its own, as the SDK installs an integration (here with the request it is
     * given, since it reads none from the globals on the command line) once per process.
     */
    #[RunInSeparateProcess]
    public function testAnEventCarriesNoIpNoCookieAndNoSecret(): void
    {
        $fetcher = new class implements \Sentry\Integration\RequestFetcherInterface {
            public function fetchRequest(): ServerRequestInterface
            {
                return (new ServerRequestFactory())
                    ->createServerRequest('POST', 'https://app.example/korbo26/programy?den=1&token=query-secret', ['REMOTE_ADDR' => '203.0.113.7'])
                    ->withHeader('X-Forwarded-For', '203.0.113.8')
                    ->withHeader('X-Real-IP', '203.0.113.9')
                    ->withHeader('Cookie', 'session=cookie-secret; theme=cookie-value')
                    ->withHeader('Authorization', 'Bearer header-secret')
                    ->withHeader('User-Agent', 'Phone/1.0')
                    ->withHeader('Content-Type', 'application/x-www-form-urlencoded')
                    ->withHeader('Content-Length', '30')
                    ->withCookieParams(['session' => 'cookie-secret', 'theme' => 'cookie-value'])
                    ->withParsedBody(['den' => 'patek', 'token' => 'body-secret']);
            }
        };
        $events = $this->sent(static function (): void {
            \App\Telemetry\Collector::collect(new \RuntimeException('kissj down'));
        }, $fetcher);

        self::assertCount(1, $events);
        $request = $events[0]->getRequest();
        self::assertStringContainsString('den=1', $request['query_string'], 'the request is on the event');
        self::assertSame('patek', $request['data']['den'], 'and so is its body');
        self::assertStringContainsString('Phone/1.0', print_r($request['headers'], true));
        self::assertNull($events[0]->getUser());
        self::assertArrayNotHasKey('cookies', $request);
        $dump = print_r([$request, $events[0]->getContexts(), $events[0]->getTags()], true);
        foreach (['203.0.113.', 'query-secret', 'cookie-secret', 'cookie-value', 'header-secret', 'body-secret'] as $secret) {
            self::assertStringNotContainsString($secret, $dump);
        }
        self::assertCount(3, $events[0]->getFingerprint(), 'grouped by where it was thrown');
    }

    /** The SDK drops the transactions of 401-404 by default; here a 404 is measured as `unmatched`. */
    public function testA404IsStillMeasuredWithItsSpansAndTags(): void
    {
        $events = $this->sent(static function (): void {
            $handler = new class implements RequestHandlerInterface {
                public function handle(ServerRequestInterface $request): ResponseInterface
                {
                    \App\Telemetry\Tracer::tag('event', 'korbo26');

                    return \App\Telemetry\Tracer::span('kissj.list', 'GET list', static function (): ResponseInterface {
                        \App\Telemetry\Tracer::spanTag('push.new', '1');

                        return (new ResponseFactory())->createResponse(404);
                    }, ['rows' => 3]);
                }
            };
            (new \App\Telemetry\TransactionMiddleware())->process((new ServerRequestFactory())->createServerRequest('GET', '/wp-login.php'), $handler);
        });

        self::assertCount(1, $events);
        self::assertSame('unmatched', $events[0]->getTransaction());
        self::assertSame('korbo26', $events[0]->getTags()['event']);
        $spans = $events[0]->getSpans();
        self::assertCount(1, $spans);
        self::assertSame('kissj.list', $spans[0]->getOp());
        self::assertSame(['push.new' => '1'], $spans[0]->getTags());
        self::assertSame(3, $spans[0]->getData()['rows']);
    }

    /**
     * What the real options would send while $fn runs, after the Scrubber; nothing leaves.
     *
     * @param \Closure(): void $fn
     *
     * @return list<\Sentry\Event>
     */
    private function sent(\Closure $fn, ?\Sentry\Integration\RequestFetcherInterface $fetcher = null): array
    {
        $events = [];
        $options = Telemetry::options('https://public@sentry.example/1', Environment::fromGlobals());
        foreach (['before_send', 'before_send_transaction'] as $callback) {
            $scrub = $options[$callback];
            $options[$callback] = static function (\Sentry\Event $event) use ($scrub, &$events): null {
                $events[] = $scrub($event);

                return null;
            };
        }
        $options['traces_sample_rate'] = 1.0;
        // the defaults without the ones that set PHP's error handlers
        $options['default_integrations'] = false;
        $options['integrations'] = [new \Sentry\Integration\RequestIntegration($fetcher)];
        SentrySdk::init(\Sentry\ClientBuilder::create($options)->getClient());
        try {
            $fn();
        } finally {
            SentrySdk::init();
        }

        return $events;
    }
}
