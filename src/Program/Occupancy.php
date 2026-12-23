<?php

declare(strict_types=1);

namespace App\Program;

/**
 * How full a programme is at the moment of the read (contract 6.0). An admin's assignment
 * ignores the capacity, so `enrolled` can exceed it: such a programme is full, with no
 * negative number of free places. The write decides, never this.
 */
final readonly class Occupancy
{
    public function __construct(public int $capacity, public int $enrolled) {}

    public function free(): int
    {
        return max(0, $this->capacity - $this->enrolled);
    }

    public function isFull(): bool
    {
        return $this->free() === 0;
    }
}
