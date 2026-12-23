<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Program\Block;
use App\Program\Blocks;
use App\Program\LocalProgramProvider;
use App\Program\Programme;
use PHPUnit\Framework\TestCase;

/**
 * What obrok27's served fixtures give the screens to show: nine blocks to pick in, a common
 * programme everyone is enrolled in, places on every programme of a block and a fixture
 * participant who has picked in the first three. The marks come from the overlay
 * tests/fixtures/kissj/obrok27/demo.json.
 */
final class Obrok27DemoDataTest extends TestCase
{
    private const string COMMON_SECTION = 'Společný program';

    private string $stateDir;

    private LocalProgramProvider $provider;

    protected function setUp(): void
    {
        // pairing and reading write no state, so the directory is never created
        $this->stateDir = sys_get_temp_dir() . '/obrok27-demo-' . bin2hex(random_bytes(6));
        $this->provider = new LocalProgramProvider(dirname(__DIR__, 2) . '/events/obrok27/fixtures', $this->stateDir);
    }

    protected function tearDown(): void
    {
        self::assertDirectoryDoesNotExist($this->stateDir);
    }

    /** @return list<Block> */
    private function blocks(): array
    {
        return Blocks::of($this->provider->getPrograms(), $this->provider->getSections());
    }

    public function testTheDemoDataGivesNineBlocks(): void
    {
        self::assertSame([
            '2027-05-19 21:00 – 2027-05-19 23:00',
            '2027-05-20 09:00 – 2027-05-20 12:30',
            '2027-05-20 14:30 – 2027-05-20 18:00',
            '2027-05-20 19:30 – 2027-05-20 23:00',
            '2027-05-21 09:30 – 2027-05-21 12:30',
            '2027-05-21 14:30 – 2027-05-21 18:00',
            '2027-05-21 19:30 – 2027-05-21 23:00',
            '2027-05-22 09:00 – 2027-05-22 12:30',
            '2027-05-22 21:00 – 2027-05-22 23:00',
        ], array_map(
            static fn(Block $block): string => $block->start->format('Y-m-d H:i') . ' – ' . $block->end->format('Y-m-d H:i'),
            $this->blocks(),
        ));
    }

    public function testSpolecnyProgramIsAutoenrolled(): void
    {
        $sections = $this->provider->getSections();
        $common = [];
        foreach ($this->provider->getPrograms() as $programme) {
            $isCommon = ($sections[$programme->sectionId] ?? null)?->title === self::COMMON_SECTION;
            self::assertSame($isCommon, $programme->preregistered, 'programme ' . $programme->id);
            if ($isCommon) {
                $common[] = $programme->id;
            }
        }

        self::assertCount(15, $common);
    }

    public function testEveryBlockProgrammeHasItsPlaces(): void
    {
        $occupancy = $this->provider->getOccupancy();
        $checked = 0;
        foreach ($this->blocks() as $block) {
            foreach ($block->programmes as $programme) {
                self::assertArrayHasKey($programme->id, $occupancy);
                $checked++;
            }
        }

        self::assertGreaterThan(0, $checked);
    }

    public function testTheFixtureParticipantHasPickedThreeBlocks(): void
    {
        $token = $this->provider->pollPairing(str_repeat('0', 32))->sessionToken;
        self::assertIsString($token);
        $participant = $this->provider->getParticipant($token);
        $held = array_map(static fn(Programme $programme): int => $programme->id, $participant->programmes);
        sort($held);

        $blocks = $this->blocks();
        $lowest = array_map(
            static fn(Block $block): int => min(array_map(static fn(Programme $programme): int => $programme->id, $block->programmes)),
            array_slice($blocks, 0, 3),
        );
        sort($lowest);

        self::assertSame(1, $participant->id);
        self::assertSame($lowest, $held);
        self::assertSame(6, Blocks::missing($blocks, $held));
    }
}
