<?php

declare(strict_types=1);

namespace App\Module\Programs;

use App\Auth\Authenticator;
use App\EventConfig;
use App\Program\ProgramDataException;
use App\Program\ProgramProviderInterface;
use App\Program\Programme;
use App\Program\ProgramUnavailableException;
use App\Program\RegistrationRefusedException;
use App\Program\SessionExpiredException;
use App\Telemetry\Collector;
use App\Time\Zone;
use App\Toast\Toasts;

/**
 * One register, unregister or swap from a programme's sheet, for a paired reader
 * (RegisterAction, UnregisterAction and SwapAction check the origin and the pairing first):
 * the provider's answer becomes the session toast, and the outcome names the programme's deep
 * link on the view the write was sent from, where the redirect lands and its sheet reopens
 * under that toast, and says whether the provider took the write. A repeat's
 * refusal (`alreadyRegistered` after a register, `notRegistered` after an unregister) does
 * not replace the same write's success toast still waiting unseen
 * (`Toasts::putUnlessPending()`, matched by the `tag` `register:<id>`/`unregister:<id>`
 * under one session lock). A swap says what a register of its programme says, tag included.
 */
final class RegistrationWriter
{
    /**
     * The toast title for each refusal code the provider reports: kissj's codes, with kissj
     * 4.0's `alreadyEnrolled` and `notEnrolled` under eventApp's names `alreadyRegistered`
     * and `notRegistered` (KissjProgramProvider renames them); a code not listed here is
     * REFUSED.
     */
    private const array REFUSALS = [
        'notPaid' => 'Přihlašování na programy je možné až po zaplacení.',
        'closed' => 'Přihlašování není otevřené.',
        'notFound' => 'Tenhle program už neexistuje.',
        'notPossible' => 'Na tenhle program se nepřihlašuje, máš ho automaticky.',
        'started' => 'Program už začal, zápis už nejde změnit.',
        'wrongRole' => 'Tenhle program není určený pro tvoji roli.',
        'wrongSubcamp' => 'Tenhle program není určený pro tvůj subcamp.',
        'alreadyRegistered' => 'Tenhle program už máš.',
        'notRegistered' => 'Tenhle program nemáš zapsaný, není co rušit.',
        'conflict' => 'Koliduje s programem, který už máš ve stejném bloku.',
        'full' => 'Je plno.',
    ];

    /** The toast title for a refusal code REFUSALS does not know, per verb (true: register or swap). */
    private const array REFUSED = [true => 'Zápis se nepodařil.', false => 'Zrušení zápisu se nepodařilo.'];

    /** The toast title when the provider could not be reached or answered nonsense, per verb. */
    private const array WRITE_FAILED = [
        true => 'Zápis se teď nedaří, zkus to prosím později.',
        false => 'Zrušení zápisu se teď nedaří, zkus to prosím později.',
    ];

    /**
     * The refusal that, right after the same write succeeded, is only that write tapped
     * twice: the success toast still waiting in the session is the true answer.
     */
    private const array REPEATED = [true => 'alreadyRegistered', false => 'notRegistered'];

    /**
     * The path under `/<slug>` of each view a write can be sent from (the forms' `pohled`
     * field); any other value, and none, is Harmonogram's.
     */
    private const array VIEW_PATHS = [
        'overview' => '/programy/seznam',
        'timeline' => '/programy/harmonogram',
        'choice' => '/programy/vyber',
        'list' => '/programy/moje',
    ];

    /** The sheet's line, the toast's second line and the 403 page's message for a reader who is not paired. */
    public const string NOT_PAIRED = 'Pro zápis na programy se přihlas';

    public function __construct(
        private readonly ProgramProviderInterface $provider,
        private readonly Authenticator $auth,
        private readonly Toasts $toasts,
        private readonly EventConfig $event,
    ) {}

    /**
     * One register or unregister (send()).
     *
     * @param ?string $view the form's `pohled` field, a key of VIEW_PATHS; anything else, an
     *                      empty one (a page cached before the field) and null are `timeline`
     *
     * @return RegistrationOutcome `next`, the redirect target: the view's path with the
     *                             programme's deep link,
     *                             `/<slug>/programy/seznam#section-<sectionId>-program-<id>`;
     *                             `accepted` false for a refusal and an outage, null for a gone session
     */
    public function write(bool $register, int $programmeId, ?string $view = null): RegistrationOutcome
    {
        $provider = $this->provider;

        return $this->send(
            $register,
            $programmeId,
            $view,
            static fn(string $sessionToken) => $register
                ? $provider->register($sessionToken, $programmeId)
                : $provider->unregister($sessionToken, $programmeId),
        );
    }

