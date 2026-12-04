<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Module\Profile\PairingCheck;
use App\Program\Participant;
use App\Program\Programme;
use PHPUnit\Framework\TestCase;

/** Where an approved login lands (PairingCheck::landing()): the first rule that matches wins. */
final class PairingLandingTest extends TestCase
{
    public function testAReturnTargetWins(): void
    {
        self::assertSame(
            'programy#section-1-program-1',
            PairingCheck::landing(
                'programy#section-1-program-1',
                true,
                self::withProgrammes(),
                [],
                true,
            ),
        );
    }

    public function testAParticipantWithProgrammesLandsOnMoje(): void
    {
        self::assertSame('programy/moje', PairingCheck::landing(null, true, self::withProgrammes(), [], true));
    }

    public function testAParticipantWithoutProgrammesLandsOnPrehled(): void
    {
        self::assertSame('programy/prehled', PairingCheck::landing(null, true, new Participant(1, null, []), [], true));
    }

    public function testAnAutoEnrolledProgrammeLandsOnMoje(): void
    {
        $ceremony = Programme::fromArray([
            'id' => 9,
            'name' => 'Ceremony',
            'section' => ['id' => 2],
            'preregistered' => true,
            'targetRoles' => ['ist'],
        ]);
        self::assertNotNull($ceremony);
        $reader = new Participant(1, null, [], 'ist');

        self::assertSame('programy/moje', PairingCheck::landing(null, true, $reader, [$ceremony], true));
        self::assertSame(
            'programy/prehled',
            PairingCheck::landing(
                null,
                true,
                new Participant(1, null, [], 'tp'),
                [$ceremony],
                true,
            ),
        );
    }

    public function testUnreadProgrammesFallBackToTheRegisteredOnes(): void
    {
        self::assertSame('programy/moje', PairingCheck::landing(null, true, self::withProgrammes(), null, true));
        self::assertSame(
            'programy/prehled',
            PairingCheck::landing(
                null,
                true,
                new Participant(1, null, []),
                null,
                true,
            ),
        );
    }

    /** A target Program would not show the reader (Audience) falls through to the rules after it. */
    public function testAHiddenReturnTargetFallsThrough(): void
    {
        self::assertSame(
            'programy/moje',
            PairingCheck::landing(
                'programy#section-1-program-1',
                false,
                self::withProgrammes(),
                [],
                true,
            ),
        );
        self::assertSame(
            'programy/prehled',
            PairingCheck::landing(
                'programy#section-1-program-1',
                false,
                new Participant(1, null, []),
                [],
                true,
            ),
        );
    }

    public function testAnEventWithoutProgramLandsOnProfil(): void
    {
        self::assertSame(
            'profil',
            PairingCheck::landing(
                'programy#section-1-program-1',
                true,
                self::withProgrammes(),
                [],
                false,
            ),
        );
        self::assertSame('profil', PairingCheck::landing(null, true, new Participant(1, null, []), [], false));
    }

    private static function withProgrammes(): Participant
    {
        $programme = Programme::fromArray(['id' => 5, 'name' => 'X', 'section' => ['id' => 2]]);
        self::assertNotNull($programme);

        return new Participant(1, null, [$programme]);
    }
}
