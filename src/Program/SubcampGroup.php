<?php

declare(strict_types=1);

namespace App\Program;

/** One kissj subcamp and the participants in it (contract 4.2). */
final readonly class SubcampGroup
{
    /**
     * @param string $subcamp kissj's subcamp code, e.g. `orange`
     * @param list<int> $participantIds kissj's participant ids, each once
     */
    public function __construct(
        public string $subcamp,
        public array $participantIds,
    ) {}
}