    /**
     * One swap: the reader gives up $withdrawFrom for $programmeId in one step, or, refused,
     * nothing changes. The provider is asked for exactly these ids, the ones the reader was
     * warned about: a page that offers a swap no longer true is refused, never put right here.
     *
     * @param list<int> $withdrawFrom empty when the form's list was not one SwapAction accepts:
     *                                refused without asking the provider
     * @param ?string $view as write()'s
     */
    public function swap(int $programmeId, array $withdrawFrom, ?string $view = null): RegistrationOutcome
    {
        return $this->send(true, $programmeId, $view, function (string $sessionToken) use ($programmeId, $withdrawFrom): void {
            if ($withdrawFrom === []) {
                // a code REFUSALS does not know, so REFUSED's line
                throw new RegistrationRefusedException('invalidSwap');
            }
            $this->provider->swap($sessionToken, $programmeId, $withdrawFrom);
        });
    }

    /**
     * One write: the provider's answer becomes the session toast, and the
     * reader goes back to the programme on the view it was sent from. Only a cross-site form
     * or a reader who is not paired gets a page of its own (403), which the actions render
     * before calling this. Toasts stamps the toast from the clock when it is left, i.e.
     * after the provider has answered.
     *
     * @param bool $register whether the write takes the programme (a register, a swap) or leaves it
     * @param \Closure(string): void $call the provider's call, given the session token
     */
    private function send(bool $register, int $programmeId, ?string $view, \Closure $call): RegistrationOutcome
    {
        $auth = $this->auth;
        $identity = $auth->identity()
            ?? throw new \LogicException('A registration write needs a paired reader; the action checks the pairing first.');
        $toasts = $this->toasts;

        // the success toast of this very write, which a repeat of it must not talk over
        $tag = ($register ? 'register:' : 'unregister:') . $programmeId;
        $accepted = false;
        try {
            $call($identity->sessionToken);
            $accepted = true;
            $programme = $this->programme($programmeId);
            $name = $programme?->name;
            if ($programme?->open === true) {
                $toasts->put(($register ? 'Přidáno do Moje: ' : 'Odebráno z Moje: ') . $programme->name, $register ? self::toastLine($programme) : null, $tag);
            } elseif ($register) {
                $toasts->put($name === null ? 'Zapsáno' : 'Zapsáno: ' . $name, $programme === null ? null : self::toastLine($programme), $tag);
            } else {
                $toasts->put($name === null ? 'Zápis zrušen' : 'Zápis zrušen: ' . $name, 'Místo jsme uvolnili', $tag);
            }
        } catch (RegistrationRefusedException $e) {
            $title = self::REFUSALS[$e->refusal] ?? self::REFUSED[$register];
            if ($e->refusal === self::REPEATED[$register]) {
                // A double tap: the first request's success waits unsaid in the session, and
                // the second one's "you already have it" would replace it with a refusal.
                $toasts->putUnlessPending($title, null, $tag);
            } else {
                $toasts->put($title, null);
            }
        } catch (SessionExpiredException) {
            // the page the redirect lands on renders logged out, and the toast says why
            $auth->sessionGone($identity->sessionToken);
            $accepted = null;
            $gone = $toasts->gone();
            $toasts->put($gone->title, $gone->line);
        } catch (ProgramUnavailableException|ProgramDataException $e) {
            // LocalStateException included: the local source's state file could not be written
            Collector::collect($e);
            $toasts->put(self::WRITE_FAILED[$register], null);
        }

        $programme = $this->programme($programmeId);
        $sectionId = $programme === null ? 0 : $programme->sectionId;

        $path = self::VIEW_PATHS[$view ?? 'timeline'] ?? self::VIEW_PATHS['timeline'];

        return new RegistrationOutcome(
            '/' . $this->event->slug . $path . '#section-' . $sectionId . '-program-' . $programmeId,
            $accepted,
        );
    }

    /**
     * When and where, as the register toast's second line: "Pá 21. 5. · 9:00–12:30 ·
     * Žlutý les". A programme running past midnight names its start day only; the place
     * only when there is one. A date the programme lacks reads as the epoch, as it always has.
     */
    public static function toastLine(Programme $program): string
    {
        $start = self::orEpoch($program->start);
        $end = self::orEpoch($program->end);
        $day = Times::SHORT_DAY_NAMES[(int) $start->format('N')];
        $line = mb_strtoupper(mb_substr($day, 0, 1)) . mb_substr($day, 1) . ' ' . $start->format('j. n.')
            . ' · ' . $start->format(Times::CLOCK) . '–' . $end->format(Times::CLOCK);
        $location = $program->location === null ? '' : trim($program->location);

        return $location === '' ? $line : $line . ' · ' . $location;
    }

    /** The programme with this id from the provider's list, or null when it is not there or the list cannot be read. */
    private function programme(int $id): ?Programme
    {
        try {
            foreach ($this->provider->getPrograms() as $programme) {
                if ($programme->id === $id) {
                    return $programme;
                }
            }
        } catch (ProgramUnavailableException|ProgramDataException) {
            // the toast then names no programme, and the deep link no section
        }

        return null;
    }

    /** A programme's time, or the Unix epoch in Prague for one it lacks. */
    private static function orEpoch(?\DateTimeImmutable $at): \DateTimeImmutable
    {
        return $at instanceof \DateTimeImmutable ? $at : (new \DateTimeImmutable('@0'))->setTimezone(Zone::prague());
    }
}
