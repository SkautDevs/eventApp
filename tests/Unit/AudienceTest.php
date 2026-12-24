<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Program\Audience;
use App\Program\Participant;
use App\Program\Programme;
use PHPUnit\Framework\TestCase;

/** One test per rule of the Program filter (the subcamps round's spec, "The Program filter"). */
final class AudienceTest extends TestCase
{
    /** @param list<string> $roles @param list<string> $subcamps */
    private static function programme(int $id = 1, array $roles = [], array $subcamps = [], bool $preregistered = false, bool $open = false): Programme
    {
        return new Programme($id, 'Program', 1, null, null, null, null, null, null, $preregistered, targetRoles: $roles, targetSubcamps: $subcamps, open: $open);
    }

    /** @param list<Programme> $programmes */
    private static function reader(?string $role, ?string $subcamp, array $programmes = []): Participant
    {
        return new Participant(7, 'Jana', $programmes, $role, $subcamp);
    }

    public function testNoReaderSeesEveryProgramme(): void
    {
        self::assertTrue(Audience::shows(self::programme(roles: ['ist'], subcamps: ['orange']), null, []));
    }

    public function testRoleOtSeesEveryProgramme(): void
    {
        self::assertTrue(Audience::shows(self::programme(roles: ['ist'], subcamps: ['orange']), self::reader('ot', null), []));
    }

    public function testARegisteredProgrammeIsShownWhateverItsTargets(): void
    {
        self::assertTrue(Audience::shows(self::programme(5, ['ist'], ['purple']), self::reader('tl', 'orange'), [5 => true]));
    }

    public function testEmptyTargetRolesIsForEveryRole(): void
    {
        self::assertTrue(Audience::shows(self::programme(), self::reader('tl', 'orange'), []));
    }

    public function testAReaderWithoutARoleIsNotHiddenByRoles(): void
    {
        self::assertTrue(Audience::shows(self::programme(roles: ['ist']), self::reader(null, null), []));
    }

    public function testARoleInTheListIsShown(): void
    {
        self::assertTrue(Audience::shows(self::programme(roles: ['ist', 'tl']), self::reader('tl', null), []));
    }

    public function testARoleNotInTheListIsHidden(): void
    {
        self::assertFalse(Audience::shows(self::programme(roles: ['ist']), self::reader('tl', 'orange'), []));
    }

    public function testEmptyTargetSubcampsIsForEverySubcamp(): void
    {
        self::assertTrue(Audience::shows(self::programme(roles: ['tl']), self::reader('tl', 'green'), []));
    }

    public function testTheReadersSubcampInTheListIsShown(): void
    {
        self::assertTrue(Audience::shows(self::programme(subcamps: ['orange', 'green']), self::reader('tl', 'green'), []));
    }

    public function testTheReadersSubcampNotInTheListIsHidden(): void
    {
        self::assertFalse(Audience::shows(self::programme(subcamps: ['orange']), self::reader('tl', 'green'), []));
    }

    /** kissj's isForSubcamp(): a participant without a subcamp is offered only unrestricted programmes. */
    public function testAReaderWithoutASubcampDoesNotSeeARestrictedProgramme(): void
    {
        self::assertFalse(Audience::shows(self::programme(subcamps: ['orange']), self::reader('ist', null), []));
        self::assertFalse(Audience::shows(self::programme(subcamps: ['orange']), self::reader(null, null), []));
    }

    public function testBothConditionsMustHold(): void
    {
        $programme = self::programme(roles: ['tl'], subcamps: ['orange']);

        self::assertTrue(Audience::shows($programme, self::reader('tl', 'orange'), []));
        self::assertFalse(Audience::shows($programme, self::reader('ist', 'orange'), []), 'the subcamp alone is not enough');
        self::assertFalse(Audience::shows($programme, self::reader('tl', 'green'), []), 'the role alone is not enough');
    }

