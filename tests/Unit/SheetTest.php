<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Module\Programs\SheetBuilder;
use App\Module\Programs\View\Sheet;
use App\Program\ProgrammeImage;
use PHPUnit\Framework\TestCase;

/**
 * Final review F5: the sheet's gallery frames are keyed by their photo, so a revalidation
 * that reorders or replaces the photos makes the morph insert a fresh frame instead of
 * writing a new `src` into a frame already marked loaded.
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
}
