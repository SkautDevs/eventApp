<?php

declare(strict_types=1);

namespace App\Module\Programs;

use App\Module\Programs\View\ChoiceBlock;
use App\Module\Programs\View\ChoiceCard;
use App\Program\Block;
use App\Program\Occupancy;
use App\Program\Programme;
use App\Program\Section;

/**
 * Výběr, the Program screen's view of the time blocks (Blocks::of()): one row per block
 * with what the reader holds in it, and the block's programmes inside. Pure.
 */
final class ChoiceBuilder
{
    /**
     * @param list<Block> $blocks of the programmes shown to the reader
     * @param array<int, Section> $sections keyed by id
     * @param list<int> $registeredIds the reader's programme ids
     * @param bool $mineRead whether the reader's own list was read: only then does a block say
     *                       what they hold, or that they hold nothing
     * @param bool $canStillPick false once the enrolment window is known to be over or missing
     *                           (Pending::canStillPick()): then no block offers a pick
     * @param \DateTimeImmutable $now a block whose programmes have all started offers none either
     * @param array<int, Occupancy> $occupancy keyed by programme id; one it lacks shows no places
     * @param \Closure(Programme): string $href the link to a programme's sheet
     * @return list<ChoiceBlock>
     */
    public static function build(array $blocks, array $sections, array $registeredIds, bool $mineRead, bool $canStillPick, \DateTimeImmutable $now, array $occupancy, \Closure $href): array
    {
        return array_map(static function (Block $block) use ($sections, $registeredIds, $mineRead, $canStillPick, $now, $occupancy, $href): ChoiceBlock {
            $programmes = $block->programmes;
            usort($programmes, static fn(Programme $a, Programme $b): int => Times::start($a) <=> Times::start($b) ?: strcmp($a->name, $b->name));

            $cards = [];
            $picked = [];
            foreach ($programmes as $programme) {
                $registered = $mineRead && in_array($programme->id, $registeredIds, true);
                if ($registered) {
                    $picked[] = $programme->name;
                }
                $location = trim($programme->location ?? '');
                $cards[] = new ChoiceCard(
                    id: $programme->id,
                    name: $programme->name,
                    section: ($sections[$programme->sectionId] ?? null)->title ?? '',
                    location: $location === '' ? null : $location,
                    registered: $registered,
                    places: self::places($occupancy[$programme->id] ?? null),
                    href: $href($programme),
                );
            }

            $offersPick = $canStillPick && array_any($programmes, static fn(Programme $programme): bool => $programme->start > $now);

            return new ChoiceBlock(
                key: $block->key,
                label: self::label($block),
                claims: $mineRead,
                picked: $picked === [] ? null : implode(', ', $picked),
                unpicked: ($offersPick ? self::pickFrom($block) : null) ?? 'Nevybráno',
                optional: !$block->required,
                cards: $cards,
            );
        }, $blocks);
    }

    /** `Vybrat z nabídky 3 programů`, the words of an unpicked block and of its gap on Moje; null for a block of one. */
    public static function pickFrom(Block $block): ?string
    {
        $count = count($block->programmes);

        return $count > 1 ? sprintf('Vybrat z nabídky %d programů', $count) : null;
    }

    /** `Volno 8 z 30`, `Plno`, or null when the programme's occupancy is not known. */
    public static function places(?Occupancy $occupancy): ?string
    {
        return match (true) {
            $occupancy === null => null,
            $occupancy->isFull() => 'Plno',
            default => sprintf('Volno %d z %d', $occupancy->free(), $occupancy->capacity),
        };
    }

    /**
     * `Čt 20. 5. · 9:00–12:30`; a block that runs past midnight names both days, as Kdy does:
     * `Pá 21. 5. · 22:00 – so 22. 5. 1:30`. One ending at midnight ends the evening it began on.
     */
    private static function label(Block $block): string
    {
        $day = $block->start->format('Y-m-d');
        $endDay = $block->end->modify('-1 second')->format('Y-m-d');
        $label = Times::dayLabel($day);

        return mb_strtoupper(mb_substr($label, 0, 1)) . mb_substr($label, 1) . ' · ' . $block->start->format(Times::CLOCK)
            . ($endDay === $day ? '–' : ' – ' . Times::dayLabel($endDay) . ' ') . $block->end->format(Times::CLOCK);
    }
}
