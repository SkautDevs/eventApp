<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Program\Block;
use App\Program\Deal;
use App\Program\LocalProgramProvider;
use App\Program\Participant;
use App\Program\ParticipantEnrolment;
use App\Program\Pending;
use App\Program\Programme;
use App\Program\Registration;
use App\Program\RegistrationWindow;
use App\Program\Section;
use App\Time\Zone;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * What a participant still has to do (the meeting upgrade round's spec, "What is still open
 * for a reader"), on the `blocks` fixture event: the blocks 10+11, 12 and 20+21+22 of
 * 20 May 2027, offered to `ist` and `tl`.
 */
final class PendingTest extends TestCase
{
    private const string BEFORE = '2027-04-01 12:00';

    /** @return list<Programme> */
    private static function programmes(): array
    {
        return self::provider()->getPrograms();
    }

    /** @return array<int, Section> */
    private static function sections(): array
    {
        return self::provider()->getSections();
    }

    /** Only the shared, read-only fixtures are read, so the state directory is never created. */
    private static function provider(): LocalProgramProvider
    {
        return new LocalProgramProvider(dirname(__DIR__) . '/fixtures/events/blocks/fixtures', sys_get_temp_dir() . '/pending-test-unused');
    }

    private static function at(string $time): \DateTimeImmutable
    {
        return new \DateTimeImmutable($time, Zone::prague());
    }

    /** @param list<Deal> $deals */
    private static function registration(string $status, array $deals = []): Registration
    {
        return new Registration($status, null, null, null, $deals);
    }

    /**
     * @param list<int> $held programme ids
     * @param list<Programme> $extra what $held may name beside the fixture's programmes
     */
    private static function reader(array $held, ?Registration $registration = null, ?string $role = 'ist', array $extra = []): Participant
    {
        $programmes = array_values(array_filter(
            [...self::programmes(), self::foreign(), ...$extra],
            static fn(Programme $programme): bool => in_array($programme->id, $held, true),
        ));

        return new Participant(1, null, $programmes, $role, null, $registration);
    }

    /** A programme only `guest` may enrol in, over the end of the morning block and the whole of 12's. */
    private static function foreign(): Programme
    {
        return new Programme(50, 'Pro hosty', 2, self::at('2027-05-20 12:00'), self::at('2027-05-20 14:00'), null, null, null, null, false, targetRoles: ['guest']);
    }

    /** A programme of the plain section that takes enrolment, offered to `ist` and `tl`. */
    private static function optional(string $start, string $end): Programme
    {
        return new Programme(70, 'Lukostřelba', 1, self::at('2027-05-20 ' . $start), self::at('2027-05-20 ' . $end), null, null, null, null, false, targetRoles: ['ist', 'tl']);
    }

    /**
     * @param list<Programme>|null $programmes
     * @return list<string>
     */
    private static function pending(Participant $reader, string $now = self::BEFORE, ?array $programmes = null): array
    {
        return Pending::of($reader, Pending::blocksFor($reader, $programmes ?? self::programmes(), self::sections(), self::at($now)));
    }

    /**
     * @param list<Block> $blocks
     * @return list<string>
     */
    private static function keys(array $blocks): array
    {
        return array_column($blocks, 'key');
    }

    public function testAMissingBlockAndAnUnfinishedDealArePending(): void
    {
        $deals = [new Deal('sfh', 'Bezpečný skauting', false, null), new Deal('gdpr', 'Souhlas', true, null)];

        self::assertSame(['programmes', 'deal:sfh'], self::pending(self::reader([10], self::registration('paid', $deals))));
    }

    /**
     * What a reminder may be shown for (holding()): the programmes only with every read they
     * need, and only while the registration window is ahead or open; a deal always.
     */
    public function testWhatHoldsForAReader(): void
    {
        $reader = self::reader([10], self::registration('paid', [new Deal('sfh', 'Bezpečný skauting', false, null)]));
        $window = new RegistrationWindow(self::at('2027-03-15 18:00'), self::at('2027-05-20 00:00'));
        $holding = static fn(?RegistrationWindow $window, string $now, bool $programmes = true, bool $sections = true): array => Pending::holding(
            $reader,
            $programmes ? self::programmes() : null,
            $sections ? self::sections() : null,
            $window,
            self::at($now),
        );

        self::assertSame(['programmes', 'deal:sfh'], $holding($window, '2027-03-01 12:00'), 'before the window');
        self::assertSame(['programmes', 'deal:sfh'], $holding($window, '2027-05-19 23:59'), 'open');
        self::assertSame(['deal:sfh'], $holding($window, '2027-05-20 00:00'), 'the end does not belong to the window');
        self::assertSame(['deal:sfh'], $holding(new RegistrationWindow(null, null), '2027-04-01 12:00'), 'without a window');
        self::assertSame(['deal:sfh'], $holding(null, '2027-04-01 12:00'), 'the window not read');
        self::assertSame(['deal:sfh'], $holding($window, '2027-04-01 12:00', programmes: false), 'the programmes not read');
        self::assertSame(['deal:sfh'], $holding($window, '2027-04-01 12:00', sections: false), 'the sections not read');
    }

    public function testNothingIsPendingWithEveryBlockPicked(): void
    {
        self::assertSame([], self::pending(self::reader([10, 12, 21], self::registration('paid'), 'tl')));
    }

    #[DataProvider('unpaidStatuses')]
    public function testAReaderWhoHasNotPaidIsNotAskedForProgrammes(string $status): void
    {
        $deals = [new Deal('sfh', 'Bezpečný skauting', false, null)];

        self::assertSame(['deal:sfh'], self::pending(self::reader([], self::registration($status, $deals))));
    }

    /** @return iterable<string, array{string}> */
    public static function unpaidStatuses(): iterable
    {
        yield 'open' => ['open'];
        yield 'closed' => ['closed'];
        yield 'approved' => ['approved'];
    }

    public function testAnUnknownRegistrationIsAskedForProgrammes(): void
    {
        self::assertSame(['programmes'], self::pending(self::reader([10])));
    }

    /** KissJ's rule, not the screen's: `ot` sees every programme, and nothing here is offered to it. */
    #[DataProvider('rolesOfferedNothing')]
    public function testAReaderOfferedNothingHasNoBlocks(?string $role): void
    {
        $reader = self::reader([], self::registration('paid'), $role);

        self::assertSame([], Pending::blocksFor($reader, self::programmes(), self::sections(), self::at(self::BEFORE)));
        self::assertSame([], self::pending($reader));
    }

    /** @return iterable<string, array{?string}> */
    public static function rolesOfferedNothing(): iterable
    {
        yield 'guest' => ['guest'];
        yield 'ot' => ['ot'];
        yield 'no role' => [null];
    }

    /** kissj's `started`: a block is gone once its last programme on offer starts, at that very second. */
    public function testABlockIsLeftOutOnceEveryProgrammeOfItHasStarted(): void
    {
        $keys = static fn(string $now): array => self::keys(
            Pending::blocksFor(self::reader([]), self::programmes(), self::sections(), self::at($now)),
        );

        $all = ['blok-202705200900', 'blok-202705201230', 'blok-202705201430'];
        self::assertSame($all, $keys('2027-05-20 08:59:59'));
        self::assertSame($all, $keys('2027-05-20 09:29:59'), '11 can still be picked');
        self::assertSame(['blok-202705201230', 'blok-202705201430'], $keys('2027-05-20 09:30:00'));
        self::assertSame(['blok-202705201430'], $keys('2027-05-20 15:59:59'), '22 can still be picked');
        self::assertSame([], $keys('2027-05-20 16:00:00'));
    }

    public function testAMissedBlockIsNotPendingAnyMore(): void
    {
        $reader = self::reader([12, 21], self::registration('paid'));

        self::assertSame(['programmes'], self::pending($reader, '2027-05-20 09:29:59'));
        self::assertSame([], self::pending($reader, '2027-05-20 09:30:00'));
    }

    /**
     * An organiser may assign a programme the participant could not enrol in. KissJ refuses
     * whatever overlaps it, and Výběr says `Zapsáno`, so the slot is not open.
     */
    public function testAnAssignedProgrammeOfAnotherRoleFillsItsBlock(): void
    {
        $programmes = [...self::programmes(), self::foreign()];

        self::assertSame(['programmes'], self::pending(self::reader([10, 21]), programmes: $programmes));
        self::assertSame([], self::pending(self::reader([10, 21, 50]), programmes: $programmes));
    }

    /**
     * The block is required for its lecture alone: once that has started, nobody is asked for the
     * optional workshop beside it, though it can still be picked.
     */
    public function testABlockIsLeftOutOnceItsRequiredProgrammesHaveStarted(): void
    {
        $programmes = [
            new Programme(80, 'Přednáška', 2, self::at('2027-05-21 09:00'), self::at('2027-05-21 10:30'), null, null, null, null, false, targetRoles: ['ist']),
            new Programme(81, 'Dílna', 1, self::at('2027-05-21 10:00'), self::at('2027-05-21 12:00'), null, null, null, null, false, targetRoles: ['ist']),
        ];
        $reader = self::reader([], self::registration('paid'));
        $enrolments = [new ParticipantEnrolment(1, 'ist', null, [])];
        $keys = static fn(string $now): array => self::keys(Pending::blocksFor($reader, $programmes, self::sections(), self::at($now)));
        $missing = static fn(string $now): array => Pending::participantsMissingProgrammes($enrolments, $programmes, self::sections(), self::at($now));

        self::assertSame(['blok-202705210900'], $keys('2027-05-21 08:00'));
        self::assertSame([1], $missing('2027-05-21 08:00'));
        self::assertSame([], $keys('2027-05-21 09:15'));
        self::assertSame([], $missing('2027-05-21 09:15'));
    }

    /** A required programme the reader holds but may not enrol in asks nothing of them. */
    public function testARequiredProgrammeOfAnotherRoleDoesNotMakeABlockRequired(): void
    {
        $programmes = [self::foreign(), self::optional('13:00', '15:00')];

        self::assertSame([], Pending::blocksFor(self::reader([50]), $programmes, self::sections(), self::at(self::BEFORE)));
    }

    /** Of two records with one id the first counts, as on Výběr: 12's has no dates here, so it makes no block. */
    public function testOnlyTheFirstRecordOfAnIdCounts(): void
    {
        $programmes = [
            new Programme(12, 'Šifry', 2, null, null, null, null, null, null, false, targetRoles: ['ist']),
            ...self::programmes(),
        ];

        self::assertSame(
            ['blok-202705200900', 'blok-202705201430'],
            self::keys(Pending::blocksFor(self::reader([]), $programmes, self::sections(), self::at(self::BEFORE))),
        );
        self::assertSame([], Pending::participantsMissingProgrammes([new ParticipantEnrolment(1, 'ist', null, [10, 21])], $programmes, self::sections(), self::at(self::BEFORE)));
    }

    /** Nobody is asked to pick in a block without a programme of a required section. */
    public function testAnOptionalBlockIsNotPending(): void
    {
        $programmes = [...self::programmes(), self::optional('19:00', '20:00')];
        $reader = self::reader([10, 12, 21], self::registration('paid'));

        self::assertSame(
            ['blok-202705200900', 'blok-202705201230', 'blok-202705201430'],
            self::keys(Pending::blocksFor($reader, $programmes, self::sections(), self::at(self::BEFORE))),
        );
        self::assertSame([], self::pending($reader, programmes: $programmes));
        self::assertSame([], Pending::participantsMissingProgrammes([new ParticipantEnrolment(1, 'ist', null, [10, 12, 21])], $programmes, self::sections(), self::at(self::BEFORE)));
    }

    /** It overlaps 12 alone, so whoever holds it has picked in 12's block. */
    public function testAnOptionalPickFillsTheRequiredBlockItOverlaps(): void
    {
        $optional = self::optional('13:00', '14:00');
        $programmes = [...self::programmes(), $optional];

        self::assertSame(['programmes'], self::pending(self::reader([10, 21]), programmes: $programmes));
        self::assertSame([], self::pending(self::reader([10, 21, 70], extra: [$optional]), programmes: $programmes));
    }

    /** 30 runs over all three blocks, and an organiser may assign it: KissJ lets the reader pick beside it. */
    public function testAnAssignedOpenProgrammeFillsNoBlock(): void
    {
        $reader = self::reader([30]);
        $blocks = Pending::blocksFor($reader, self::programmes(), self::sections(), self::at(self::BEFORE));

        self::assertSame(3, Pending::missingBlocks($reader, $blocks));
        self::assertSame([[10, 11], [12], [20, 21, 22]], array_map(static fn(Block $block): array => array_column($block->programmes, 'id'), $blocks));
    }

    /** A session entry of the release before does not say that 30 is open; the programme list does. */
    public function testAHeldProgrammeThatDoesNotSayItIsOpenFillsNoBlock(): void
    {
        $open = array_find(self::programmes(), static fn(Programme $programme): bool => $programme->id === 30);
        self::assertNotNull($open);
        $row = $open->toArray();
        unset($row['open']);
        $held = Programme::fromArray($row);
        self::assertNotNull($held);
        $reader = new Participant(1, null, [$held], 'ist');

        $blocks = Pending::blocksFor($reader, self::programmes(), self::sections(), self::at(self::BEFORE));

        self::assertCount(3, Pending::unpicked($reader, $blocks));
    }

    public function testUnpickedListsTheBlocksWithoutAHeldProgramme(): void
    {
        $reader = self::reader([12], self::registration('paid'));
        $blocks = Pending::blocksFor($reader, self::programmes(), self::sections(), self::at(self::BEFORE));

        self::assertSame([$blocks[0], $blocks[2]], Pending::unpicked($reader, $blocks));
        self::assertSame(2, Pending::missingBlocks($reader, $blocks));
        self::assertSame([], Pending::unpicked(self::reader([10, 12, 21]), $blocks));
    }

    #[DataProvider('unpaidStatuses')]
    public function testAReaderWhoHasNotPaidHasNothingUnpicked(string $status): void
    {
        $reader = self::reader([], self::registration($status));
        $blocks = Pending::blocksFor($reader, self::programmes(), self::sections(), self::at(self::BEFORE));

        self::assertCount(3, $blocks);
        self::assertSame([], Pending::unpicked($reader, $blocks));
        self::assertSame(0, Pending::missingBlocks($reader, $blocks));
    }

    /** A block that holds nothing the reader could enrol in is no block of theirs, even with a pick in it. */
    public function testAnAssignedProgrammeAloneMakesNoBlock(): void
    {
        $reader = self::reader([10], self::registration('paid'), 'guest');

        self::assertSame([], Pending::blocksFor($reader, self::programmes(), self::sections(), self::at(self::BEFORE)));
    }

    public function testParticipantsMissingProgrammesAreThoseWithABlockLeft(): void
    {
        $enrolments = [
            new ParticipantEnrolment(1, 'ist', null, [10]),
            new ParticipantEnrolment(3, 'tl', null, [10, 12, 21]),
            new ParticipantEnrolment(4, 'guest', null, []),
            new ParticipantEnrolment(5, null, null, []),
        ];

        self::assertSame([1], Pending::participantsMissingProgrammes($enrolments, self::programmes(), self::sections(), self::at(self::BEFORE)));
        self::assertSame([], Pending::participantsMissingProgrammes($enrolments, self::programmes(), self::sections(), self::at('2027-05-20 16:00')));
        self::assertSame([], Pending::participantsMissingProgrammes([], self::programmes(), self::sections(), self::at(self::BEFORE)));
    }

    /** Participants are grouped, so a neighbour's role, subcamp or assigned programme must not leak. */
    public function testTheOrganisersListAgreesWithEachReadersOwn(): void
    {
        $programmes = [
            ...self::programmes(),
            self::foreign(),
            new Programme(60, 'Jen oranžový', 3, self::at('2027-05-21 09:00'), self::at('2027-05-21 10:00'), null, null, null, null, false, targetRoles: ['ist'], targetSubcamps: ['orange']),
        ];
        $enrolments = [];
        $expected = [];
        $id = 0;
        foreach (['ist', 'tl', 'guest', 'ot', null] as $role) {
            foreach (['orange', 'green', null] as $subcamp) {
                foreach ([[], [10], [10, 12, 21], [10, 21, 50], [10, 12, 21, 60], [10, 12, 21, 999]] as $held) {
                    $enrolments[] = new ParticipantEnrolment(++$id, $role, $subcamp, $held);
                    $own = array_values(array_filter($programmes, static fn(Programme $programme): bool => in_array($programme->id, $held, true)));
                    if (self::pending(new Participant($id, null, $own, $role, $subcamp), programmes: $programmes) !== []) {
                        $expected[] = $id;
                    }
                }
            }
        }

        self::assertNotSame([], $expected);
        self::assertLessThan($id, count($expected));
        self::assertSame($expected, Pending::participantsMissingProgrammes($enrolments, $programmes, self::sections(), self::at(self::BEFORE)));
    }
}
