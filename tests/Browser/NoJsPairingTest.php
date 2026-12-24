<?php

declare(strict_types=1);

namespace Tests\Browser;

use PHPUnit\Framework\Attributes\Group;

/**
 * Logging in and out without JavaScript, on korbo26 unless a case names its event: the pairing wait is the
 * `Zkontrolovat přihlášení` button, which checks the pairing on the server (the local
 * source approves at once) and redirects to the approval's landing on Program, and the
 * logout's two-tap button submits on the first tap, since only a script asks first. Every
 * test starts logged out, with the fixture participant's own programmes.
 */
#[Group('browser')]
final class NoJsPairingTest extends NoJsTestCase
{
    private const string SLUG = 'korbo26';

    protected function setUp(): void
    {
        parent::setUp();
        // logged out, whatever ran before
        self::visit('/' . self::SLUG . '/');
        self::$browser->manage()->deleteAllCookies();
        self::resetStubState(self::SLUG);
    }

    public function testPairingThroughTheCheckButton(): void
    {
        self::visit('/' . self::SLUG . '/profil');
        self::follow('form[action="/' . self::SLUG . '/profil/propojit"] button[type="submit"]');

        // pending: the code, the waiting line and the check button, which a script would hide
        self::assertTrue(self::displayed('[data-pairing-poll]'), 'the code is shown');
        self::assertSame('Čekám na potvrzení v KissJ…', self::text('[data-pairing-status]'));
        self::assertTrue(self::displayed('.pairing-check button'), 'the check button is offered');
        self::assertSame('Zkontrolovat přihlášení', self::text('.pairing-check button'));
        self::assertFalse(self::present('.profile-kissj'), 'no KissJ registration link before the approval');

        self::pairWithoutScript(self::SLUG);

        // the fixture participant has programmes: Moje
        self::assertSame('/' . self::SLUG . '/programy/moje', self::path(), 'the check lands on Moje');
        self::assertSame('Jsi přihlášen', self::text('[data-toast] strong'), 'the login toast, on the landing');
        self::assertTrue(self::displayed('.tab-avatar'), 'the Profil tab names who is paired');
        self::assertSame('JN', self::text('.tab-avatar'));
    }

    /** The logged-out Profil's two ways: a plain link to KissJ, not followed since it leaves the site, and the number. */
    public function testTheLoggedOutProfilOffersKissjAndTheNumber(): void
    {
        self::visit('/' . self::SLUG . '/profil');

        self::assertTrue(self::displayed('a.profile-login-kissj'), 'the way over KissJ is shown');
        self::assertSame('Přihlásit přes KissJ ↗', self::text('a.profile-login-kissj'));
        self::assertSame('https://kissj.net/v2/event/' . self::SLUG . '#devicePairing', self::attribute('a.profile-login-kissj', 'href'));
        self::assertSame('', (string) self::attribute('a.profile-login-kissj', 'target'), 'in the same tab');
        self::assertSame('Přihlásit kódem', self::text('.profile-login-code'));

        self::follow('.profile-login-code');

        self::assertSame('/' . self::SLUG . '/profil', self::path());
        self::assertTrue(self::displayed('[data-pairing-poll]'), 'the number is shown');
        self::assertFalse(self::present('.profile-login-kissj'), 'the way over KissJ is only on the logged-out Profil');
    }

    public function testAReaderWithoutProgrammesLandsOnSeznam(): void
    {
        self::writeStubRegistrations(self::SLUG, ['1' => []]);

        self::pairWithoutScript(self::SLUG);

        self::assertSame('/' . self::SLUG . '/programy/seznam', self::path());
    }

    /** On miquik26, whose programme 4 takes enrolment. */
    public function testALoginFromASheetComesBackToIt(): void
    {
        self::resetStubState('miquik26');
        self::visit('/miquik26/programy/seznam');
        self::follow('#pg-view-overview a.pl-open[data-pg-open="4"]');

        self::follow('.sheet-body:target .sheet-footer a');

        self::assertSame('/miquik26/profil?program=4', self::path(), "the sheet's login link names its programme");
        self::follow('form[action="/miquik26/profil/propojit"] button[type="submit"]');
        self::follow('form[action="/miquik26/profil/kontrola"] button[type="submit"]');

        self::assertSame('/miquik26/programy#section-2-program-4', self::path(), 'the check lands on the sheet, on Harmonogram');
        self::assertTrue(self::displayed('.sheet-body:target'), 'the sheet is open');
        self::assertSame('4', self::attribute('.sheet-body:target', 'data-pg-detail'));
        self::assertTrue(self::displayed('[data-toast]'), 'the login toast');
        self::assertSame('Jsi přihlášen', self::text('[data-toast] strong'));
    }

