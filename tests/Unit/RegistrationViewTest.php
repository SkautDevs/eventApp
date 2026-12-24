<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Module\Profile\View\RegistrationView;
use App\Program\Group;
use App\Program\Registration;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Profil's "Moje registrace", fact by fact. */
final class RegistrationViewTest extends TestCase
{
    private static function view(string $status = 'paid', ?string $personalCode = null, ?string $entryCode = null, ?Group $group = null, ?string $kissjUrl = null): RegistrationView
    {
        return RegistrationView::of(new Registration($status, $personalCode, $entryCode, $group, []), $kissjUrl);
    }

    /** @return iterable<string, array{string, ?string}> */
    public static function statuses(): iterable
    {
        yield 'open' => ['open', 'Rozpracovaná'];
        yield 'closed' => ['closed', 'Čeká na schválení'];
        yield 'approved' => ['approved', 'Schválená, čeká na platbu'];
        yield 'paid' => ['paid', 'Zaplacená'];
        yield 'one KissJ may add' => ['archived', null];
    }

    #[DataProvider('statuses')]
    public function testTheStatusInWords(string $status, ?string $label): void
    {
        self::assertSame($label, self::view($status)->status);
    }

    public function testTheGroupWithItsKindAndItsLeader(): void
    {
        $troop = self::view(group: new Group('troop', 'Stopaři', 'Petr Novák - Bobr', null));
        self::assertSame(['Oddíl', 'Stopaři · vede Petr Novák - Bobr'], [$troop->groupLabel, $troop->group]);

        $patrol = self::view(group: new Group('patrol', 'Stopaři', null, null));
        self::assertSame(['Patrola', 'Stopaři'], [$patrol->groupLabel, $patrol->group]);

        $none = self::view();
        self::assertSame([null, null], [$none->groupLabel, $none->group]);
    }

    public function testALeadersPhoneMakesACallAddress(): void
    {
        foreach (['+420 777 123 456', "+420\u{00A0}777 123 456"] as $phone) {
            $view = self::view(group: new Group('troop', 'Stopaři', 'Petr Novák', $phone));

            self::assertSame('tel:+420777123456', $view->leaderCall);
        }
    }

    public function testWithoutAPhoneThereIsNoCall(): void
    {
        self::assertNull(self::view()->leaderCall);
        self::assertNull(self::view(group: new Group('troop', 'Stopaři', 'Petr Novák', null))->leaderCall);
    }

    public function testTheLeaderGetsNoCall(): void
    {
        self::assertNull(self::view(group: new Group('patrol', 'Stopaři', null, null))->leaderCall);
    }

    public function testTheCodeAndTheLinkAreHandedOn(): void
    {
        $view = self::view(personalCode: 'ABCDEF', kissjUrl: 'https://kissj.example/v2/event/blocks');

        self::assertSame('ABCDEF', $view->personalCode);
        self::assertSame('https://kissj.example/v2/event/blocks', $view->kissjUrl);
        self::assertNull(self::view()->personalCode);
        self::assertNull(self::view()->kissjUrl);
    }

    public function testTheQrIsDrawnOnlyFromAnEntryCode(): void
    {
        self::assertNull(self::view()->qr);
        self::assertStringStartsWith('<svg', (string) self::view(entryCode: '11111111-2222-4333-8444-555555555555')->qr);
    }

    /** Longer than any QR code holds: the rest of the registration stands without it. */
    public function testAQrThatCannotBeDrawnIsLeftOut(): void
    {
        $view = self::view(personalCode: 'ABCDEF', entryCode: str_repeat('x', 5000));

        self::assertNull($view->qr);
        self::assertSame('Zaplacená', $view->status);
        self::assertSame('ABCDEF', $view->personalCode);
    }
}
