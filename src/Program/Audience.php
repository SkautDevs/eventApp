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
}