    public function testFilterKeepsTheOrderAndTheReadersOwnProgrammes(): void
    {
        $everyone = self::programme(1);
        $green = self::programme(2, subcamps: ['green']);
        $ist = self::programme(3, roles: ['ist']);
        $purple = self::programme(4, subcamps: ['purple']);
        $orange = self::programme(5, subcamps: ['orange']);
        $all = [$everyone, $green, $ist, $purple, $orange];

        $reader = self::reader('tl', 'orange', [$purple]);

        self::assertSame([$everyone, $purple, $orange], Audience::filter($all, $reader));
        self::assertSame($all, Audience::filter($all, null));
        self::assertSame($all, Audience::filter($all, self::reader('ot', null)));
    }

    /**
     * @param list<Programme> $programmes
     *
     * @return list<int>
     */
    private static function ids(array $programmes): array
    {
        return array_map(static fn(Programme $programme): int => $programme->id, $programmes);
    }

    public function testMineAddsPreregisteredProgrammesOfTheReadersRoleAndSubcamp(): void
    {
        $own = self::programme(5);
        $all = [
            self::programme(7, ['tp'], preregistered: true),
            self::programme(8, ['ist'], preregistered: true),
            self::programme(9, ['tp'], ['green'], preregistered: true),
            self::programme(10),
        ];

        self::assertSame([5, 7], self::ids(Audience::mine($all, self::reader('tp', 'orange', [$own]))));
    }

    public function testMineDoesNotDuplicateAProgrammeAlreadyInTheList(): void
    {
        $seven = self::programme(7, ['tp'], preregistered: true);

        self::assertSame([7], self::ids(Audience::mine([$seven], self::reader('tp', 'orange', [$seven]))));
    }

    public function testMineGivesAnOtReaderOnlyThePreregisteredProgrammesNamingOt(): void
    {
        $all = [
            self::programme(7, ['tp'], preregistered: true),
            self::programme(8, ['ot'], preregistered: true),
        ];

        self::assertSame([8], self::ids(Audience::mine($all, self::reader('ot', null))));
    }

    public function testMineSkipsAPreregisteredProgrammeWithEmptyTargetRoles(): void
    {
        $all = [self::programme(7, preregistered: true)];

        self::assertSame([], self::ids(Audience::mine($all, self::reader('tp', 'orange'))));
    }

    public function testMineAddsNothingForAReaderWithoutARole(): void
    {
        $all = [self::programme(7, ['tp'], preregistered: true), self::programme(8, preregistered: true)];

        self::assertSame([], self::ids(Audience::mine($all, self::reader(null, 'orange'))));
    }

    public function testCanEnrolNeedsTheRoleAndTheSubcamp(): void
    {
        $everySubcamp = self::programme(roles: ['ist', 'tl']);
        $orange = self::programme(roles: ['ist', 'tl'], subcamps: ['orange']);

        self::assertTrue(Audience::canEnrol($everySubcamp, self::reader('tl', 'green')));
        self::assertTrue(Audience::canEnrol($everySubcamp, self::reader('tl', null)));
        self::assertTrue(Audience::canEnrol($orange, self::reader('tl', 'orange')));
        self::assertFalse(Audience::canEnrol($orange, self::reader('tl', 'green')));
        self::assertFalse(Audience::canEnrol($orange, self::reader('tl', null)));
        self::assertFalse(Audience::canEnrol($orange, self::reader('guest', 'orange')));
    }

    /** kissj's rule, where shows() is lenient: a missing role, an empty list and `ot` get nothing. */
    public function testCanEnrolIsStricterThanShows(): void
    {
        self::assertFalse(Audience::canEnrol(self::programme(roles: ['ist']), self::reader(null, null)));
        self::assertFalse(Audience::canEnrol(self::programme(), self::reader('ist', null)));
        self::assertFalse(Audience::canEnrol(self::programme(roles: ['ist']), self::reader('ot', null)));
        self::assertTrue(Audience::canEnrol(self::programme(roles: ['ot']), self::reader('ot', null)));
    }

    public function testNobodyEnrolsInAnAutoenrolledProgramme(): void
    {
        self::assertFalse(Audience::canEnrol(self::programme(roles: ['ist'], preregistered: true), self::reader('ist', null)));
    }

    public function testNobodyEnrolsInAnOpenProgramme(): void
    {
        self::assertFalse(Audience::canEnrol(self::programme(roles: ['ist'], open: true), self::reader('ist', null)));
    }
}
