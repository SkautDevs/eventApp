<?php

declare(strict_types=1);

namespace App\Module\Profile;

use App\Program\ProgramProviderInterface;
use App\Program\SessionExpiredException;
use App\Telemetry\Collector;

/**
 * Ends a device session at kissj, best effort: whatever kissj says, this device is done with
 * it. For the logout (RevokeAction), and for a login address (LoginConfirmAction): the login it
 * replaces, or the session it opened and could not use. A session kissj no longer knows counts as ended; any other failure is
 * collected.
 */
final class DeviceSession
{
    public function __construct(private readonly ProgramProviderInterface $provider) {}

    public function end(#[\SensitiveParameter] string $sessionToken): void
    {
        try {
            $this->provider->revokeSession($sessionToken);
        } catch (SessionExpiredException) {
            // kissj no longer knew the session: ended already, which is what was asked
        } catch (\Throwable $e) {
            Collector::collect($e);
        }
    }
}
