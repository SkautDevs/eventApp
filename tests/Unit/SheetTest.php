<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Module\Programs\SheetBuilder;
use App\Module\Programs\View\Sheet;
use App\Module\Programs\View\SheetFooter;
use App\Program\LocalProgramProvider;
use App\Program\Programme;
use App\Program\ProgrammeImage;
use App\Program\RegistrationWindow;
use PHPUnit\Framework\TestCase;

/**
 * Final review F5: the sheet's gallery frames are keyed by their photo, so a revalidation
 * that reorders or replaces the photos makes the morph insert a fresh frame instead of
 * writing a new `src` into a frame already marked loaded. And what the footer offers, on the
 * `blocks` fixture event's programmes.
 */
final class SheetTest extends TestCase
{
    /** @param list<string> $urls */
    private static function sheet(array $urls): Sheet
    {
        return new Sheet(
            id: 1,
            name: 'Volejbal',
            when: 'po 8:00',
            location: null,
            perex: null,
            lector: null,
            tools: null,
            section: null,
            page: null,
            sectionId: 1,
            registered: false,
            preregistered: false,
            images: array_map(static fn(string $url) => new ProgrammeImage($url, $url . '/thumb', ''), $urls),
        );
    }

    public function testAKeyFollowsItsPhotoNotItsPosition(): void
    {
        $keys = self::sheet(['https://k.example/a', 'https://k.example/b'])->imageKeys;
        self::assertSame([Sheet::imageKey('https://k.example/a'), Sheet::imageKey('https://k.example/b')], $keys);
        self::assertMatchesRegularExpression('/^[0-9a-f]{12}$/', $keys[0]);
        self::assertNotSame($keys[0], $keys[1]);

        self::assertSame(array_reverse($keys), self::sheet(['https://k.example/b', 'https://k.example/a'])->imageKeys);
        self::assertSame($keys, self::sheet(['https://k.example/a', 'https://k.example/b'])->imageKeys, 'stable across renders');
    }

    public function testTheSamePhotoTwiceGetsTwoKeys(): void
    {
        $keys = self::sheet(['https://k.example/a', 'https://k.example/a', 'https://k.example/a'])->imageKeys;

        self::assertSame(3, count(array_unique($keys)));
        self::assertSame(Sheet::imageKey('https://k.example/a'), $keys[0]);
    }

    public function testCompletedKeepsTheKeys(): void
    {
        $sheet = self::sheet(['https://k.example/a']);

        self::assertSame($sheet->imageKeys, $sheet->completed([], null, '/x')->imageKeys);
    }

    /** The `Pro` fact: the subcamps' names in the programme's order, ` a ` before the last. */
    public function testTheAudienceNamesTheSubcamps(): void
    {
        $names = ['orange' => 'Oranžový', 'green' => 'Zelený', 'purple' => 'Fialový'];

        self::assertNull(SheetBuilder::audience([], $names));
        self::assertSame('Oranžový subcamp', SheetBuilder::audience(['orange'], $names));
        self::assertSame('Zelený a Oranžový subcamp', SheetBuilder::audience(['green', 'orange'], $names));
        self::assertSame('Oranžový, Zelený a Fialový subcamp', SheetBuilder::audience(['orange', 'green', 'purple'], $names));
        // a code the list does not name shows as itself
        self::assertSame('Oranžový a white subcamp', SheetBuilder::audience(['orange', 'white'], $names));
        self::assertSame('orange subcamp', SheetBuilder::audience(['orange'], []));
    }

    public function testCompletedKeepsTheTargetsAndTakesTheAudience(): void
    {
        $sheet = new Sheet(1, 'Program', '', null, null, null, null, null, null, 0, false, false, targetSubcamps: ['orange']);
        $completed = $sheet->completed([], null, null, 'Oranžový subcamp');

        self::assertSame(['orange'], $completed->targetSubcamps);
        self::assertSame('Oranžový subcamp', $completed->audience);
    }

    private const string OPEN = '2027-04-01T12:00:00+02:00';

    private const string STARTED = '2027-05-20T10:00:00+02:00';

    private static function blocks(): LocalProgramProvider
    {
        return new LocalProgramProvider(
            dirname(__DIR__) . '/fixtures/events/blocks/fixtures',
            sys_get_temp_dir() . '/eventapp-no-stub-state',
        );
    }

