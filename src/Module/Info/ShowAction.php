<?php

declare(strict_types=1);

namespace App\Module\Info;

use App\Inbox\Submission;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * GET /nastenka, /nastenka/rozcestnik and, with `inbox`, /nastenka/zpravy: the one Nástěnka
 * screen (InfoScreen), painted on the view the route's `view` argument names, with the
 * Zprávy view's form empty.
 */
final class ShowAction
{
    public function __construct(private readonly InfoScreen $screen) {}

    /** @param array<string, string> $args */
    public function __invoke(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $view = match ($args['view'] ?? null) {
            'links' => 'links',
            'inbox' => 'inbox',
            default => 'news',
        };

        return $this->screen->render($request, $response, $view, Submission::empty(), []);
    }
}
