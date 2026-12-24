<?php

declare(strict_types=1);

namespace App\Module\Programs;

use App\Auth\Authenticator;
use App\Http\FormField;
use App\Http\RefusalPage;
use App\Http\SameOrigin;
use App\Http\WriteResponse;
use App\Program\ProgramProviderInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Slim\Routing\RouteContext;

/**
 * POST /programy/{id}/vymenit, the sheet's swap form: the programme in exchange for the ones
 * its `misto[]` fields name, the ones the sheet's line told the reader about. A cross-site
 * form or a reader who is not paired gets a page of its own (403); a list withdrawFrom() does
 * not accept is refused with the toast alone; otherwise RegistrationWriter writes and
 * leaves the toast, and the reader is sent back to the programme's deep link on the view
 * the form's `pohled` field names (WriteResponse: a redirect, or `{"next", "ok"}` for the
 * script, which refreshes the screens in place).
 */
final class SwapAction
{
    /** The 403 page's message for a cross-site form. */
    private const string CROSS_SITE = 'Zápis na program se nepodařil. Načti stránku a zkus to znovu.';

    public function __construct(
        private readonly RefusalPage $refusal,
        private readonly Authenticator $auth,
        private readonly RegistrationWriter $writer,
    ) {}

    /** @param array<string, string> $args */
    public function __invoke(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $base = RouteContext::fromRequest($request)->getBasePath();
        // a cross-site form must not change what the reader holds
        if (!SameOrigin::allows($request)) {
            return $this->refusal->render($response, self::CROSS_SITE, $base . '/programy', 'Zpět na program');
        }
        if ($this->auth->identity() === null) {
            return $this->refusal->render($response, RegistrationWriter::NOT_PAIRED . '.', $base . '/profil', 'Přihlásit se');
        }

        $fields = (array) $request->getParsedBody();
        $outcome = $this->writer->swap((int) $args['id'], self::withdrawFrom($fields['misto'] ?? null), FormField::text($fields, 'pohled'));

        return WriteResponse::redirect($request, $response, $outcome->next, $outcome->accepted);
    }

    /**
     * The form's `misto[]`: one to ProgramProviderInterface::SWAP_LIMIT distinct positive
     * integers, in the form's order. Anything else is no list at all, [].
     *
     * @return list<int>
     */
    private static function withdrawFrom(mixed $field): array
    {
        if (!is_array($field) || count($field) > ProgramProviderInterface::SWAP_LIMIT) {
            return [];
        }
        $ids = [];
        foreach ($field as $value) {
            // eighteen digits stay an integer
            if (!is_string($value) || preg_match('/^[1-9]\d{0,17}\z/', $value) !== 1 || in_array((int) $value, $ids, true)) {
                return [];
            }
            $ids[] = (int) $value;
        }

        return $ids;
    }
}