    private static function programme(int $id): Programme
    {
        return array_find(self::blocks()->getPrograms(), static fn(Programme $programme): bool => $programme->id === $id)
            ?? throw new \LogicException('no programme ' . $id);
    }

    /**
     * The footer of the fixture's programme $id for a paired reader who holds $held.
     *
     * @param list<int> $held
     */
    private static function footer(int $id, array $held = [], string $at = self::OPEN, bool $mineRead = true): ?SheetFooter
    {
        $provider = self::blocks();
        $target = self::programme($id);

        return SheetBuilder::footer(
            SheetBuilder::buildDetail($target, $provider->getSections(), [], array_fill_keys($held, true)),
            true,
            $mineRead,
            $provider->getRegistrationWindow(),
            new \DateTimeImmutable($at),
            SheetBuilder::swapFrom($target, array_map(self::programme(...), $held)),
        );
    }

    public function testAStartedProgrammeHasNoForm(): void
    {
        $started = new SheetFooter('started', 'Program už začal, zápis už nejde změnit.');

        self::assertEquals($started, self::footer(10, at: self::STARTED));
        self::assertEquals($started, self::footer(10, [10], self::STARTED), 'one the reader holds');
        self::assertEquals($started, self::footer(11, [10], self::STARTED), 'one that would be a swap');
        self::assertEquals($started, self::footer(10, at: self::STARTED, mineRead: false), 'whose is what is not known');
        // the start itself is the lock, as at KissJ, and the second before it is not
        self::assertEquals($started, self::footer(10, at: '2027-05-20T09:00:00+02:00'));
        self::assertSame('register', self::footer(10, at: '2027-05-20T08:59:59+02:00')?->state);
        self::assertSame('register', self::footer(12, at: self::STARTED)?->state, 'one still to come');
    }

    public function testTheWindowAndAFixedProgrammeComeBeforeStarted(): void
    {
        self::assertSame('after', self::footer(10, at: '2027-05-24T12:00:00+02:00')?->state);
        self::assertSame('fixed', self::footer(1, at: self::STARTED)?->state);
        $detail = SheetBuilder::buildDetail(self::programme(10), [], [], []);
        self::assertSame('unpaired', SheetBuilder::footer($detail, false, false, new RegistrationWindow(null, null), new \DateTimeImmutable(self::STARTED))?->state);
    }

    /** Anyone can come to an open programme; a reader can keep it in Moje, whatever the window says, until it starts. */
    public function testAnOpenProgrammeIsAddedToMojeAndRemoved(): void
    {
        $open = new SheetFooter('open', 'Bez zápisu, stačí přijít.');
        $add = new SheetFooter('add', null);
        $detail = SheetBuilder::buildDetail(self::programme(30), [], [], []);
        self::assertTrue($detail->open);

        self::assertEquals($open, SheetBuilder::footer($detail, false, false, self::blocks()->getRegistrationWindow(), new \DateTimeImmutable(self::OPEN)), 'logged out');
        self::assertEquals($add, self::footer(30), 'paired');
        self::assertEquals(new SheetFooter('remove', null), self::footer(30, [30]), 'one the reader holds');
        self::assertEquals($add, self::footer(30, [10, 20]), 'over what the reader holds');
        self::assertEquals($add, self::footer(30, at: '2027-03-01T12:00:00+01:00'), 'before the window');
        self::assertEquals($add, SheetBuilder::footer($detail, true, true, new RegistrationWindow(null, null), new \DateTimeImmutable(self::OPEN)), 'no window');
        self::assertEquals($open, self::footer(30, at: self::STARTED), 'started');
        self::assertEquals($open, self::footer(30, [30], self::STARTED), 'started, one the reader holds');
        self::assertEquals($open, self::footer(30, mineRead: false), 'whose is what is not known');
    }

    public function testCompletedKeepsWhetherItIsOpen(): void
    {
        self::assertTrue(SheetBuilder::buildDetail(self::programme(30), [], [], [])->completed([], null)->open);
        self::assertFalse(SheetBuilder::buildDetail(self::programme(10), [], [], [])->completed([], null)->open);
    }

