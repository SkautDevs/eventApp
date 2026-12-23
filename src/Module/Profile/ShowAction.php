<?php

declare(strict_types=1);

namespace App\Module\Profile;

use App\Auth\Authenticator;
use App\Auth\CurrentParticipant;
use App\Auth\IdentityView;
use App\Auth\PairingState;
use App\EventConfig;
use App\Module\Profile\View\PairingView;
use App\Module\Profile\View\ProfilePage;
use App\Module\Profile\View\RegistrationView;
use App\Program\Audience;
use App\Program\Participant;
use App\Program\ProgramDataException;
use App\Program\ProgramProviderInterface;
use App\Program\ProgramUnavailableException;
use App\Program\Registration;
use App\Program\RoleLabel;
use App\Toast\Toasts;
use App\View\TemplateContext;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Log\LoggerInterface;
use Slim\Views\Twig;

/**
 * GET /profil: who is paired, or the pairing in progress and how the last one ended, and
 * the login's or the logout's toast, once. Logged out, `?program=<id>` (a sheet's login
 * link) goes into the start form's hidden `program` field, digits only and not checked
 * against the provider (the start checks it); pending, the field of `Začít znovu` carries
 * the pairing's own return target on, so a restart keeps it.
 *
 * Paired, the participant is read best effort (CurrentParticipant), before the identity is
 * taken, since a session kissj no longer knows logs the reader out on that read: under the
 * name, the reader's role and subcamp (roleLine()) and, for an event with Program, what
 * Program shows them (programFilter()), then their registration in KissJ with the entry QR
 * (registration()). A failed read shows none of them.
 */
final class ShowAction
{
    public function __construct(
        private readonly Authenticator $auth,
        private readonly PairingState $pairingState,
        private readonly CurrentParticipant $participant,
        private readonly ProgramProviderInterface $provider,
        private readonly EventConfig $event,
        private readonly Toasts $toasts,
        private readonly LoggerInterface $logger,
        private readonly Twig $twig,
    ) {}

    /** @param array<string, string> $args */
    public function __invoke(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $participant = $this->participant->read()->participant;
        $identity = $this->auth->identity();
        $pairing = $identity === null ? $this->pairingState->pending() : null;
        // a login's or a logout's, once
        $toast = $this->toasts->take($request);

        $page = new ProfilePage(
            identity: $identity === null ? null : IdentityView::of($identity),
            pairing: $pairing === null ? null : new PairingView($pairing->formattedUserCode(), $pairing->verificationUrl, $this->pairingState->waitingLine()),
            // the start's, the poll's or a session's outcome, on every read while it lasts
            outcome: $this->pairingState->outcomeLine(),
            toast: $toast,
            returnProgram: match (true) {
                $identity !== null => null,
                $pairing !== null => $this->pairingState->returnProgram(),
                default => PairingState::programId($request->getQueryParams()['program'] ?? null),
            },
            roleLine: $participant === null ? null : $this->roleLine($participant),
            programFilter: $participant === null || !$this->event->isEnabled('programs') ? null : self::programFilter($participant),
            registration: $participant?->registration === null ? null : $this->registration($participant->registration),
        );

        return $this->toasts->mark($this->twig->render($response, 'profile.twig', TemplateContext::of($page)), $toast);
    }

    /** Logged when the QR is missing though there is an entry code: its owner stands at the gate without it. The event is all the line names. */
    private function registration(#[\SensitiveParameter] Registration $registration): RegistrationView
    {
        $view = RegistrationView::of($registration, $this->event->kissjUrl);
        if ($view->qr === null && $registration->entryCode !== null) {
            $this->logger->warning('profile.qr-failed', ['event' => $this->event->slug]);
        }

        return $view;
    }

    /**
     * `<role label> · <subcamp name> subcamp`, of the parts kissj knows; null when it knows
     * neither. The subcamp's name is read only for a reader in one, and a failure, or a
     * code the list does not name, shows the code.
     */
    private function roleLine(Participant $participant): ?string
    {
        $parts = [];
        if ($participant->role !== null) {
            $parts[] = RoleLabel::of($participant->role);
        }
        if ($participant->subcamp !== null) {
            try {
                $names = $this->provider->getSubcampNames();
            } catch (ProgramUnavailableException|ProgramDataException) {
                $names = [];
            }
            $parts[] = ($names[$participant->subcamp] ?? $participant->subcamp) . ' subcamp';
        }

        return $parts === [] ? null : implode(' · ', $parts);
    }

    /** What Program shows the reader (Audience): everything for `ot`, else only what is for them; null without a role. */
    private static function programFilter(Participant $participant): ?string
    {
        return match ($participant->role) {
            null => null,
            Audience::EVERYTHING_ROLE => 'V Programu vidíš všechny programy.',
            default => 'V Programu vidíš jen programy určené pro tebe.',
        };
    }
}
