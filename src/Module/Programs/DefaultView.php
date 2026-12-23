<?php

declare(strict_types=1);

namespace App\Module\Programs;

use App\EventConfig;
use App\Module\Home\HomeModel;
use App\Program\Blocks;
use App\Program\Programme;
use App\Program\Section;
use App\Time\Zone;

/**
 * The view the Program screen's own address (/programy) shows: Výběr while the event has
 * blocks and has not started, Harmonogram otherwise, an event without dates included.
 * maths.js's defaultView() is the same rule on the phone's clock, for a stored copy that
 * outlives the start.
 */
final class DefaultView
{
    /**
     * Whether the event has blocks, and so a Výběr. Asked of every programme, not of those
     * offered to one reader: the pill is the event's, the same for everybody.
     *
     * @param list<Programme> $programmes
     * @param array<int, Section> $sections keyed by id
     */
    public static function hasChoice(array $programmes, array $sections): bool
    {
        return Blocks::of($programmes, $sections) !== [];
    }

    /** @return 'choice'|'timeline' */
    public static function of(EventConfig $event, bool $hasChoice, \DateTimeImmutable $now): string
    {
        return $hasChoice && HomeModel::phase($event, $now) === 'before' ? 'choice' : 'timeline';
    }

    /** The event's first day at 00:00 in Prague as DATE_ATOM, when the default changes; null without dates. */
    public static function eventStart(EventConfig $event): ?string
    {
        return $event->dates === null
            ? null
            : (new \DateTimeImmutable($event->dates->start . ' 00:00', Zone::prague()))->format(\DATE_ATOM);
    }
}