    /** An address from KissJ: one tap on the page it opens, and the token is used up. */
    public function testTheLoginAddressWorksWithoutScript(): void
    {
        self::resetStubState('obrok27');
        self::visit('/obrok27/prihlaseni?kod=' . str_repeat('ab12', 16));
        self::assertTrue(self::displayed('form[action="/obrok27/prihlaseni"] button'));
        self::assertSame('Přihlásit se', self::text('form[action="/obrok27/prihlaseni"] button'));

        self::follow('form[action="/obrok27/prihlaseni"] button[type="submit"]');

        self::assertSame('/obrok27/programy/vyber', self::path(), 'before the start Program opens on Výběr');
        self::assertSame('Jsi přihlášen', self::text('[data-toast] strong'));
        self::assertSame('1', self::attribute('meta[name="push-identity"]', 'content'));

        // a used address, over the login it made: that one stays, and Profil says why nothing changed
        self::visit('/obrok27/prihlaseni?kod=' . str_repeat('0', 64));
        self::assertSame('Na tomhle zařízení už jsi přihlášen. Pokračováním se přihlásíš podle odkazu.', self::text('.login-box .notice'));
        self::follow('form[action="/obrok27/prihlaseni"] button[type="submit"]');
        self::assertSame('/obrok27/profil', self::path());
        self::assertTrue(self::displayed('.profile-who'));
        self::assertSame('Přihlašovací odkaz už neplatí. Otevři si v KissJ nový, nebo se přihlas kódem.', self::text('.login-box .notice'));
    }

    public function testLogoutSubmitsOnTheFirstTap(): void
    {
        self::pairWithoutScript(self::SLUG);
        self::follow('.tabbar a[href="/' . self::SLUG . '/profil"]');
        self::assertSame('Opravdu odhlásit?', self::attribute('.profile-logout button', 'data-confirm'));

        // one tap: without a script nothing asks first, the form posts
        self::follow('.profile-logout button');

        self::assertSame('/' . self::SLUG . '/profil', self::path());
        self::assertFalse(self::present('.profile-who'), 'nobody is paired');
        self::assertSame('Nejsi přihlášen', self::text('.login-box h2'));
        self::assertTrue(self::displayed('[data-toast]'), 'the logout toast');
        self::assertStringContainsString('Odhlášeno', self::text('[data-toast]'));
    }

    /**
     * obrok27's fixture participant holds the role `ist` (fixtures/roles.json) and no
     * subcamp: Profil says so under the name, and what Program shows them, as plain text.
     */
    public function testProfilSaysTheRoleAndWhatProgramShows(): void
    {
        self::resetStubState('obrok27');
        self::pairWithoutScript('obrok27');
        self::follow('.tabbar a[href="/obrok27/profil"]');

        self::assertTrue(self::displayed('.profile-role'), 'the role line is shown');
        self::assertSame('IST', self::text('.profile-role'));
        self::assertSame('V Programu vidíš jen programy určené pro tebe.', self::text('.profile-filter'));
    }

    /**
     * A paired reader's way into their own KissJ registration: a plain link at the end of
     * Moje registrace, to the event's kissjUrl in a new tab. Not followed: it leaves the site.
     */
    public function testProfilLinksTheReadersKissjRegistration(): void
    {
        self::resetStubState('obrok27');
        self::pairWithoutScript('obrok27');
        self::follow('.tabbar a[href="/obrok27/profil"]');

        self::assertTrue(self::displayed('.profile-registration a.profile-kissj'), 'the KissJ registration link is shown');
        self::assertSame('Moje registrace v KissJ ↗', self::text('.profile-kissj'));
        self::assertSame('https://kissj.net/v2/event/obrok27', self::attribute('.profile-kissj', 'href'));
        self::assertSame('_blank', self::attribute('.profile-kissj', 'target'));
        self::assertSame('noopener', self::attribute('.profile-kissj', 'rel'));
    }
}
