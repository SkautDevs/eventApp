<?php

declare(strict_types=1);

namespace App\Program;

/**
 * Whom Program shows a programme to: kissj's subcamp rule (`isForSubcamp()`, contract 4.2)
 * and a lenient role rule of eventApp's own, read so that missing data never hides a
 * programme from the reader it may be for. The role rule is not kissj's: an empty
 * `targetRoles` is shown to every role here by the spec's choice, while kissj treats an
 * empty `targetRoles` as offered to nobody and refuses every enrolment in it (`wrongRole`).
 *
 * - No reader (not paired, or the participant could not be read): every programme.
 * - A reader whose role is `ot` (Organizační tým): every programme.
 * - A programme the reader is registered for: shown, whatever its targets.
 * - Otherwise shown when both hold: its `targetRoles` is empty (every role, eventApp's
 *   choice), the reader's role is unknown, or the role is in the list; and its
 *   `targetSubcamps` is empty or holds the reader's subcamp (a reader without a subcamp
 *   sees only programmes for every subcamp, as kissj's `isForSubcamp()` decides).
 *
 * Pure: nothing is read here, and nothing but Program is filtered with it.
 */
final class Audience
{
    /** the role that sees every programme */
    public const string EVERYTHING_ROLE = 'ot';

    /**
     * @param array<int, true> $registeredIds the reader's programme ids, as the schedule builders key them
     */
    public static function shows(Programme $programme, ?Participant $reader, array $registeredIds): bool
    {
        if ($reader === null || $reader->role === self::EVERYTHING_ROLE || isset($registeredIds[$programme->id])) {
            return true;
        }
        $role = $programme->targetRoles === []
            || $reader->role === null
            || in_array($reader->role, $programme->targetRoles, true);
        $subcamp = $programme->targetSubcamps === []
            || ($reader->subcamp !== null && in_array($reader->subcamp, $programme->targetSubcamps, true));

        return $role && $subcamp;
    }

    /**
     * The programmes shown to $reader, in their order; the registered ones are the reader's own.
     *
     * @param list<Programme> $programmes
     * @return list<Programme>
     */
    public static function filter(array $programmes, ?Participant $reader): array
    {
        if ($reader === null) {
            return $programmes;
        }
        $registeredIds = [];
        foreach ($reader->programmes as $programme) {
            $registeredIds[$programme->id] = true;
        }

        return array_values(array_filter(
            $programmes,
            static fn(Programme $programme): bool => self::shows($programme, $reader, $registeredIds),
        ));
    }

    /**
     * The reader's own programmes: their registered ones, then every auto-enrolled
     * (`preregistered`) programme of $all that kissj auto-enrols them in. kissj stores no
     * enrolment for those, so the participant's list never carries one. The rule is
     * kissj's, not the lenient display rule of shows(): the reader's role is known and in
     * `targetRoles` (an empty list is nobody), and `targetSubcamps` is empty or holds
     * their subcamp. Role `ot` has no shortcut here.
     *
     * @param list<Programme> $all
     * @return list<Programme>
     */
    public static function mine(array $all, Participant $reader): array
    {
        $mine = $reader->programmes;
        $ownIds = array_map(static fn(Programme $programme): int => $programme->id, $mine);
        $autoenrolled = array_filter(
            $all,
            static fn(Programme $programme): bool => $programme->preregistered
                && in_array($programme->id, $ownIds, true) === false
                && self::isOfferedTo($programme, $reader),
        );

        return [...$mine, ...$autoenrolled];
    }

    /**
     * Whether kissj lets $reader enrol in $programme, its time, places and window aside: one that
     * takes enrolment, neither auto-enrolled nor open, and offered to them by kissj's strict rule.
     * Role `ot` has no shortcut.
     */
    public static function canEnrol(Programme $programme, Participant $reader): bool
    {
        return $programme->takesEnrolment() && self::isOfferedTo($programme, $reader);
    }

    /**
     * kissj's rule: the reader's role is known and in `targetRoles` (an empty list is nobody),
     * and `targetSubcamps` is empty or holds their subcamp.
     */
    private static function isOfferedTo(Programme $programme, Participant $reader): bool
    {
        return $reader->role !== null
            && in_array($reader->role, $programme->targetRoles, true)
            && ($programme->targetSubcamps === []
                || ($reader->subcamp !== null && in_array($reader->subcamp, $programme->targetSubcamps, true)));
    }
}
