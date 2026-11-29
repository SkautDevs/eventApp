<?php

declare(strict_types=1);

namespace App\Program;

/** The participant a device session is bound to, with their active registrations and their role. */
final readonly class Participant
{
    /**
     * @param int $id kissj's participant id
     * @param string|null $nickname null when kissj has none
     * @param list<Programme> $programmes
     * @param string|null $role kissj's role code (contract 4.1); null when kissj sends none
     */
    public function __construct(
        public int $id,
        public ?string $nickname,
        public array $programmes,
        public ?string $role = null,
    ) {}
}
