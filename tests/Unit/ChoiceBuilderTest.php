<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Module\Programs\ChoiceBuilder;
use App\Module\Programs\View\ChoiceBlock;
use App\Module\Programs\View\ChoiceCard;
use App\Program\Blocks;
use App\Program\Occupancy;
use App\Program\Programme;
use App\Program\Section;
use App\Time\Zone;
use PHPUnit\Framework\TestCase;

/** Výběr's blocks and cards, on the programmes and sections of the `blocks` fixture event. */
final class ChoiceBuilderTest extends TestCase
{
    private static function programme(int $id, string $name, int $sectionId, string $start, string $end, ?string $location = 'Louka'): Programme
    {
        return new Programme(
            $id,
            $name,
            $sectionId,
            new \DateTimeImmutable($start, Zone::prague()),
            new \DateTimeImmutable($end, Zone::prague()),
            null,
            $location,
            null,
            null,
            false,
        );
    }

    /** @return list<Programme> */
    private static function programmes(): array
    {
        return [
            self::programme(10, 'Lezení', 2, '2027-05-20 09:00', '2027-05-20 12:00'),
            self::programme(11, 'Keramika', 3, '2027-05-20 09:30', '2027-05-20 12:30'),
            self::programme(12, 'Šifry', 2, '2027-05-20 12:30', '2027-05-20 14:00', '  '),
            self::programme(20, 'Kánoe', 2, '2027-05-20 14:30', '2027-05-20 18:00', null),
            self::programme(21, 'Divadlo', 3, '2027-05-20 14:30', '2027-05-20 16:00'),
            self::programme(22, 'Improliga', 3, '2027-05-20 16:00', '2027-05-20 18:00'),
        ];
    }

    /**
     * @param list<int> $registeredIds
     * @param array<int, Occupancy> $occupancy
     * @param list<Programme>|null $programmes
     * @return list<ChoiceBlock>
     */
    private static function build(
        array $registeredIds = [],
        bool $mineRead = true,
        array $occupancy = [],
        ?array $programmes = null,
        bool $canStillPick = true,
        string $now = '2027-04-01 12:00',
    ): array {
        $sections = [2 => new Section(2, 'Dílny', null, true), 3 => new Section(3, 'Semináře', null, true)];

        return ChoiceBuilder::build(
            Blocks::of($programmes ?? self::programmes(), $sections),
            $sections,
            $registeredIds,
            $mineRead,
            $canStillPick,
            new \DateTimeImmutable($now, Zone::prague()),
            $occupancy,
            static fn(Programme $programme): string => '#' . $programme->id,
        );
    }

    /** @return list<string> */
    private static function names(ChoiceBlock $block): array
    {
        return array_map(static fn(ChoiceCard $card): string => $card->name, $block->cards);
    }

    public function testABlockIsLabelledByItsDayAndTime(): void
    {
        $blocks = self::build();

        self::assertSame(
            ['Čt 20. 5. · 9:00–12:30', 'Čt 20. 5. · 12:30–14:00', 'Čt 20. 5. · 14:30–18:00'],
            array_column($blocks, 'label'),
        );
        self::assertSame(['blok-202705200900', 'blok-202705201230', 'blok-202705201430'], array_column($blocks, 'key'));
    }

    /** Both days for a block past midnight, as every other label has it; an end at midnight is still that evening. */
    public function testABlockPastMidnightNamesBothDays(): void
    {
        $blocks = self::build(programmes: [
            self::programme(1, 'Večer', 2, '2027-05-20 21:00', '2027-05-21 00:00'),
            self::programme(2, 'Noc', 2, '2027-05-21 22:00', '2027-05-22 01:30'),
        ]);

        self::assertSame(['Čt 20. 5. · 21:00–0:00', 'Pá 21. 5. · 22:00 – so 22. 5. 1:30'], array_column($blocks, 'label'));
    }

    public function testWhatTheReaderHoldsIsNamed(): void
    {
        $blocks = self::build([10]);
        self::assertSame(['Lezení', null, null], array_column($blocks, 'picked'));
        self::assertSame([true, true, true], array_column($blocks, 'claims'));
        self::assertSame([true, false], array_column($blocks[0]->cards, 'registered'));

        self::assertSame([null, null, 'Divadlo, Improliga'], array_column(self::build([22, 21]), 'picked'));
    }

