<?php

declare(strict_types=1);

namespace App\Module\Programs;

use App\Module\Programs\View\Day;
use App\Module\Programs\View\Gap;
use App\Module\Programs\View\ListItem;
use App\Program\Block;
use App\Program\Programme;

/**
 * Seznam and Moje, the Program screen's two lists: programmes grouped by calendar day,
 * every day rendered one after the other, and Moje's gaps among them. Pure.
 */
final class DayListBuilder
{
    /**
     * Seznam and Moje group by day, like the timeline, but do not page: every day is
     * rendered and the reader scrolls through all of them — a day with nothing on it
     * simply does not exist in the list. One shape for both; the template decides what
     * each view shows of it (only Seznam dims).
     *
     * @param list<Programme> $programs
     * @param array<int, true> $registeredIds the participant's programme ids
     * @param bool $mineRead whether the personal list was read: only then is anything dimmed
     * @return list<Day<ListItem>>
     */
    public static function buildDays(array $programs, array $registeredIds, bool $mineRead): array
    {
        $byDay = [];
        foreach ($programs as $program) {
            $byDay[Times::dayOf($program)][] = $program;
        }
        ksort($byDay);

        $days = [];
        foreach ($byDay as $day => $dayPrograms) {
            usort($dayPrograms, static fn(Programme $a, Programme $b): int => Times::start($a)->getTimestamp() <=> Times::start($b)->getTimestamp());
            $days[] = new Day(
                key: self::key($day),
                day: $day,
                label: Times::dayLabel($day),
                items: array_map(static function (Programme $p) use ($registeredIds, $mineRead): ListItem {
                    $start = Times::start($p);
                    $end = Times::end($p);
                    $registered = isset($registeredIds[$p->id]);
                    $location = trim($p->location ?? '');

                    return new ListItem(
                        id: $p->id,
                        // the sheet's hash the row links to, as Sheet::$sectionId has it
                        sectionId: $p->sectionId,
                        name: $p->name,
                        time: $start->format(Times::CLOCK),
                        until: self::until($start, $end),
                        range: $start->format(Times::CLOCK) . '–' . $end->format(Times::CLOCK),
                        start: Times::instant($start),
                        end: Times::instant($end),
                        location: $location === '' ? null : $location,
                        perex: $p->perex,
                        registered: $registered,
                        // a preregistered or an open programme is never dimmed: see TimelineBuilder::buildCard()
                        dimmed: $mineRead && !$registered && !$p->preregistered && !$p->open,
                        open: $p->open,
                        // the row shows the first photo only, as a thumbnail
                        thumb: $p->images[0]->thumbUrl ?? null,
                    );
                }, $dayPrograms),
            );
        }

        return $days;
    }

    /**
     * Moje's $days with a Gap for each of $blocks, in the day it starts on and before a
     * programme that starts with it; a day without programmes is made for it.
     *
     * A gap keeps its own block's time, and leads to the block of $shown that holds its
     * programmes, with that one's number of them. The two are the same block unless Výběr
     * shows the reader a programme they may not enrol in (Audience::shows() is more lenient
     * than canEnrol()), which may start a block earlier or join two. Never less: what they may
     * enrol in or hold is always shown.
     *
     * @param list<Day> $days
     * @param list<Block> $blocks the reader's still to pick (Pending::unpicked())
     * @param string $choiceAddress the address of Výběr
     * @param list<Block> $shown Výběr's blocks
     * @return list<Day>
     */
    public static function withGaps(array $days, array $blocks, string $choiceAddress, array $shown): array
    {
        $byKey = array_column($days, null, 'key');
        foreach ($blocks as $block) {
            $day = $block->start->format('Y-m-d');
            $key = self::key($day);
            $items = [self::gap($block, $choiceAddress, $shown), ...($byKey[$key]->items ?? [])];
            usort($items, static fn(ListItem|Gap $a, ListItem|Gap $b): int => new \DateTimeImmutable($a->start) <=> new \DateTimeImmutable($b->start));
            $byKey[$key] = new Day($key, $day, Times::dayLabel($day), $items);
        }
        ksort($byKey);

        return array_values($byKey);
    }

    /** @param list<Block> $shown Výběr's blocks */
    private static function gap(Block $block, string $choiceAddress, array $shown): Gap
    {
        $onChoice = array_find($shown, static fn(Block $candidate): bool => array_any(
            $candidate->programmes,
            static fn(Programme $programme): bool => $programme->id === $block->programmes[0]->id,
        )) ?? throw new \LogicException('A block the reader can pick in is always on Výběr');

        return new Gap(
            key: 'gap-' . $block->key,
            blockKey: $onChoice->key,
            time: $block->start->format(Times::CLOCK),
            until: self::until($block->start, $block->end),
            start: Times::instant($block->start),
            end: Times::instant($block->end),
            label: ChoiceBuilder::pickFrom($onChoice) ?? 'Vybrat program',
            href: $choiceAddress . '#' . $onChoice->key,
        );
    }

    private static function key(string $day): string
    {
        return 'day-' . (new \DateTimeImmutable($day))->format('Ymd');
    }

    /** `do 12:30`; a run into another day names the day it ends on, as every other label of one does. */
    private static function until(\DateTimeImmutable $start, \DateTimeImmutable $end): string
    {
        $day = $end > $start->modify('tomorrow') ? Times::dayLabel($end->format('Y-m-d')) . ' ' : '';

        return 'do ' . $day . $end->format(Times::CLOCK);
    }
}
