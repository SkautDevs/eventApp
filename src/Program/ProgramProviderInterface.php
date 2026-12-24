<?php

declare(strict_types=1);

namespace App\Program;

/**
 * Where an event's programme comes from: kissj (its API contract 6.2) or the event's local
 * fixture files.
 * Every method may throw ProgramUnavailableException or ProgramDataException when the
 * source fails; the personal ones throw SessionExpiredException when the device session
 * is no longer valid, which logs the reader out.
 */
interface ProgramProviderInterface
{
    /** The most programmes one swap() withdraws from: kissj's own limit of `withdrawFrom`. */
    public const int SWAP_LIMIT = 10;

    /** @return list<Programme> */
    public function getPrograms(): array;

    /**
     * The event's programme sections — the detail sheet names a programme's section,
     * and a programme whose section is not listed here is not shown.
     *
     * @return array<int, Section> keyed by id, in display order
     */
    public function getSections(): array;

    /**
     * The event's places, which a programme names by its placeId (contract 3.1).
     *
     * @return array<int, Place> keyed by id, in the source's order (kissj sends them sorted
     *                          by name); empty from a source that sends none
     */
    public function getPlaces(): array;

    /** The event's programme registration window; either end may be missing. */
    public function getRegistrationWindow(): RegistrationWindow;

    /**
     * The participant the device session is bound to, with their active registrations.
     *
     * @throws SessionExpiredException when the session is unknown, expired or revoked
     * @throws ProgramUnavailableException|ProgramDataException when the provider fails
     */
    public function getParticipant(string $sessionToken): Participant;

    /**
     * The ids of every participant registered for this programme.
     *
     * @return list<int>
     * @throws ProgramUnavailableException|ProgramDataException when the provider fails
     */
    public function getParticipantIdsForProgramme(int $programmeId): array;

    /**
     * The event's roles, each with the ids of every participant who holds it (contract 4.1).
     *
     * @return list<RoleGroup> in the source's order; empty when the event has none
     * @throws ProgramUnavailableException|ProgramDataException when the provider fails (a
     *         kissj without the roles endpoint, 4.0, answers 404: unavailable)
     */
    public function getRoles(): array;

    /**
     * The event's subcamp names (contract 4.3), from the programme list: kissj sends only
     * codes elsewhere, and a code this does not name is shown as itself.
     *
     * @return array<string, string> code => Czech name, in the source's order; empty when the
     *                               event has none or the source sends none (a 4.2 kissj)
     * @throws ProgramUnavailableException|ProgramDataException when the provider fails
     */
    public function getSubcampNames(): array;

    /**
     * The event's subcamps, each with the ids of every participant in it (contract 4.2).
     *
     * @return list<SubcampGroup> in the source's order; empty when the event has none
     * @throws ProgramUnavailableException|ProgramDataException when the provider fails (a
     *         kissj without the subcamps endpoint, 4.1, answers 404: unavailable)
     */
    public function getSubcampGroups(): array;

    /**
     * The event's deals, each with the ids of the participants who have not finished it
     * (contract 6.1), for a reminder to them.
     *
     * @return list<DealGroup> in the source's order, one also when everybody has finished it;
     *                         empty when the event has no deals
     * @throws ProgramUnavailableException|ProgramDataException when the provider fails
     */
    public function getPendingDeals(): array;

    /**
     * Every participant who may register for programmes, i.e. every paid one, with the
     * programmes they hold (contract 6.1), for a reminder to those who have some to pick.
     *
     * @return list<ParticipantEnrolment> ids ascending; one without a programme is listed too
     * @throws ProgramUnavailableException|ProgramDataException when the provider fails
     */
    public function getEnrolments(): array;

    /**
     * The capacity and the number of enrolments of every programme one can register for
     * (contract 6.0), a moment's reading: the writes decide, and refuse `full`.
     *
     * @return array<int, Occupancy> keyed by programme id, in the source's order; an
     *                               auto-enrolled or open programme is not in it
     * @throws ProgramUnavailableException|ProgramDataException when the provider fails
     */
    public function getOccupancy(): array;

    /**
     * @param string $deviceId 64 lowercase hex, the SHA-256 of eventApp's session id
     * @throws ProgramUnavailableException|ProgramDataException when the provider fails (kissj's 429 included)
     */
    public function startPairing(string $deviceId): Pairing;

    /** @throws ProgramUnavailableException|ProgramDataException when the provider fails */
    public function pollPairing(string $deviceCode): PairingPoll;

    /**
     * Trades the one-time token of a login address (contract 6.2) for a device session:
     * `approved` with its token, or `expired`. The token works once, so no caller and no
     * implementation asks twice, and it is a secret: in no log line or exception.
     *
     * @param string $loginToken 64 lowercase hex
     * @throws ProgramUnavailableException|ProgramDataException when the provider fails
     */
    public function exchangeLogin(#[\SensitiveParameter] string $loginToken): PairingPoll;

    /**
     * @throws RegistrationRefusedException with the contract's code when the source says no
     * @throws SessionExpiredException when the session is unknown, expired or revoked
     * @throws ProgramUnavailableException|ProgramDataException when the provider fails
     */
    public function register(string $sessionToken, int $programmeId): void;

    /**
     * @throws RegistrationRefusedException with the contract's code when the source says no
     * @throws SessionExpiredException when the session is unknown, expired or revoked
     * @throws ProgramUnavailableException|ProgramDataException when the provider fails
     */
    public function unregister(string $sessionToken, int $programmeId): void;

    /**
     * Withdraws from exactly the listed programmes and registers for this one, in one step:
     * a refusal of any of them changes nothing (contract 6.0).
     *
     * @param list<int> $withdrawFrom one to SWAP_LIMIT distinct programme ids
     * @throws RegistrationRefusedException with the contract's code when the source says no
     * @throws SessionExpiredException when the session is unknown, expired or revoked
     * @throws ProgramUnavailableException|ProgramDataException when the provider fails
     */
    public function swap(string $sessionToken, int $programmeId, array $withdrawFrom): void;

    /**
     * Ends the device session at the source; the token answers as expired from then on.
     *
     * @throws SessionExpiredException when the session already is not valid
     * @throws ProgramUnavailableException|ProgramDataException when the provider fails
     */
    public function revokeSession(string $sessionToken): void;
}