    public function testWithoutTheReadersListNothingIsClaimed(): void
    {
        $blocks = self::build([10], mineRead: false);

        self::assertCount(3, $blocks);
        foreach ($blocks as $block) {
            self::assertFalse($block->claims);
            self::assertNull($block->picked);
            self::assertNotContains(true, array_column($block->cards, 'registered'));
        }
    }

    public function testAnUnpickedBlockOfSeveralSaysHowManyToPickFrom(): void
    {
        $blocks = self::build();

        self::assertSame(['Vybrat z nabídky 2 programů', 'Nevybráno', 'Vybrat z nabídky 3 programů'], array_column($blocks, 'unpicked'));
    }

    public function testAnUnpickedBlockOfOneSaysNevybrano(): void
    {
        $blocks = self::build(programmes: [self::programme(12, 'Šifry', 2, '2027-05-20 12:30', '2027-05-20 14:00')]);

        self::assertSame('Nevybráno', $blocks[0]->unpicked);
    }

    public function testAnUnpickedBlockSaysNevybranoWhenNobodyCanPickAnyMore(): void
    {
        self::assertSame(array_fill(0, 3, 'Nevybráno'), array_column(self::build(canStillPick: false), 'unpicked'));
    }

    /** At its last programme's start a block has nothing left to pick; the start itself already locks. */
    public function testAnUnpickedBlockSaysNevybranoOnceAllOfItHasStarted(): void
    {
        $unpicked = static fn(string $now): array => array_column(self::build(now: $now), 'unpicked');

        self::assertSame(['Vybrat z nabídky 2 programů', 'Nevybráno', 'Vybrat z nabídky 3 programů'], $unpicked('2027-05-20 09:29:59'));
        self::assertSame(['Nevybráno', 'Nevybráno', 'Vybrat z nabídky 3 programů'], $unpicked('2027-05-20 09:30:00'));
        self::assertSame(['Nevybráno', 'Nevybráno', 'Vybrat z nabídky 3 programů'], $unpicked('2027-05-20 15:59:59'));
        self::assertSame(['Nevybráno', 'Nevybráno', 'Nevybráno'], $unpicked('2027-05-20 16:00:00'));
    }

    public function testAnOptionalBlockIsMarked(): void
    {
        $blocks = ChoiceBuilder::build(
            Blocks::of(self::programmes(), [2 => new Section(2, 'Dílny', null, false), 3 => new Section(3, 'Semináře', null, true)]),
            [],
            [],
            true,
            true,
            new \DateTimeImmutable('2027-04-01 12:00', Zone::prague()),
            [],
            static fn(Programme $programme): string => '#' . $programme->id,
        );

        self::assertSame([false, true, false], array_column($blocks, 'optional'));
    }

    public function testCardsComeInStartThenNameOrder(): void
    {
        self::assertSame(['Divadlo', 'Kánoe', 'Improliga'], self::names(self::build()[2]));
    }

    public function testACardCarriesItsSectionPlaceAndLink(): void
    {
        $blocks = self::build([10], occupancy: [10 => new Occupancy(30, 22)]);

        self::assertEquals(new ChoiceCard(10, 'Lezení', 'Dílny', 'Louka', true, 'Volno 8 z 30', '#10'), $blocks[0]->cards[0]);
        self::assertNull($blocks[0]->cards[1]->places, 'no occupancy, no places');
        self::assertNull($blocks[1]->cards[0]->location, 'a blank place is none');
        self::assertNull($blocks[2]->cards[1]->location);
    }

    public function testPlacesReadVolnoOrPlno(): void
    {
        self::assertSame('Volno 8 z 30', ChoiceBuilder::places(new Occupancy(30, 22)));
        self::assertSame('Plno', ChoiceBuilder::places(new Occupancy(2, 2)));
        self::assertSame('Plno', ChoiceBuilder::places(new Occupancy(2, 5)));
        self::assertNull(ChoiceBuilder::places(null));
    }
}
