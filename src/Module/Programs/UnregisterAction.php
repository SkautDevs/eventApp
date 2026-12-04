<?php

declare(strict_types=1);

namespace App\Module\Programs;

use App\Auth\Authenticator;
use App\Http\FormField;
use App\Http\RefusalPage;
use App\Http\SameOrigin;
use App\Http\WriteResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Slim\Routing\RouteContext;

/**
 * POST /programy/{id}/odhlasit, the sheet's unregister form. A cross-site form or a reader
 * who is not paired gets a page of its own (403); otherwise RegistrationWriter writes and
 * leaves the toast, and the reader is sent back to the programme's deep link on the view
 * the form's `pohled` field names (WriteResponse: a redirect, or `{"next", "ok"}` for the
 * script, which refreshes the screens in place).
 */
final class UnregisterAction
{
    /** The 403 page's message for a cross-site form. */
    private const string CROSS_SITE = 'Zrušení zápisu se nepodařilo. Načti stránku a zkus to znovu.';

    public function __construct(
        private readonly RefusalPage $refusal,
        private readonly Authenticator $auth,
        private readonly RegistrationWriter $writer,
    ) {}

    /** @param array<string, string> $args */
    public function __invoke(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $base = RouteContext::fromRequest($request)->getBasePath();
        // a cross-site form must not unregister the reader from anything
        if (!SameOrigin::allows($request)) {
            return $this->refusal->render($response, self::CROSS_SITE, $base . '/programy', 'Zpět na program');
        }
        if ($this->auth->identity() === null) {
            return $this->refusal->render($response, RegistrationWriter::NOT_PAIRED . '.', $base . '/profil', 'Přihlásit se');
        }

        $outcome = $this->writer->write(
            false,
            (int) $args['id'],
            FormField::text((array) $request->getParsedBody(), 'pohled'),
        );

        return WriteResponse::redirect($request, $response, $outcome->next, $outcome->accepted);
    }
}
