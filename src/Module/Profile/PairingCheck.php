<?php

declare(strict_types=1);

namespace App\Module\Profile;

use App\Auth\Authenticator;
use App\Auth\Identity;
use App\Auth\PairingState;
use App\EventConfig;
use App\Module\Programs\DefaultView;
use App\Program\Audience;
use App\Program\PairingPoll;
use App\Program\PairingStatus;
use App\Program\Participant;
use App\Program\ProgramDataException;
use App\Program\Programme;
use App\Program\ProgramProviderInterface;
use App\Program\ProgramUnavailableException;
use App\Telemetry\Collector;
use App\Telemetry\Tracer;
use App\Toast\Toasts;
use Psr\Clock\ClockInterface;

/**
 * One check of the pending pairing at the source, shared by Profil's poll
 * (`GET /profil/propojit/stav`, the script's) and the no-JS check button
 * (`POST /profil/kontrola`). It answers one of the contract's statuses (PairingAnswer):
 * "pending" (and "slowDown") mean not yet; "approved" means the reader is now logged in,
 * with the `Jsi přihlášen` toast waiting for the next full document, and carries `next`,
 * where the reader lands (landing()); "expired" ends the pairing and leaves the line to
 * Profil. No pending pairing is "expired". A failure is "pending" too and the pairing
 * stays, so kissj's re-issued approval is collected later. What an approval does, logIn(),
 * is the login address's too (LoginConfirmAction).
 */
final class PairingCheck
{
    public function __construct(
        private readonly PairingState $pairingState,
        private readonly ProgramProviderInterface $provider,
        private readonly Authenticator $auth,
        private readonly Toasts $toasts,
        private readonly EventConfig $event,
        private readonly ClockInterface $clock,
    ) {}

    /**
     * Where an approved login lands, relative to the event's base path; the first rule that
     * matches wins: an event without Program, `profil` (Program would be a 404); the sheet
     * the reader started from (PairingState::returnTarget()) when Program shows that
     * programme to them ($returnShown, see returnShown()); Výběr while Program opens on it
     * ($opensOnChoice, see opensOnChoice()); Moje for a reader with programmes of their
     * own, the auto-enrolled ones too (Audience::mine() over $programmes, null when they
     * could not be read: then only the registered ones count);
     * else Seznam.
     *
     * @param list<Programme>|null $programmes
     */
    public static function landing(
        ?string $returnTarget,
        bool $returnShown,
        Participant $participant,
        ?array $programmes,
        bool $hasPrograms,
        bool $opensOnChoice,
    ): string {
        if (!$hasPrograms) {
            return 'profil';
        }
        if ($returnTarget !== null && $returnShown) {
            return $returnTarget;
        }
        if ($opensOnChoice) {
            return 'programy/vyber';
        }

        $mine = $programmes === null ? $participant->programmes : Audience::mine($programmes, $participant);

        return $mine !== [] ? 'programy/moje' : 'programy/seznam';
    }

    /**
     * @return list<Programme>|null null when the list cannot be read
     */
    private function readProgrammes(): ?array
    {
        try {
            return $this->provider->getPrograms();
        } catch (ProgramUnavailableException|ProgramDataException) {
            return null;
        }
    }

    /**
     * Whether the Program screen's own address shows Výběr now (DefaultView). A list or
     * sections that cannot be read name no blocks.
     *
     * @param list<Programme>|null $programmes
     */
    private function opensOnChoice(?array $programmes): bool
    {
        if ($programmes === null) {
            return false;
        }
        try {
            $hasChoice = DefaultView::hasChoice($programmes, $this->provider->getSections());
        } catch (ProgramUnavailableException|ProgramDataException) {
            return false;
        }

        return DefaultView::of($this->event, $hasChoice, $this->clock->now()) === 'choice';
    }

    /**
     * Whether Program shows the return programme to the participant just read (Audience,
     * with their own registrations, so a programme they are registered for is shown). A
     * list that cannot be read ($programmes null, as the start: the target is only a
     * convenience, the login goes on), or one that no longer names the programme, keeps the
     * target: nothing says it is hidden.
     *
     * @param list<Programme>|null $programmes
     */
    private function returnShown(?int $programId, ?array $programmes, Participant $participant): bool
    {
        if ($programId === null || $programmes === null) {
            return true;
        }
        foreach ($programmes as $programme) {
            if ($programme->id === $programId) {
                return Audience::filter([$programme], $participant) !== [];
            }
        }

        return true;
    }

    /**
     * Logs the reader in with an approval, an approved poll's or a login address's
     * (LoginConfirmAction): the participant is read, the landing chosen, a pending pairing
     * dropped, the identity stored (in place of an earlier one) and the toast left. Returns
     * the landing (landing()), or null when the participant cannot be read: that is
     * collected, and nothing is stored or dropped.
     */
    public function logIn(PairingPoll $approval): ?string
    {
        $pairingState = $this->pairingState;
        try {
            $sessionToken = $approval->sessionToken
                ?? throw new ProgramDataException('An approved pairing without a session token');
            $participant = $this->provider->getParticipant($sessionToken);
        } catch (\Throwable $e) {
            Collector::collect($e);

            return null;
        }
        // read before approved() drops the return target with the pairing
        $returnTarget = $pairingState->returnTarget();
        $hasPrograms = $this->event->isEnabled('programs');
        $programmes = $hasPrograms ? $this->readProgrammes() : null;
        $returnShown = $returnTarget === null
            || !$hasPrograms
            || $this->returnShown($pairingState->returnProgram(), $programmes, $participant);
        $next = self::landing($returnTarget, $returnShown, $participant, $programmes, $hasPrograms, $this->opensOnChoice($programmes));
        // the pairing goes before the ID rotates, so the old ID holds neither it
        // nor the identity: a late poll under it cannot collect a re-issued
        // approval, which would end the token just stored. An old outcome
        // line goes with it: the reader is in now.
        $pairingState->approved();
        $this->auth->store(new Identity($participant->id, $participant->nickname, $sessionToken));
        // after the rotation: only the new ID carries it to the landing loaded next
        $this->toasts->loggedIn();
        Tracer::tag('pairing_outcome', 'approved');

        return $next;
    }

    public function run(): PairingAnswer
    {
        $pairingState = $this->pairingState;
        $pairing = $pairingState->pending();
        if ($pairing === null) {
            return new PairingAnswer(PairingStatus::Expired->value);
        }
        try {
            $poll = $this->provider->pollPairing($pairing->deviceCode);
        } catch (ProgramUnavailableException|ProgramDataException $e) {
            Collector::collect($e);

            return new PairingAnswer(PairingStatus::Pending->value);
        }

        switch ($poll->status) {
            case PairingStatus::Approved:
                $next = $this->logIn($poll);

                // null: the pairing stays, and the next check collects the approval kissj
                // re-issues within a minute
                return $next === null
                    ? new PairingAnswer(PairingStatus::Pending->value)
                    : new PairingAnswer($poll->status->value, $next);
            case PairingStatus::Expired:
                $outcome = $poll->status->value;
                $pairingState->fail($outcome);
                Tracer::tag('pairing_outcome', $outcome);

                return new PairingAnswer($outcome);
            default:
                return new PairingAnswer($poll->status->value);
        }
    }
}
