<?php

declare(strict_types=1);

namespace App\Program;

/** One kissj role and the participants who hold it (contract 4.1). */
final readonly class RoleGroup
{
    /**
     * @param string $role kissj's role code, e.g. `ist` or `tl`
     * @param list<int> $participantIds kissj's participant ids, each once
     */
    public function __construct(
        public string $role,
        public array $participantIds,
    ) {}
}
