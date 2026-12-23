<?php

declare(strict_types=1);

namespace App\Program;

/** One deal of the event and the participants who have not finished it (contract 6.1). */
final readonly class DealGroup
{
    /**
     * @param string $slug kissj's code of the deal, e.g. `sfh`
     * @param string $name its Czech name
     * @param list<int> $participantIds kissj's participant ids, each once; empty when everybody has finished it
     */
    public function __construct(
        public string $slug,
        public string $name,
        public array $participantIds,
    ) {}
}
