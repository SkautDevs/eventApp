<?php

declare(strict_types=1);

namespace App\Module\Profile;

use App\Auth\Authenticator;
use App\Auth\PairingState;
use App\Auth\PairingThrottle;
use App\EventConfig;
use App\Http\ClientIp;
use App\Http\RefusalPage;
use App\Http\SameOrigin;
use App\Http\WriteResponse;
use App\Program\PairingStatus;
use App\Program\ProgramDataException;
use App\Program\ProgramProviderInterface;
use App\Program\ProgramUnavailableException;
use App\Telemetry\Collector;
use App\Telemetry\Tracer;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Slim\Routing\RouteContext;

/**
 * POST /prihlaseni, the tap on the page of LoginLinkAction: the one-time token is traded for
 * a device session and the reader logged in with an approved pairing's own steps
 * (PairingCheck::logIn()), whoever was logged in on this device before.
 *
 * `SameOrigin` first (else a 403 page): a cross-site form must not log the reader in as the
 * attacker. Then the pairing's throttle, one count for both ways in. The exchange is sent
 * once per POST and never again: the token works once, so a second try would read as
 * expired. Only an approval whose participant could be read changes anything: the new
 * identity is stored, then the earlier one's session is ended at kissj, best effort. When the
 * participant could not be read the token is spent all the same, so the reader is told that
 * the address no longer works, not to try it later, and the session nobody will use is ended.
 * Everything else leaves the login, or a pairing under way, as it was, with a line on Profil
 * (PairingState::linkFailed()). The answer is a 303, or `{"next"}` for the script.
 *
 * The token goes into no log line, span, tag or exception.
 */
final class LoginConfirmAction
{
    /** The 403 page's message for a cross-site confirm. */
    private const string REFUSED = 'Přihlášení se nepodařilo. Načti stránku a zkus to znovu.';

    public function __construct(
        private readonly RefusalPage $refusal,
        private readonly Authenticator $auth,
        private readonly EventConfig $event,
        private readonly ClientIp $clientIp,
        private readonly PairingThrottle $throttle,
        private readonly PairingState $pairingState,
        private readonly ProgramProviderInterface $provider,
        private readonly PairingCheck $check,
        private readonly DeviceSession $deviceSession,
    ) {}

    /** @param array<string, string> $args */
    public function __invoke(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $base = RouteContext::fromRequest($request)->getBasePath();
        if (!SameOrigin::allows($request)) {
            return $this->refusal->render($response, self::REFUSED, $base . '/profil', 'Zpět na profil');
        }
        $body = $request->getParsedBody();
        $token = LoginLinkAction::token(is_array($body) ? ($body['kod'] ?? null) : null);
        if ($token === null) {
            $this->pairingState->linkFailed('linkExpired');
            $next = 'profil';
        } else {
            $ip = $this->clientIp->throttleKey($request);
            $next = Tracer::span('auth.pairing', 'POST /prihlaseni', fn(): string => $this->logIn($token, $ip));
        }

        return WriteResponse::redirect($request, $response, $base . '/' . $next, status: 303);
    }

    /** Where the reader lands, relative to the event: the login's landing, or Profil with the reason. */
    private function logIn(#[\SensitiveParameter] string $token, string $ip): string
    {
        $slug = $this->event->slug;
        if ($this->throttle->tooMany($slug, $ip)) {
            return $this->failed('busy', 'rate_limited');
        }
        $this->throttle->record($slug, $ip);
        try {
            $answer = $this->provider->exchangeLogin($token);
        } catch (ProgramUnavailableException|ProgramDataException $e) {
            Collector::collect($e);

            return $this->failed('linkUnavailable', 'provider_failed');
        }
        if ($answer->status !== PairingStatus::Approved) {
            return $this->failed('linkExpired', 'expired');
        }
        $earlier = $this->auth->identity();
        $next = $this->check->logIn($answer);
        if ($next === null) {
            if ($answer->sessionToken !== null) {
                $this->deviceSession->end($answer->sessionToken);
            }

            return $this->failed('linkExpired', 'provider_failed');
        }
        if ($earlier !== null) {
            $this->deviceSession->end($earlier->sessionToken);
        }

        return $next;
    }

    /** A line on Profil, and the outcome's tag; whoever is logged in stays so. */
    private function failed(string $code, string $outcome): string
    {
        $this->pairingState->linkFailed($code);
        Tracer::tag('pairing_outcome', $outcome);

        return 'profil';
    }
}
