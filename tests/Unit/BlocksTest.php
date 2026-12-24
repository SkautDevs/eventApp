<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Program\Block;
use App\Program\Blocks;
use App\Program\Programme;
use App\Program\Section;
use App\Time\Zone;
use PHPUnit\Framework\TestCase;

/**
 * The block rule (the meeting upgrade round's spec, "Blocks"), on the programmes and
 * sections of the `blocks` fixture event.
 */
final class BlocksTest extends TestCase
{
    /** A programme on 20 May 2027, its times `H:i`; '' for none. */
    private static function programme(int $id, int $sectionId, string $start, string $end, bool $preregistered = false, bool $open = false): Programme
    {
        $at = static fn(string $time): ?\DateTimeImmutable => $time === ''
            ? null
            : new \DateTimeImmutable('2027-05-20 ' . $time, Zone::prague());

        return new Programme($id, 'Program', $sectionId, $at($start), $at($end), null, null, null, null, $preregistered, open: $open);
    }

    /** @return list<Programme> */
    private static function programmes(): array
    {
        return [
            self::programme(1, 1, '08:00', '09:00', preregistered: true),
            self::programme(10, 2, '09:00', '12:00'),
            self::programme(11, 3, '09:30', '12:30'),
            self::programme(12, 2, '12:30', '14:00'),
            self::programme(20, 2, '14:30', '18:00'),
            self::programme(21, 3, '14:30', '16:00'),
            self::programme(22, 3, '16:00', '18:00'),
            self::programme(30, 1, '09:00', '18:00', open: true),
        ];
    }

    /** @return array<int, Section> */
    private static function sections(bool $required = true): array
    {
        return [
            1 => new Section(1, 'Společný program', null),
            2 => new Section(2, 'Dílny', null, $required),
            3 => new Section(3, 'Semináře', null, $required),
        ];
    }

    /** @return list<int> */
    private static function ids(Block $block): array
    {
        return array_map(static fn(Programme $programme): int => $programme->id, $block->programmes);
    }

    /** @param list<int> $ids */
    private static function assertBlock(string $key, string $start, string $end, array $ids, Block $block): void
    {
        self::assertSame($key, $block->key);
        self::assertSame('2027-05-20 ' . $start, $block->start->format('Y-m-d H:i'));
        self::assertSame('2027-05-20 ' . $end, $block->end->format('Y-m-d H:i'));
        self::assertSame($ids, self::ids($block));
    }

    public function testOverlappingProgrammesAreOneBlock(): void
    {
        $blocks = Blocks::of(self::programmes(), self::sections());

        self::assertCount(3, $blocks);
        self::assertBlock('blok-202705200900', '09:00', '12:30', [10, 11], $blocks[0]);
    }

    /** Whether picking is required is the section's word; that there is a pick to make is the programme's. */
    public function testProgrammesOfAnySectionThatTakeEnrolmentMakeBlocks(): void
    {
        $blocks = Blocks::of([
            self::programme(50, 1, '09:00', '11:00'),
            self::programme(51, 1, '10:00', '12:00'),
        ], self::sections());

        self::assertCount(1, $blocks);
        self::assertBlock('blok-202705200900', '09:00', '12:00', [50, 51], $blocks[0]);
        self::assertFalse($blocks[0]->required);
    }

    /** It overlaps anything, so it would chain the whole day into one block. */
    public function testAnOpenProgrammeIsLeftOut(): void
    {
        $morning = self::programme(10, 2, '09:00', '12:00');
        $afternoon = self::programme(20, 2, '14:30', '18:00');

        $blocks = Blocks::of([$morning, self::programme(30, 1, '09:00', '18:00', open: true), $afternoon], self::sections());

        self::assertSame([[10], [20]], array_map(self::ids(...), $blocks));
    }

    public function testABlockIsRequiredWhenOneOfItsProgrammesIsInARequiredSection(): void
    {
        $optional = self::programme(50, 1, '14:00', '15:00');
        $required = self::programme(51, 2, '14:00', '16:00');

        $blocks = Blocks::of([$optional, $required], self::sections());

        self::assertCount(1, $blocks);
        self::assertBlock('blok-202705201400', '14:00', '16:00', [50, 51], $blocks[0]);
        self::assertTrue($blocks[0]->required);
        self::assertSame([true, true, true], array_column(Blocks::of(self::programmes(), self::sections()), 'required'));
        self::assertSame([false, false, false], array_column(Blocks::of(self::programmes(), self::sections(required: false)), 'required'));
    }

