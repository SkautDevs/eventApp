<?php

declare(strict_types=1);

namespace App\Telemetry;

use App\Environment;
use Sentry\ClientBuilder;
use Sentry\NoOpClient;
use Sentry\SentrySdk;

/**
 * Binds the Sentry client, or does nothing. Called from Kernel::boot() only — the one
 * place .env is read — and tests build apps through Kernel::create(), so no test ever
 * initialises Sentry. With an empty SENTRY_DSN every telemetry piece is a no-op.
 */
final class Telemetry
{
    public static function init(Environment $environment): void
    {
        // A session token or a device code is a plain string argument; with arguments in the
        // traces (the host's ini may leave this off) they would reach Sentry's frames. The
        // Scrubber drops frame vars too, for what was captured before this ran.
        ini_set('zend.exception_ignore_args', '1');
        $dsn = $environment->get('SENTRY_DSN');
        if ($dsn === '') {
            return;
        }

        SentrySdk::init(ClientBuilder::create(self::options($dsn, $environment))->getClient());
    }

    /** Whether a client is bound; without one the SDK hands out a NoOpClient, never null. */
    public static function enabled(): bool
    {
        return !SentrySdk::getClient() instanceof NoOpClient;
    }

    /**
     * The client's options. The SDK's default integrations stay on, as in kissj — among
     * them ErrorListenerIntegration, which files PHP warnings and deprecations as events.
     * That is deliberate: a warning in production is a bug to see. The one routine notice
     * (web-push's "GMP or BCMath" advice) is swallowed where it is raised.
     *
     * @return array<string, mixed>
     */
    public static function options(string $dsn, Environment $environment): array
    {
        return [
            'dsn' => $dsn,
            'environment' => $environment->debug() ? 'debug' : 'production',
            'release' => 'eventapp@' . self::release(dirname(__DIR__, 2), $environment),
            'traces_sample_rate' => self::rate($environment->get('SENTRY_TRACES_SAMPLE_RATE')),
            'profiles_sample_rate' => self::rate($environment->get('SENTRY_PROFILES_SAMPLE_RATE')),
            // the SDK collects far more by default; what leaves is a decision: no IPs, no
            // cookies, no frame vars, and of the bodies only the request's, for the Scrubber
            'data_collection' => [
                'user_info' => false,
                'cookies' => ['mode' => 'off'],
                // added to the SDK's own list of sensitive names: a proxy's headers carry the IP
                'http_headers' => ['request' => ['mode' => 'denyList', 'terms' => ['x-forwarded-for', 'x-real-ip']]],
                'http_bodies' => ['incomingRequest'],
                'gen_ai' => ['inputs' => false, 'outputs' => false],
                'database_query_data' => false,
                'queues' => false,
                'stack_frame_variables' => false,
            ],
            'max_value_length' => 1024,
            // every status is measured: the 404s are the `unmatched` transactions
            'trace_ignore_status_codes' => [],
            'before_send' => Scrubber::scrub(...),
            'before_send_transaction' => Scrubber::scrub(...),
        ];
    }

    /** APP_RELEASE (the Docker build sets it), else the checked-out commit, else 'unknown'. */
    public static function release(string $root, Environment $environment): string
    {
        $release = $environment->get('APP_RELEASE');
        if ($release !== '') {
            return $release;
        }

        $head = @file_get_contents($root . '/.git/HEAD');
        if (!is_string($head)) {
            return 'unknown';
        }
        $head = trim($head);
        if (str_starts_with($head, 'ref: ')) {
            $ref = @file_get_contents($root . '/.git/' . substr($head, 5));
            $head = is_string($ref) ? trim($ref) : '';
        }

        return preg_match('/^[0-9a-f]{40,64}$/', $head) === 1 ? substr($head, 0, 7) : 'unknown';
    }

    /** 0..1; a missing, empty or unparseable value is 0 */
    private static function rate(string $value): float
    {
        return is_numeric($value) ? max(0.0, min(1.0, (float) $value)) : 0.0;
    }
}
