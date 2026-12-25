<?php

declare(strict_types=1);

namespace App\Module\Programs;

use App\Module\Programs\View\Sheet;
use App\Module\Programs\View\SheetFooter;
use App\Program\Programme;
use App\Program\RegistrationWindow;
use App\Program\Section;
use App\Time\Zone;

/**
 * A programme's sheet, the one dialog of the Program screen: its payload (buildDetail(),
 * one per programme id, for every view and the hash deep link) and what its footer offers
 * (footer()). Pure.
 */
final class SheetBuilder
{
    /** What every open programme's footer says, with a form or without (_sheet_form.twig). */
    public const string OPEN_LINE = 'Bez zápisu, stačí přijít.';

    /**
     * The sheet prints the location as given; only the cards and the list rows trim it.
     *
     * @param array<int, Section> $sections
     * @param array<int, string> $pageOfProgram
     * @param array<int, true> $registeredIds
     */
    public static function buildDetail(Programme $program, array $sections, array $pageOfProgram, array $registeredIds): Sheet
    {
        $section = $sections[$program->sectionId] ?? null;

        return new Sheet(
            id: $program->id,
            name: $program->name,
            when: Times::whenLabel($program),
            location: $program->location,
            perex: $program->perex,
            lector: $program->lector,
            tools: $program->tools,
            section: $section?->title,
            sectionDescription: $section?->description,
            page: $pageOfProgram[$program->id] ?? null,
            sectionId: $program->sectionId,
            registered: isset($registeredIds[$program->id]),
            // kissj's isAutoenrolled: fixed for its roles, never in a participant's own list
            preregistered: $program->preregistered,
            open: $program->open,
            images: $program->images,
            placeId: $program->placeId,
            targetSubcamps: $program->targetSubcamps,
            start: $program->start,
        );
    }

    /**
     * The sheet's `Pro` fact for a programme offered to some subcamps only: their names in
     * the programme's order, joined by `, ` with ` a ` before the last, then ` subcamp`
     * (`Oranžový a Zelený subcamp`). A code $names does not name shows as itself. Null for a
     * programme offered to every subcamp.
     *
     * @param list<string> $codes the programme's targetSubcamps
     * @param array<string, string> $names code => name, as getSubcampNames() gives them
     */
    public static function audience(array $codes, array $names): ?string
    {
        if ($codes === []) {
            return null;
        }

        return self::listed(array_map(static fn(string $code): string => $names[$code] ?? $code, $codes)) . ' subcamp';
    }

    /**
     * What a sheet's footer offers: an open programme first, whatever the window (openFooter());
     * then not paired; then a window that is not open, by
     * why; then, paired and open, nothing for a preregistered programme, the lock of one that
     * has started, else unregister, a swap or register. Null when the participant's own list
     * could not be read: "register" would be a guess.
     *
     * Only the sheet's `open`, `preregistered`, `start` and `registered` are read.
     *
     * @param list<Programme> $swapFrom what a register would clash with (swapFrom())
     */
    public static function footer(Sheet $detail, bool $paired, bool $mineRead, RegistrationWindow $window, \DateTimeImmutable $now, array $swapFrom = []): ?SheetFooter
    {
        if ($detail->open) {
            return self::openFooter($detail, $paired && $mineRead, $now);
        }
        if (!$paired) {
            return new SheetFooter('unpaired', null);
        }
        $closed = self::closedWindow($window, $now);
        if ($closed !== null) {
            return $closed;
        }
        if ($detail->preregistered) {
            return new SheetFooter('fixed', null);
        }
        // kissj's `started`: the start itself already locks
        if ($detail->start !== null && $detail->start <= $now) {
            return new SheetFooter('started', 'Program už začal, zápis už nejde změnit.');
        }
        if (!$mineRead) {
            return null;
        }
        if ($detail->registered) {
            return new SheetFooter('unregister', null);
        }

        return $swapFrom === [] ? new SheetFooter('register', null) : new SheetFooter(
            'swap',
            self::swapLine(array_map(static fn(Programme $programme): string => $programme->name, $swapFrom)),
            array_map(static fn(Programme $programme): int => $programme->id, $swapFrom),
        );
    }

    /**
     * An open programme's: the line that anyone can come, to everybody and at any time. With it a
     * reader whose own list was read may add the programme to Moje or remove it, until it starts.
     */
    private static function openFooter(Sheet $detail, bool $mineKnown, \DateTimeImmutable $now): SheetFooter
    {
        if (!$mineKnown || ($detail->start !== null && $detail->start <= $now)) {
            return new SheetFooter('open', self::OPEN_LINE);
        }

        return new SheetFooter($detail->registered ? 'remove' : 'add', null);
    }

    /**
     * The programmes the reader has to give up for $target, by kissj's rule for `conflict`:
     * the ones they hold that take enrolment and overlap it, when it takes enrolment too,
     * whatever their sections. One that ends as the other starts does not overlap.
     * In the order they start.
     *
     * @param array<Programme> $held the reader's programmes; an auto-enrolled or open one never counts
     * @return list<Programme>
     */
    public static function swapFrom(Programme $target, array $held): array
    {
        if (!$target->takesEnrolment()) {
            return [];
        }
        $overlapping = array_values(array_filter(
            $held,
            static fn(Programme $programme): bool => $programme->id !== $target->id
                && $programme->takesEnrolment()
                && $programme->start !== null && $programme->end !== null && $target->start !== null && $target->end !== null
                && $programme->start < $target->end && $target->start < $programme->end,
        ));
        usort($overlapping, static fn(Programme $a, Programme $b): int => [$a->start, $a->id] <=> [$b->start, $b->id]);

        return $overlapping;
    }

    /** @param non-empty-list<string> $names */
    private static function swapLine(array $names): string
    {
        return 'Máš zapsáno: ' . self::listed($names) . '. Přihlášením sem se z ' . (count($names) === 1 ? 'něj' : 'nich') . ' odhlásíš.';
    }

    /**
     * `A`, `A a B`, `A, B a C`.
     *
     * @param non-empty-list<string> $names
     */
    private static function listed(array $names): string
    {
        $last = array_pop($names);

        return ($names === [] ? '' : implode(', ', $names) . ' a ') . $last;
    }

    /**
     * Why the window is not open, as a sheet's footer (`before`, `after` or `none`, each with
     * its line, which Výběr shows on top too); null while it is open.
     */
    public static function closedWindow(RegistrationWindow $window, \DateTimeImmutable $now): ?SheetFooter
    {
        $state = $window->state($now);
        if ($state === 'before' && $window->start !== null) {
            $start = $window->start->setTimezone(Zone::prague());

            return new SheetFooter('before', 'Přihlašování začne ' . $start->format('j. n. Y \\v ' . Times::CLOCK));
        }

        return match ($state) {
            'open' => null,
            'after' => new SheetFooter('after', 'Přihlašování skončilo'),
            default => new SheetFooter('none', 'Přihlašování zatím není otevřené'),
        };
    }
}
