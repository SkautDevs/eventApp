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
                false,
            ),
        );
    }

    public function testAParticipantWithProgrammesLandsOnMoje(): void
    {
        self::assertSame('programy/moje', PairingCheck::landing(null, true, self::withProgrammes(), [], true, false));
    }

    public function testAParticipantWithoutProgrammesLandsOnSeznam(): void
    {
        self::assertSame('programy/seznam', PairingCheck::landing(null, true, new Participant(1, null, []), [], true, false));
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

        self::assertSame('programy/moje', PairingCheck::landing(null, true, $reader, [$ceremony], true, false));
        self::assertSame(
            'programy/seznam',
            PairingCheck::landing(
                null,
                true,
                new Participant(1, null, [], 'tp'),
                [$ceremony],
                true,
                false,
            ),
        );
    }

    public function testUnreadProgrammesFallBackToTheRegisteredOnes(): void
    {
        self::assertSame('programy/moje', PairingCheck::landing(null, true, self::withProgrammes(), null, true, false));
        self::assertSame(
            'programy/seznam',
            PairingCheck::landing(
                null,
                true,
                new Participant(1, null, []),
                null,
                true,
                false,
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
                false,
            ),
        );
        self::assertSame(
            'programy/seznam',
            PairingCheck::landing(
                'programy#section-1-program-1',
                false,
                new Participant(1, null, []),
                [],
                true,
                false,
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
                false,
            ),
        );
        self::assertSame('profil', PairingCheck::landing(null, true, new Participant(1, null, []), [], false, false));
    }

    public function testALoginWithoutATargetLandsOnVyberWhileItIsTheDefault(): void
    {
        $empty = new Participant(1, null, []);
        self::assertSame('programy/vyber', PairingCheck::landing(null, true, $empty, [], true, true));
        self::assertSame('programy/vyber', PairingCheck::landing(null, true, self::withProgrammes(), [], true, true));
        // a target Program would not show counts as none; one it shows still wins
        self::assertSame('programy/vyber', PairingCheck::landing('programy#section-1-program-1', false, $empty, [], true, true));
        self::assertSame('programy#section-1-program-1', PairingCheck::landing('programy#section-1-program-1', true, $empty, [], true, true));
        self::assertSame('profil', PairingCheck::landing(null, true, $empty, [], false, true));

        // from the event's start Harmonogram is the default, and the landing is Moje or Seznam
        self::assertSame('programy/moje', PairingCheck::landing(null, true, self::withProgrammes(), [], true, false));
        self::assertSame('programy/seznam', PairingCheck::landing(null, true, $empty, [], true, false));
    }

    private static function withProgrammes(): Participant
    {
        $programme = Programme::fromArray(['id' => 5, 'name' => 'X', 'section' => ['id' => 2]]);
        self::assertNotNull($programme);

        return new Participant(1, null, [$programme]);
    }
}
