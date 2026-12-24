<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Program\Programme;
use App\Program\ProgrammeImage;
use PHPUnit\Framework\TestCase;

final class ProgrammeTest extends TestCase
{
    public function testARowRoundTrips(): void
    {
        $row = ['id' => 7, 'name' => 'Lanovka', 'section' => ['id' => 2], 'start' => ['date' => '2027-05-21 09:00:00'], 'end' => ['date' => '2027-05-21 12:30:00'],
            'lector' => null, 'location' => ' Žlutý les ', 'perex' => "řádek\nřádek", 'tools' => null, 'preregistered' => false];
        $programme = Programme::fromArray($row);
        self::assertNotNull($programme);
        self::assertNotNull($programme->start);
        self::assertSame('2027-05-21T09:00:00+02:00', $programme->start->format(DATE_ATOM));
        self::assertSame(' Žlutý les ', $programme->location);
        self::assertSame($row, $programme->toArray());
        self::assertFalse($programme->open);
        self::assertTrue($programme->takesEnrolment());

        $open = Programme::fromArray($row + ['open' => true]);
        self::assertNotNull($open);
        self::assertTrue($open->open);
        self::assertSame($row + ['open' => true], $open->toArray());
        self::assertArrayNotHasKey('open', Programme::fromArray(['open' => false] + $row)?->toArray() ?? []);
    }

    /** Neither an auto-enrolled programme nor an open one, and nothing but `true` makes one open. */
    public function testOnlyAProgrammeNeitherAutoenrolledNorOpenTakesEnrolment(): void
    {
        self::assertFalse(Programme::fromArray(['id' => 1, 'preregistered' => true])?->takesEnrolment());
        self::assertFalse(Programme::fromArray(['id' => 1, 'open' => true])?->takesEnrolment());
        foreach ([1, 'true', null, []] as $value) {
            self::assertTrue(Programme::fromArray(['id' => 1, 'open' => $value])?->takesEnrolment(), var_export($value, true));
        }
    }

    /** The three irregular rows of tests/fixtures/events/programs, which the screens must keep handling as today. */
    public function testAnEmptyStartAndANullEndAreNullDates(): void
    {
        $programme = Programme::fromArray(['id' => 3, 'name' => 'Bez času', 'section' => ['id' => 1], 'start' => ['date' => ''], 'end' => null]);
        self::assertNotNull($programme);
        self::assertNull($programme->start);
        self::assertNull($programme->end);
        self::assertSame(['date' => ''], $programme->toArray()['start']);
    }

    public function testAnUnparsableDateIsANullDate(): void
    {
        self::assertNull(Programme::fromArray(['id' => 4, 'name' => 'x', 'start' => ['date' => 'není datum']])?->start);
    }

    public function testARowWithoutAnIntegerIdIsNoProgramme(): void
    {
        self::assertNull(Programme::fromArray(['id' => '7', 'name' => 'x']));
        self::assertNull(Programme::fromArray(['name' => 'x']));
    }

    public function testMissingKeysTakeTheDefaultsTheScreensUsedToApply(): void
    {
        $programme = Programme::fromArray(['id' => 5]);
        self::assertNotNull($programme);
        self::assertSame(['', 0, null, null, false], [$programme->name, $programme->sectionId, $programme->location, $programme->perex, $programme->preregistered]);
    }

    /** A cache file written by the release before this one. */
    public function testAnEntryOfThePreviousReleaseIsRead(): void
    {
        $stored = json_decode('{"id":1,"name":"Volejbal","section":{"id":1},"start":{"date":"2026-09-16 08:00:00"},"end":{"date":"2026-09-16 10:00:00"},"lector":null,"location":"Volejbalové hřiště","perex":null,"tools":null,"preregistered":false}', true);
        $programme = Programme::fromArray($stored);
        self::assertSame($stored, $programme?->toArray());
        self::assertFalse($programme->open);
    }

    public function testARowWithoutPlaceOrImagesHasNone(): void
    {
        $programme = Programme::fromArray(['id' => 1, 'name' => 'X']);
        self::assertNotNull($programme);
        self::assertNull($programme->placeId);
        self::assertSame([], $programme->images);
        self::assertArrayNotHasKey('placeId', $programme->toArray());
        self::assertArrayNotHasKey('images', $programme->toArray());
    }

