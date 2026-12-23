<?php

declare(strict_types=1);

namespace App\Program;

/** One of the deals KissJ offers the participant beside the registration: a training, a form (contract 6.1). */
final readonly class Deal
{
    /**
     * @param string $slug kissj's code of the deal, e.g. `sfh`
     * @param string $name its Czech name
     * @param string|null $url the participant's own link to it, null when there is none; a
     *                         secret, because it carries the deal's token: never logged
     */
    public function __construct(
        public string $slug,
        public string $name,
        public bool $done,
        public ?string $url,
    ) {}
}
