<?php

declare(strict_types=1);

namespace App\Http;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Where a write sends the reader once it is done. A plain form POST (no JavaScript, or
 * www/js/shell/write.js falling back after an answer it cannot use) is redirected there.
 * The script sends the form with `X-Write: 1` instead and gets the address as
 * `{"next": "<location>"}`, which it lands on with `location.replace()`: a redirect it
 * followed would leave the POST's own history entry behind the landing. A register,
 * unregister or swap adds `"ok": true|false`, whether the provider took it, and the script then
 * refreshes the screens in place instead of landing; `next` stays its fallback.
 */
final class WriteResponse
{
    /** The request header shell/write.js sends with a write. */
    public const string HEADER = 'X-Write';

    /** @param ?bool $ok whether the provider took the write; null leaves `ok` out of the script's answer
     *  @param int $status the plain form's redirect */
    public static function redirect(
        ServerRequestInterface $request,
        ResponseInterface $response,
        string $location,
        ?bool $ok = null,
        int $status = 302,
    ): ResponseInterface {
        if ($request->getHeaderLine(self::HEADER) !== '1') {
            return $response->withHeader('Location', $location)->withStatus($status);
        }
        $body = $ok === null ? ['next' => $location] : ['next' => $location, 'ok' => $ok];
        $response->getBody()->write((string) json_encode($body, JSON_UNESCAPED_SLASHES));

        return $response
            ->withHeader('Content-Type', 'application/json')
            ->withHeader('Cache-Control', 'no-store')
            ->withStatus(200);
    }
}
