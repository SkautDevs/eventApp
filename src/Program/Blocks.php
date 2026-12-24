<?php

declare(strict_types=1);

namespace App\Program;

/**
 * Groups programmes into blocks. kissj lets a participant hold only one of two overlapping
 * programmes that take enrolment, whatever their sections (`conflict`), so each run of such
 * overlaps is one slot to pick for. The section only says whether a pick is asked for: a block
 * is required when one of its programmes is of a required section, and optional otherwise.
 *
 * Left out: an auto-enrolled (`preregistered`) programme, an open one, one of a section that is
 * not known, which Seznam and Harmonogram do not list, so Výběr does not either, and one without
 * both its dates or that ends at or before its start: it overlaps nothing, so the next programme
 * to start with it would be a second block under the same key. Two programmes that only touch,
 * one ending as the other starts, do not overlap.
 *
 * Pure: whose programmes these are, and whether they are over, is the caller's to decide.
 */
final class Blocks
{
    /**
     * @param list<Programme> $programmes in any order
     * @param array<int, Section> $sections keyed by id
     * @return list<Block> by start
     */
    public static function of(array $programmes, array $sections): array
    {
        $choices = array_filter(
            $programmes,
            static fn(Programme $programme): bool => $programme->takesEnrolment() && isset($sections[$programme->sectionId]),
        );
        usort($choices, static fn(Programme $a, Programme $b): int => [$a->start, $a->id] <=> [$b->start, $b->id]);

        $blocks = [];
        foreach ($choices as $programme) {
            if ($programme->start === null || $programme->end === null || $programme->end <= $programme->start) {
                continue;
            }
            $required = $sections[$programme->sectionId]->required;
            $running = array_pop($blocks);
            if ($running !== null && $programme->start < $running->end) {
                $blocks[] = new Block(
                    $running->key,
                    $running->start,
                    max($running->end, $programme->end),
                    [...$running->programmes, $programme],
                    $running->required || $required,
                );
                continue;
            }
            if ($running !== null) {
                $blocks[] = $running;
            }
            $blocks[] = new Block(
                'blok-' . $programme->start->format('YmdHi'),
                $programme->start,
                $programme->end,
                [$programme],
                $required,
            );
        }

        return $blocks;
    }

    /**
     * How many blocks hold no registered programme. One is enough for a block to be picked.
     *
     * @param list<Block> $blocks
     * @param list<int> $registeredIds programme ids
     */
    public static function missing(array $blocks, array $registeredIds): int
    {
        return count(array_filter(
            $blocks,
            static fn(Block $block): bool => !array_any(
                $block->programmes,
                static fn(Programme $programme): bool => in_array($programme->id, $registeredIds, true),
            ),
        ));
    }
}
