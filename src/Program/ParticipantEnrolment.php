<?php

declare(strict_types=1);

namespace App\Program;

/** A participant who may register for programmes, i.e. a paid one, and the programmes they hold (contract 6.1). */
final readonly class ParticipantEnrolment
{
    /**
     * @param int $id kissj's participant id
     * @param string|null $role kissj's role code; null for none
     * @param string|null $subcamp kissj's subcamp code; null for none
     * @param list<int> $programmeIds each once; an auto-enrolled programme is never among them
     */
    public function __construct(
        public int $id,
        public ?string $role,
        public ?string $subcamp,
        public array $programmeIds,
    ) {}
}
