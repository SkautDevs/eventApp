<?php

declare(strict_types=1);

namespace App\Program;

/** The participant's troop or patrol (contract 6.1; the leader's phone came with kissj's API 4.0.0). */
final readonly class Group
{
    /**
     * @param 'troop'|'patrol' $kind
     * @param string $name never blank
     * @param string|null $leaderName the leader's full name; null for the leader itself, and for a leader without a name
     * @param string|null $leaderPhone as the leader typed it; null for the leader itself, and for a leader without a phone
     */
    public function __construct(
        public string $kind,
        public string $name,
        public ?string $leaderName,
        public ?string $leaderPhone,
    ) {}
}
