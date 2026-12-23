<?php

declare(strict_types=1);

namespace App\Program;

/**
 * What a participant still has to do in KissJ and on Výběr. Domů's checklist, a reader's view
 * of a reminder and the organisers' reminder targets all read it here, so they agree.
 *
 * The blocks are those of the programmes the participant may enrol in by kissj's strict rule
 * (Audience::canEnrol()), not of everything Program shows them. A programme they hold without
 * being offered it, which an organiser assigned, still fills its slot: kissj refuses whatever
 * overlaps it. A block is left out once every programme on offer in it has started, because
 * kissj then refuses them all (`started`), and nobody is asked to pick what is gone.
 *
 * Pure. The registration window is considered by holding() and canStillPick() only: the
 * checklist words its states itself.
 */
final class Pending
{
    /**
     * The blocks the reader can still pick in, or change.
     *
     * @param list<Programme> $programmes every programme of the event
     * @param array<int, Section> $sections keyed by id
     * @return list<Block>
     */
    public static function blocksFor(Participant $reader, array $programmes, array $sections, \DateTimeImmutable $now): array
    {
        $heldIds = self::heldIds($reader);
        $slots = Blocks::of(array_values(array_filter(
            $programmes,
            static fn(Programme $programme): bool => Audience::canEnrol($programme, $reader) || in_array($programme->id, $heldIds, true),
        )), $sections);

        return array_values(array_filter($slots, static fn(Block $block): bool => array_any(
            $block->programmes,
            static fn(Programme $programme): bool => $programme->start > $now && Audience::canEnrol($programme, $reader),
        )));
    }

    /**
     * `programmes` while a block is missing, and `deal:<slug>` for each deal not done.
     *
     * @param list<Block> $blocks the reader's, of blocksFor()
     * @return list<string>
     */
    public static function of(Participant $reader, array $blocks): array
    {
        $pending = self::missingBlocks($reader, $blocks) > 0 ? ['programmes'] : [];
        foreach ($reader->registration->deals ?? [] as $deal) {
            if (!$deal->done) {
                $pending[] = 'deal:' . $deal->slug;
            }
        }

        return $pending;
    }

    /**
     * of(), as far as it is known to hold at $now, which is what a reminder may be listed for:
     * `programmes` only while canStillPick() and with every read it depends on, a deal always,
     * because it is on the reader alone.
     *
     * @param list<Programme>|null $programmes every programme of the event; null when they were not read
     * @param array<int, Section>|null $sections keyed by id; null when they were not read
     * @param RegistrationWindow|null $window null when it was not read
     * @return list<string>
     */
    public static function holding(Participant $reader, ?array $programmes, ?array $sections, ?RegistrationWindow $window, \DateTimeImmutable $now): array
    {
        $known = $programmes !== null && $sections !== null && $window !== null && self::canStillPick($window, $now);

        return self::of($reader, $known ? self::blocksFor($reader, $programmes, $sections, $now) : []);
    }

    /** Whether asking for programmes makes sense: the window is ahead or open, not over nor missing. */
    public static function canStillPick(RegistrationWindow $window, \DateTimeImmutable $now): bool
    {
        return in_array($window->state($now), ['before', 'open'], true);
    }

    /**
     * How many blocks the reader has yet to pick in: none while they cannot enrol
     * (mayEnrol()).
     *
     * @param list<Block> $blocks the reader's, of blocksFor()
     */
    public static function missingBlocks(Participant $reader, array $blocks): int
    {
        return self::mayEnrol($reader) ? Blocks::missing($blocks, self::heldIds($reader)) : 0;
    }

    /** kissj lets only a paid participant enrol; one whose registration is not known is not held back. */
    public static function mayEnrol(Participant $reader): bool
    {
        return $reader->registration === null || $reader->registration->status === 'paid';
    }

    /**
     * The ids of the participants for whom of() says `programmes`, in the order given.
     *
     * The blocks are built once per role, subcamp and set of programmes held without being
     * offered them, which is what they depend on, and not once per participant.
     *
     * @param list<ParticipantEnrolment> $enrolments paid participants, as getEnrolments() lists them
     * @param list<Programme> $programmes every programme of the event
     * @param array<int, Section> $sections keyed by id
     * @return list<int>
     */
    public static function participantsMissingProgrammes(array $enrolments, array $programmes, array $sections, \DateTimeImmutable $now): array
    {
        $byId = [];
        foreach ($programmes as $programme) {
            $byId[$programme->id] ??= $programme;
        }

        $missing = [];
        $blocks = [];
        foreach ($enrolments as $enrolment) {
            $held = array_values(array_intersect_key($byId, array_flip($enrolment->programmeIds)));
            $reader = new Participant($enrolment->id, null, $held, $enrolment->role, $enrolment->subcamp);
            $assignedIds = [];
            foreach ($held as $programme) {
                if (!Audience::canEnrol($programme, $reader)) {
                    $assignedIds[] = $programme->id;
                }
            }
            $group = serialize([$enrolment->role, $enrolment->subcamp, $assignedIds]);
            $blocks[$group] ??= self::blocksFor($reader, $programmes, $sections, $now);
            if (self::missingBlocks($reader, $blocks[$group]) > 0) {
                $missing[] = $enrolment->id;
            }
        }

        return $missing;
    }

    /** @return list<int> */
    private static function heldIds(Participant $reader): array
    {
        return array_map(static fn(Programme $programme): int => $programme->id, $reader->programmes);
    }
}
