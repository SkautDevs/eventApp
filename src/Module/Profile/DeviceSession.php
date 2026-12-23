<?php

declare(strict_types=1);

namespace App\Module\Profile;

use App\Auth\Identity;
use App\Program\ProgramProviderInterface;
use App\Program\SessionExpiredException;
use App\Telemetry\Collector;

/**
 * Ends a device session at kissj, best effort: whatever kissj says, this device is done with
 * it. For the logout (RevokeAction), and for the login that a login address replaces
 * (LoginConfirmAction). A session kissj no longer knows counts as ended; any other failure is
 * collected.
 */
final class DeviceSession
{
    public function __construct(private readonly ProgramProviderInterface $provider) {}

    public function end(Identity $identity): void
    {
        try {
            $this->provider->revokeSession($identity->sessionToken);
        } catch (SessionExpiredException) {
            // kissj no longer knew the session: ended already, which is what was asked
        } catch (\Throwable $e) {
            Collector::collect($e);
        }
    }
}
