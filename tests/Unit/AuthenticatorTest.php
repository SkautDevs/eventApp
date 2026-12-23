<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Auth\Authenticator;
use App\Auth\Identity;
use App\Auth\PairingState;
use App\Session;
use App\Time\SystemClock;
use PHPUnit\Framework\TestCase;

final class AuthenticatorTest extends TestCase
{
    protected function setUp(): void
    {
        $_SESSION = [];
    }

    private static function authenticator(Session $session): Authenticator
    {
        return new Authenticator($session, new PairingState($session, new SystemClock()));
    }

    public function testLoginRoundtrip(): void
    {
        $auth = self::authenticator(new Session());

        self::assertFalse($auth->isLogged());
        self::assertNull($auth->identity());

        $auth->store(new Identity(1, 'Jana Nováková', 'stub-1-0123456789abcdef'));

        self::assertTrue($auth->isLogged());
        self::assertSame(1, $auth->identity()->participantId);
        self::assertSame('Jana Nováková', $auth->identity()->displayName());
        self::assertSame('stub-1-0123456789abcdef', $auth->identity()->sessionToken);

        $auth->logout();
        self::assertFalse($auth->isLogged());
    }

    /**
     * A read sent before a login by an address from KissJ comes back with the earlier session's
     * 401 only after it: the login that replaced that session stays, and Profil says nothing.
     */
    public function testASessionThatIsGoneTakesOnlyItsOwnIdentity(): void
    {
        $session = new Session();
        $auth = self::authenticator($session);
        $auth->store(new Identity(3, 'Tomáš', 'the-new-session'));
        $session->set('toast', ['title' => 'Jsi přihlášen', 'line' => null, 'at' => time()]);

        $auth->sessionGone('the-earlier-session');
        self::assertSame(3, $auth->identity()?->participantId);
        self::assertFalse($session->has('pairingOutcome'));
        self::assertTrue($session->has('toast'));

        $auth->sessionGone('the-new-session');
        self::assertNull($auth->identity());
        self::assertSame('gone', $session->get('pairingOutcome')['code']);
        self::assertFalse($session->has('toast'));
    }

    public function testAStoredSkautisIdentityFromBeforeTheRemovalCountsAsLoggedOut(): void
    {
        // a session written by the old code must not crash the app bar
        $_SESSION = ['identity' => ['type' => 'skautis', 'displayName' => 'Jan Novák (jnovak)', 'skautisUserId' => 123]];
        $auth = self::authenticator(new Session());

        self::assertNull($auth->identity());
        self::assertFalse($auth->isLogged());
    }

    public function testAnIdentityWithoutASessionTokenCountsAsLoggedOut(): void
    {
        // a code-only identity from before pairing carries no session token
        $_SESSION = ['identity' => ['displayName' => 'Účastník', 'participantId' => 1]];

        self::assertFalse(self::authenticator(new Session())->isLogged());
    }
}
