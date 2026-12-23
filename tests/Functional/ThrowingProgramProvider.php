<?php

declare(strict_types=1);

namespace Tests\Functional;

use App\Program\Pairing;
use App\Program\PairingPoll;
use App\Program\Participant;
use App\Program\ProgramProviderInterface;
use App\Program\RegistrationWindow;

/**
 * Test program provider that fails where it is told to: the list (with it the
 * occupancy), every participant read
 * or only the second and later ones, the participants of a programme, the roles, the subcamp
 * groups, the unfinished deals, the enrolments. It answers no
 * pairing and no write: a test of those brings a provider of its own.
 */
final class ThrowingProgramProvider implements ProgramProviderInterface
{
    private int $participantCalls = 0;

    public function __construct(
        private readonly ?\Throwable $programsException = null,
        private readonly ?\Throwable $identityExceptionAfterFirstCall = null,
        private readonly ?\Throwable $identityException = null,
        private readonly ?\Throwable $participantIdsException = null,
        private readonly ?\Throwable $rolesException = null,
        private readonly ?\Throwable $subcampsException = null,
        private readonly ?\Throwable $pendingDealsException = null,
        private readonly ?\Throwable $enrolmentsException = null,
    ) {}

    public function getPrograms(): array
    {
        if ($this->programsException !== null) {
            throw $this->programsException;
        }

        return [];
    }

    public function getSections(): array
    {
        if ($this->programsException !== null) {
            throw $this->programsException;
        }

        return [];
    }

    public function getPlaces(): array
    {
        if ($this->programsException !== null) {
            throw $this->programsException;
        }

        return [];
    }

    public function getRegistrationWindow(): RegistrationWindow
    {
        if ($this->programsException !== null) {
            throw $this->programsException;
        }

        return new RegistrationWindow(null, null);
    }

    public function getParticipant(string $sessionToken): Participant
    {
        $this->participantCalls++;

        if ($this->identityException !== null) {
            throw $this->identityException;
        }

        if ($this->participantCalls > 1 && $this->identityExceptionAfterFirstCall !== null) {
            throw $this->identityExceptionAfterFirstCall;
        }

        return new Participant(1, null, []);
    }

    public function getParticipantIdsForProgramme(int $programmeId): array
    {
        if ($this->participantIdsException !== null) {
            throw $this->participantIdsException;
        }

        return [];
    }

    public function getRoles(): array
    {
        if ($this->rolesException !== null) {
            throw $this->rolesException;
        }

        return [];
    }

    public function getSubcampNames(): array
    {
        if ($this->programsException !== null) {
            throw $this->programsException;
        }

        return [];
    }

    public function getSubcampGroups(): array
    {
        if ($this->subcampsException !== null) {
            throw $this->subcampsException;
        }

        return [];
    }

    public function getPendingDeals(): array
    {
        if ($this->pendingDealsException !== null) {
            throw $this->pendingDealsException;
        }

        return [];
    }

    public function getEnrolments(): array
    {
        if ($this->enrolmentsException !== null) {
            throw $this->enrolmentsException;
        }

        return [];
    }

    public function getOccupancy(): array
    {
        if ($this->programsException !== null) {
            throw $this->programsException;
        }

        return [];
    }

    public function startPairing(string $deviceId): Pairing
    {
        throw new \LogicException('ThrowingProgramProvider answers no pairing');
    }

    public function pollPairing(string $deviceCode): PairingPoll
    {
        throw new \LogicException('ThrowingProgramProvider answers no pairing');
    }

    public function exchangeLogin(#[\SensitiveParameter] string $loginToken): PairingPoll
    {
        throw new \LogicException('ThrowingProgramProvider answers no login');
    }

    public function register(string $sessionToken, int $programmeId): void
    {
        throw new \LogicException('ThrowingProgramProvider answers no write');
    }

    public function unregister(string $sessionToken, int $programmeId): void
    {
        throw new \LogicException('ThrowingProgramProvider answers no write');
    }

    public function swap(string $sessionToken, int $programmeId, array $withdrawFrom): void
    {
        throw new \LogicException('ThrowingProgramProvider answers no write');
    }

    public function revokeSession(string $sessionToken): void
    {
        throw new \LogicException('ThrowingProgramProvider answers no write');
    }
}
