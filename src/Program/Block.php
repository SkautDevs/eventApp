<?php

declare(strict_types=1);

namespace App\Program;

/**
 * One time slot out of which a reader picks a programme: a run of overlapping programmes
 * of exclusive sections, built by Blocks::of(). It runs from its first programme's start
 * to the latest end among them.
 */
final readonly class Block
{
    /**
     * @param string $key `blok-<YmdHi>` of the start
     * @param list<Programme> $programmes by start, then id; never empty
     */
    public function __construct(
        public string $key,
        public \DateTimeImmutable $start,
        public \DateTimeImmutable $end,
        public array $programmes,
    ) {}
}