    /** The two required ones do not overlap each other: the optional one between them makes one slot of all three. */
    public function testAnOptionalProgrammeChainsTwoRequiredOnesIntoOneBlock(): void
    {
        $blocks = Blocks::of([
            self::programme(50, 2, '09:00', '11:00'),
            self::programme(51, 1, '10:00', '13:00'),
            self::programme(52, 3, '12:00', '14:00'),
        ], self::sections());

        self::assertCount(1, $blocks);
        self::assertBlock('blok-202705200900', '09:00', '14:00', [50, 51, 52], $blocks[0]);
        self::assertTrue($blocks[0]->required);
        self::assertSame(0, Blocks::missing($blocks, [50]));
    }

    public function testABlockOfOneIsABlock(): void
    {
        $blocks = Blocks::of([self::programme(50, 1, '14:00', '15:00')], self::sections());

        self::assertCount(1, $blocks);
        self::assertBlock('blok-202705201400', '14:00', '15:00', [50], $blocks[0]);
    }

    public function testTouchingProgrammesAreTwoBlocks(): void
    {
        $blocks = Blocks::of(self::programmes(), self::sections());

        self::assertCount(3, $blocks);
        self::assertBlock('blok-202705201230', '12:30', '14:00', [12], $blocks[1]);
    }

    /** 21 and 22 only touch; 20 overlaps both, and the shorter 21 does not pull the end back. */
    public function testAChainExtendsItsBlock(): void
    {
        $blocks = Blocks::of(self::programmes(), self::sections());

        self::assertCount(3, $blocks);
        self::assertBlock('blok-202705201430', '14:30', '18:00', [20, 21, 22], $blocks[2]);
    }

    public function testAutoenrolledUntimedAndUnlistedProgrammesAreLeftOut(): void
    {
        $blocks = Blocks::of([
            ...self::programmes(),
            self::programme(40, 2, '', '10:00'),
            self::programme(41, 2, '10:00', ''),
            self::programme(42, 2, '19:00', '20:00', preregistered: true),
            self::programme(43, 99, '19:00', '20:00'),
        ], self::sections());

        self::assertSame([[10, 11], [12], [20, 21, 22]], array_map(self::ids(...), $blocks));
    }

    /**
     * It overlaps nothing, so the next programme with the same start would be a second block
     * under the same key, and the key is a DOM id on Výběr.
     */
    public function testAProgrammeThatEndsAtOrBeforeItsStartIsLeftOut(): void
    {
        $blocks = Blocks::of([
            self::programme(2, 2, '09:00', '09:00'),
            self::programme(3, 2, '09:00', '08:00'),
            ...self::programmes(),
        ], self::sections());

        self::assertSame(
            ['blok-202705200900' => [10, 11], 'blok-202705201230' => [12], 'blok-202705201430' => [20, 21, 22]],
            array_combine(array_column($blocks, 'key'), array_map(self::ids(...), $blocks)),
        );
        self::assertCount(3, $blocks);
        self::assertSame([], Blocks::of([self::programme(2, 2, '09:00', '09:00')], self::sections()));
    }

    public function testBlocksComeInStartThenIdOrder(): void
    {
        $byId = array_column(self::programmes(), null, 'id');
        $shuffled = array_map(static fn(int $id): Programme => $byId[$id], [22, 12, 21, 30, 11, 20, 1, 10]);

        self::assertEquals(
            Blocks::of(self::programmes(), self::sections()),
            Blocks::of($shuffled, self::sections()),
        );
    }

    public function testOnlyOpenAndAutoenrolledProgrammesAreNoBlocks(): void
    {
        self::assertSame([], Blocks::of([
            self::programme(1, 2, '08:00', '09:00', preregistered: true),
            self::programme(30, 2, '09:00', '18:00', open: true),
        ], self::sections()));
        self::assertSame([], Blocks::of(self::programmes(), []));
    }

    public function testMissingCountsTheBlocksWithoutARegisteredProgramme(): void
    {
        $blocks = Blocks::of(self::programmes(), self::sections());

        self::assertSame(2, Blocks::missing($blocks, [10]));
        self::assertSame(0, Blocks::missing($blocks, [10, 12, 21]));
        self::assertSame(3, Blocks::missing($blocks, []));
        self::assertSame(3, Blocks::missing($blocks, [30]));
    }
}
