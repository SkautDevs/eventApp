<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Program\SessionExpiredException;
use App\Telemetry\Tracer;
use GuzzleHttp\Exception\ClientException;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\ServerException;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;
use Sentry\NoOpClient;
use Sentry\SentrySdk;

/** Without a bound client — which is every test — a span is just the call. */
final class TracerTest extends TestCase
{
    protected function setUp(): void
    {
        self::assertInstanceOf(NoOpClient::class, SentrySdk::getClient(), 'a test must never bind a Sentry client');
    }

    public function testTheCallableRunsOnceAndItsResultIsReturned(): void
    {
        $runs = 0;

        $result = Tracer::span('kissj.list', 'GET v3/programme/list', function () use (&$runs): string {
            $runs++;

            return 'hotovo';
        }, ['rows' => 3, Tracer::FROM_RESULT => static fn(string $r): array => ['length' => strlen($r)]]);

        self::assertSame('hotovo', $result);
        self::assertSame(1, $runs);
    }

    public function testAnExceptionPassesThroughUntouched(): void
    {
        $thrown = new \RuntimeException('kissj down');

        $caught = null;
        try {
            Tracer::span('kissj.list', 'GET v3/programme/list', static fn() => throw $thrown);
        } catch (\RuntimeException $e) {
            $caught = $e;
        }

        self::assertSame($thrown, $caught, 'the exception was swallowed or replaced');
    }

    public function testTaggingWithoutAClientDoesNothing(): void
    {
        Tracer::tag('pairing_outcome', 'approved');

        self::assertInstanceOf(NoOpClient::class, SentrySdk::getClient());
    }

    /** kissj's 404 or 401 is an answer, not a fault, and the span should say so. */
    public function testAnHttpAnswerKeepsItsMeaningInTheSpanStatus(): void
    {
        $request = new Request('GET', 'v3/programme/participant/session');

        self::assertSame('not_found', (string) Tracer::statusFor(new ClientException('Not Found', $request, new Response(404))));
        self::assertSame('unauthenticated', (string) Tracer::statusFor(new ClientException('Unauthorized', $request, new Response(401))));
        self::assertSame('internal_error', (string) Tracer::statusFor(new ServerException('Server Error', $request, new Response(500))));
    }

    public function testAFailureWithoutAnAnswerIsAnInternalError(): void
    {
        self::assertSame('internal_error', (string) Tracer::statusFor(new ConnectException('down', new Request('GET', 'x'))));
        self::assertSame('internal_error', (string) Tracer::statusFor(new \RuntimeException('kissj down')));
    }

    /** The exception made from kissj's 401 keeps the 401's status: an answer, not a fault. */
    public function testAnExpiredSessionIsUnauthenticated(): void
    {
        self::assertSame('unauthenticated', (string) Tracer::statusFor(new SessionExpiredException()));
    }

    public function testTaggingTheSpanWithoutAClientDoesNothing(): void
    {
        Tracer::spanTag('push.outcome', 'delivered');

        self::assertInstanceOf(NoOpClient::class, SentrySdk::getClient());
    }
}
