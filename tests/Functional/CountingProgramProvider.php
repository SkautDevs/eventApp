<?php

declare(strict_types=1);

namespace Tests\Functional;

use App\Program\Pairing;
use App\Program\PairingPoll;
use App\Program\Participant;
use App\Program\ProgramProviderInterface;
use App\Program\RegistrationWindow;

/** Delegates to a real provider and counts the personal calls — "did it reach kissj?" — the reads of the programme list and of the places. */
final class CountingProgramProvider implements ProgramProviderInterface
{
    public int $programReads = 0;

    public int $placeReads = 0;

    public int $participantCalls = 0;

    public int $pairingStarts = 0;

    public int $pairingPolls = 0;

    public int $loginExchanges = 0;

    public int $revokes = 0;

    /** @var list<array{string, int}> register, unregister and swap calls, as [kind, programme id] */
    public array $writes = [];

    public function __construct(private readonly ProgramProviderInterface $inner) {}

    public function getPrograms(): array
    {
        $this->programReads++;

        return $this->inner->getPrograms();
    }

    public function getSections(): array
    {
        return $this->inner->getSections();
    }

    public function getPlaces(): array
    {
        $this->placeReads++;

        return $this->inner->getPlaces();
    }

    public function getRegistrationWindow(): RegistrationWindow
    {
        return $this->inner->getRegistrationWindow();
    }

    public function getParticipant(string $sessionToken): Participant
    {
        $this->participantCalls++;

        return $this->inner->getParticipant($sessionToken);
    }

    public function getParticipantIdsForProgramme(int $programmeId): array
    {
        return $this->inner->getParticipantIdsForProgramme($programmeId);
    }

    public function getRoles(): array
    {
        return $this->inner->getRoles();
    }

    public function getSubcampNames(): array
    {
        return $this->inner->getSubcampNames();
    }

    public function getSubcampGroups(): array
    {
        return $this->inner->getSubcampGroups();
    }

    public function getPendingDeals(): array
    {
        return $this->inner->getPendingDeals();
    }

    public function getEnrolments(): array
    {
        return $this->inner->getEnrolments();
    }

    public function getOccupancy(): array
    {
        return $this->inner->getOccupancy();
    }

    public function startPairing(string $deviceId): Pairing
    {
        $this->pairingStarts++;

        return $this->inner->startPairing($deviceId);
    }

    public function pollPairing(string $deviceCode): PairingPoll
    {
        $this->pairingPolls++;

        return $this->inner->pollPairing($deviceCode);
    }

    public function exchangeLogin(#[\SensitiveParameter] string $loginToken): PairingPoll
    {
        $this->loginExchanges++;

        return $this->inner->exchangeLogin($loginToken);
    }

    public function register(string $sessionToken, int $programmeId): void
    {
        $this->writes[] = ['register', $programmeId];
        $this->inner->register($sessionToken, $programmeId);
    }

    public function unregister(string $sessionToken, int $programmeId): void
    {
        $this->writes[] = ['unregister', $programmeId];
        $this->inner->unregister($sessionToken, $programmeId);
    }

    public function swap(string $sessionToken, int $programmeId, array $withdrawFrom): void
    {
        $this->writes[] = ['swap', $programmeId];
        $this->inner->swap($sessionToken, $programmeId, $withdrawFrom);
    }

    public function revokeSession(string $sessionToken): void
    {
        $this->revokes++;
        $this->inner->revokeSession($sessionToken);
    }
}