    public function testAnOverlappingPickMakesASwap(): void
    {
        self::assertEquals(
            new SheetFooter('swap', 'Máš zapsáno: Lezení. Přihlášením sem se z něj odhlásíš.', [10]),
            self::footer(11, [10]),
        );
        // Šifry starts as Keramika ends: touching is no overlap
        self::assertEquals(new SheetFooter('register', null), self::footer(12, [11]));
        self::assertNull(self::footer(11, [10], mineRead: false));
    }

    public function testSeveralPicksAreNamedTogether(): void
    {
        $two = new SheetFooter('swap', 'Máš zapsáno: Divadlo a Improliga. Přihlášením sem se z nich odhlásíš.', [21, 22]);
        self::assertEquals($two, self::footer(20, [21, 22]));
        self::assertEquals($two, self::footer(20, [22, 21]), 'in the order they start, whatever the source says');

        $long = Programme::fromArray(['section' => ['id' => 3], 'id' => 40, 'start' => ['date' => '2027-05-20 11:00:00'], 'end' => ['date' => '2027-05-20 17:00:00']]);
        self::assertNotNull($long);
        $footer = SheetBuilder::footer(
            SheetBuilder::buildDetail($long, [], [], []),
            true,
            true,
            self::blocks()->getRegistrationWindow(),
            new \DateTimeImmutable(self::OPEN),
            SheetBuilder::swapFrom($long, array_map(self::programme(...), [10, 12, 21])),
        );
        self::assertEquals(new SheetFooter('swap', 'Máš zapsáno: Lezení, Šifry a Divadlo. Přihlášením sem se z nich odhlásíš.', [10, 12, 21]), $footer);
    }

    /** kissj guards the overlap of any two programmes with enrolment; a section only says whether to pick. */
    public function testAnOverlapOfTwoProgrammesThatTakeEnrolmentMakesASwapWhateverTheirSections(): void
    {
        $plain = Programme::fromArray(['id' => 42, 'section' => ['id' => 1], 'start' => ['date' => '2027-05-20 10:00:00'], 'end' => ['date' => '2027-05-20 11:00:00']]);
        $other = Programme::fromArray(['id' => 43, 'section' => ['id' => 1], 'start' => ['date' => '2027-05-20 10:30:00'], 'end' => ['date' => '2027-05-20 11:30:00']]);
        self::assertNotNull($plain);
        self::assertNotNull($other);

        self::assertSame([$plain], SheetBuilder::swapFrom(self::programme(11), [$plain]), 'a plain one held, a required target');
        self::assertEquals([self::programme(11)], SheetBuilder::swapFrom($plain, [self::programme(11)]), 'the other way round');
        self::assertSame([$other], SheetBuilder::swapFrom($plain, [$other]), 'both plain');
    }

    public function testAnOpenOverlapIsNoSwap(): void
    {
        self::assertSame('register', self::footer(11, [1, 30])?->state);
        self::assertSame([], SheetBuilder::swapFrom(self::programme(30), array_map(self::programme(...), [10, 20])), 'nor is an open target');

        // an auto-enrolled programme of a required section, over the target
        $fixed = Programme::fromArray(['id' => 41, 'section' => ['id' => 2], 'start' => ['date' => '2027-05-20 09:00:00'], 'end' => ['date' => '2027-05-20 12:00:00'], 'preregistered' => true]);
        self::assertNotNull($fixed);
        self::assertSame([], SheetBuilder::swapFrom(self::programme(11), [$fixed]));
    }

    public function testAHeldProgrammeOffersUnregister(): void
    {
        self::assertEquals(new SheetFooter('unregister', null), self::footer(10, [10]));
        // an organiser may assign two that overlap: a held one is still only cancelled
        self::assertEquals(new SheetFooter('unregister', null), self::footer(10, [10, 11]));
    }

    public function testCompletedKeepsTheStartAndTakesThePlaces(): void
    {
        $detail = SheetBuilder::buildDetail(self::programme(10), [], [], []);
        self::assertNull($detail->places);

        $completed = $detail->completed([], null, places: 'Volno 8 z 30');
        self::assertSame('Volno 8 z 30', $completed->places);
        self::assertEquals(self::programme(10)->start, $completed->start);
    }
}