    public function testPlaceIdAndImagesRoundTrip(): void
    {
        $images = [['url' => '/events/x/demo/a.webp', 'thumbUrl' => '/events/x/demo/a-thumb.webp', 'alt' => '']];
        $programme = Programme::fromArray(['id' => 1, 'name' => 'X', 'placeId' => 7, 'images' => $images]);
        self::assertNotNull($programme);
        self::assertSame(7, $programme->placeId);
        self::assertEquals([new ProgrammeImage('/events/x/demo/a.webp', '/events/x/demo/a-thumb.webp', '')], $programme->images);
        $row = $programme->toArray();
        self::assertSame(7, $row['placeId'] ?? null);
        self::assertSame($images, $row['images'] ?? null);
        self::assertEquals($programme, Programme::fromArray($row));
    }

    public function testIrregularPlaceAndImagesAreDropped(): void
    {
        foreach (['7', 0, -1, 7.0, null, true] as $placeId) {
            self::assertNull(Programme::fromArray(['id' => 1, 'placeId' => $placeId])?->placeId, var_export($placeId, true));
        }
        self::assertSame([], Programme::fromArray(['id' => 1, 'images' => 'x'])?->images);
        self::assertSame([], Programme::fromArray(['id' => 1, 'images' => ['a' => ['url' => 'u', 'thumbUrl' => 't']]])?->images, 'not a list');

        $images = Programme::fromArray(['id' => 1, 'images' => [
            ['url' => '', 'thumbUrl' => 't'],
            ['url' => 'u'],
            'x',
            ['url' => 'u', 'thumbUrl' => 't', 'alt' => 5],
        ]])?->images;

        self::assertEquals([new ProgrammeImage('u', 't', '')], $images);
    }

    /** Contract 4.2: the role and subcamp codes a programme is offered to, after placeId and images. */
    public function testTargetsRoundTrip(): void
    {
        $programme = Programme::fromArray(['id' => 1, 'name' => 'Oběd', 'placeId' => 7, 'targetRoles' => ['pl', 'tl'], 'targetSubcamps' => ['orange', 'green']]);
        self::assertNotNull($programme);
        self::assertSame(['pl', 'tl'], $programme->targetRoles);
        self::assertSame(['orange', 'green'], $programme->targetSubcamps);
        $row = $programme->toArray();
        self::assertSame(['placeId', 'targetRoles', 'targetSubcamps'], array_slice(array_keys($row), 10));
        self::assertSame(['orange', 'green'], $row['targetSubcamps'] ?? null);
        self::assertEquals($programme, Programme::fromArray($row));
    }

    /** A row without targets, as every row before 4.2, is offered to everyone and stays byte-identical. */
    public function testARowWithoutTargetsHasNoneAndKeepsItsRow(): void
    {
        $stored = json_decode('{"id":1,"name":"Volejbal","section":{"id":1},"start":{"date":"2026-09-16 08:00:00"},"end":{"date":"2026-09-16 10:00:00"},"lector":null,"location":"Volejbalové hřiště","perex":null,"tools":null,"preregistered":false}', true);
        $programme = Programme::fromArray($stored);
        self::assertNotNull($programme);
        self::assertSame([], $programme->targetRoles);
        self::assertSame([], $programme->targetSubcamps);
        self::assertSame(json_encode($stored), json_encode($programme->toArray()));

        $empty = Programme::fromArray(['id' => 1, 'targetRoles' => [], 'targetSubcamps' => []])?->toArray();
        self::assertArrayNotHasKey('targetRoles', $empty ?? []);
        self::assertArrayNotHasKey('targetSubcamps', $empty ?? []);
    }

    public function testIrregularTargetsAreDropped(): void
    {
        foreach (['orange', 5, null, true, ['a' => 'orange']] as $value) {
            self::assertSame([], Programme::fromArray(['id' => 1, 'targetSubcamps' => $value])?->targetSubcamps, var_export($value, true));
            self::assertSame([], Programme::fromArray(['id' => 1, 'targetRoles' => $value])?->targetRoles, var_export($value, true));
        }
        self::assertSame(['orange', 'green'], Programme::fromArray(['id' => 1, 'targetSubcamps' => ['orange', 5, '', null, 'green']])?->targetSubcamps);
        self::assertSame(['ist'], Programme::fromArray(['id' => 1, 'targetRoles' => [['ist'], 'ist']])?->targetRoles);
    }
}
