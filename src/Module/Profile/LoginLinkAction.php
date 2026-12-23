<?php

declare(strict_types=1);

namespace App\Module\Profile;

use App\Auth\Authenticator;
use App\Auth\PairingState;
use App\EventConfig;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Slim\Routing\RouteContext;
use Slim\Views\Twig;

/**
 * GET /prihlaseni?kod=<64 hex>&ucastnik=<participant id>: the address KissJ gives out (a
 * button or a QR code there), with a one-time login token in it and whose it is. The page
 * only asks for the tap that posts the token (LoginConfirmAction): it checks the token's
 * shape and asks kissj nothing, so a link preview cannot use the token up. A missing or
 * malformed one goes to Profil, which says that the address is no longer valid.
 *
 * A browser already logged in as that participant has nothing to confirm and goes straight
 * to Program (Profil on an event without it). The token stays unused and nothing is
 * written, so a forged id can only open the app for whoever is logged in here anyway. Any
 * other id, and a missing or malformed one, gets the page.
 *
 * The token is a secret until it is used or expires: the page shows it nowhere but in the
 * form's hidden field, and the route's AdminHeadersMiddleware keeps the address out of
 * every cache and Referer.
 */
final class LoginLinkAction
{
    public function __construct(
        private readonly Authenticator $auth,
        private readonly PairingState $pairingState,
        private readonly EventConfig $event,
        private readonly Twig $twig,
    ) {}

    /** The login token a query or a form sent as `kod`: 64 lowercase hex, or null. */
    public static function token(#[\SensitiveParameter] mixed $value): ?string
    {
        return is_string($value) && preg_match('/^[0-9a-f]{64}\z/', $value) === 1 ? $value : null;
    }

    /** The participant id a query sent as `ucastnik`: one to ten digits, at least 1, nothing around them, else null. */
    public static function participantId(mixed $value): ?int
    {
        if (!is_string($value) || preg_match('/^[0-9]{1,10}\z/', $value) !== 1) {
            return null;
        }
        $id = (int) $value;

        return $id >= 1 ? $id : null;
    }

    /** @param array<string, string> $args */
    public function __invoke(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $query = $request->getQueryParams();
        $token = self::token($query['kod'] ?? null);
        if ($token === null) {
            $this->pairingState->linkFailed('linkExpired');

            return $response
                ->withHeader('Location', RouteContext::fromRequest($request)->getBasePath() . '/profil')
                ->withStatus(302);
        }

        $identity = $this->auth->identity();
        if ($identity !== null && self::participantId($query['ucastnik'] ?? null) === $identity->participantId) {
            $next = $this->event->isEnabled('programs') ? '/programy' : '/profil';

            return $response
                ->withHeader('Location', RouteContext::fromRequest($request)->getBasePath() . $next)
                ->withStatus(302);
        }

        return $this->twig->render($response, 'login.twig', ['kod' => $token, 'paired' => $identity !== null]);
    }
}
