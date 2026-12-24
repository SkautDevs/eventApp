<?php

declare(strict_types=1);

namespace App\Telemetry;

use Sentry\State\IsolationScope;

use function Sentry\captureException;
use function Sentry\withIsolationScope;

/**
 * Files one exception with Sentry, grouped by where it was thrown rather than by its
 * message. Without a bound client the SDK discards it.
 */
final class Collector
{
    public static function collect(\Throwable $t): void
    {
        withIsolationScope(static function (IsolationScope $scope) use ($t): void {
            $scope->setFingerprint([$t::class, $t->getFile(), (string) $t->getLine()]);
            captureException($t);
        });
    }
}
