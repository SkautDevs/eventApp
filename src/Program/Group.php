<?php

declare(strict_types=1);

namespace App\Program;

/** The participant's troop or patrol (contract 6.1). */
final readonly class Group
{
    /**
     * @param 'troop'|'patrol' $kind
     * @param string $name never blank
     * @param string|null $leaderName the leader's full name; null for the leader itself, and for a leader without a name
     */
    public function __construct(
        public string $kind,
        public string $name,
        public ?string $leaderName,
    ) {}
}
