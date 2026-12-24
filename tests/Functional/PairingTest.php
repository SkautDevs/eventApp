<?php

declare(strict_types=1);

namespace Tests\Functional;

use App\Program\Group;
use App\Program\LocalProgramProvider;
use App\Program\Pairing;
use App\Program\PairingPoll;
use App\Program\Participant;
use App\Program\ProgramDataException;
use App\Program\ProgramProviderInterface;
use App\Program\Registration;
use App\Program\SessionExpiredException;
use Psr\Clock\ClockInterface;
use Psr\Http\Message\ResponseInterface;
use Slim\App;
use Tests\FixedClock;

/**
 * Pairing is the only login: Profil starts it, the page polls eventApp, eventApp asks the
 * source, and an approval stores the device session token in the server-side session. The
 * local source approves on the first poll, so here a pairing is two requests.
 */
final class PairingTest extends AppTestCase
{
    /** korbo26's fixture participant 1 (registered.json): real registrations, no preregistered programme. */
    private const array MINE = [5, 10, 26, 31, 45, 50];

    private function korbo(?ProgramProviderInterface $provider = null): App
    {
        return $this->createApp('korbo26', $provider === null ? [] : [ProgramProviderInterface::class => $provider]);
    }

    private function counted(string $slug = 'korbo26'): CountingProgramProvider
    {
        return new CountingProgramProvider(new LocalProgramProvider(dirname(__DIR__, 2) . '/events/' . $slug . '/fixtures', $this->stubState));
    }

    private function html(App $app, string $path): string
    {
        return (string) $this->request($app, 'GET', $path)->getBody();
    }

    /** @return array<string, mixed> */
    private function poll(App $app): array
    {
        $response = $this->request($app, 'GET', '/profil/propojit/stav');
        self::assertSame(200, $response->getStatusCode());

        return json_decode((string) $response->getBody(), true, flags: JSON_THROW_ON_ERROR);
    }

    // --- the start ---

    public function testTheStartShowsTheCodeTheKissjLinkAndTheWaitingLine(): void
    {
        $app = $this->korbo();
        $response = $this->request($app, 'POST', '/profil/propojit');
        self::assertSame(302, $response->getStatusCode());
        self::assertSame('/korbo26/profil', $response->getHeaderLine('Location'));

        $html = $this->html($app, '/profil');
        self::assertStringContainsString('<p class="pairing-code" data-pairing-poll>483 291</p>', $html);
        self::assertStringContainsString('<p>Zadej kód v KissJ, nebo</p>', $html);
        self::assertMatchesRegularExpression('#<a class="btn btn-primary" href="https://kissj\.example/pairing" target="_blank" rel="noopener">Otevřít KissJ ↗</a>#u', $html);
        // its own class: www/js/push/ hides every .push-status while it has no push status to show
        self::assertStringContainsString('<p class="pairing-status" role="status" data-pairing-status>Čekám na potvrzení v KissJ…</p>', $html);
        self::assertStringNotContainsString('class="push-status" role="status" data-pairing-status', $html);
        self::assertStringContainsString('Začít znovu', $html);
        self::assertStringNotContainsString('Nejsi přihlášen', $html);
    }

    public function testTheStartSendsTheHashOfTheSessionIdAsTheDeviceId(): void
    {
        $provider = new class ($this->counted()) extends DelegatingProvider {
            /** @var list<string> */
            public array $seen = [];

            public function startPairing(string $deviceId): Pairing
            {
                $this->seen[] = $deviceId;

                return parent::startPairing($deviceId);
            }
        };
        $app = $this->korbo($provider);
        $this->request($app, 'POST', '/profil/propojit');
        $this->request($app, 'POST', '/profil/propojit');
        $seen = $provider->seen;

        self::assertCount(2, $seen);
        self::assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $seen[0]);
        // one device: a second start replaces its own pending pairing at kissj
        self::assertSame($seen[0], $seen[1]);
    }

    public function testLoggedOutProfileInvitesThePairing(): void
    {
        $html = $this->html($this->korbo(), '/profil');

        self::assertStringContainsString('<h2>Nejsi přihlášen</h2>', $html);
        self::assertStringContainsString('Obsah můžeš jen prohlížet. Pro výběr programů a další akce je třeba být registrovaným účastníkem této akce a přihlásit se:', $html);
        self::assertMatchesRegularExpression('#<form method="post" action="/korbo26/profil/propojit"[^>]*>\s*<button type="submit" class="btn profile-login-code">Přihlásit kódem</button>#u', $html);
        self::assertStringContainsString('<title>Profil · ', $html);
    }

    /** KissJ first, in the same tab; the number is the second, plain button. An outcome line changes neither. */
    public function testALoggedOutProfilLeadsWithKissj(): void
    {
        $app = $this->korbo();
        $plain = $this->html($app, '/profil');
        $this->request($app, 'GET', '/prihlaseni?kod=broken');
        $withOutcome = $this->html($app, '/profil?program=7');
        self::assertStringContainsString('Přihlašovací odkaz už neplatí.', $withOutcome);

        foreach (['plain' => $plain, 'with an outcome line' => $withOutcome] as $state => $html) {
            self::assertSame(1, preg_match_all('#<a class="btn btn-primary profile-login-kissj"([^>]*)>Přihlásit přes KissJ ↗</a>#u', $html, $links), $state);
            self::assertStringContainsString(' href="https://kissj.net/v2/event/korbo26#devicePairing"', $links[1][0], $state);
            self::assertStringContainsString(' data-key="', $links[1][0], $state);
            self::assertStringNotContainsString('target', $links[1][0], $state);
            self::assertLessThan(strpos($html, 'action="/korbo26/profil/propojit"'), strpos($html, 'profile-login-kissj'), $state);
            self::assertStringContainsString('<button type="submit" class="btn profile-login-code">Přihlásit kódem</button>', $html, $state);
        }
    }

    public function testWithoutAKissjAddressOnlyTheNumberIsOffered(): void
    {
        $html = $this->html($this->createApp('roles', fixtureEvent: true), '/profil');

        self::assertStringContainsString('Nejsi přihlášen', $html);
        self::assertStringNotContainsString('profile-login-kissj', $html);
        self::assertStringNotContainsString('Přihlásit přes KissJ', $html);
        self::assertStringContainsString('<button type="submit" class="btn btn-primary profile-login-code">Přihlásit kódem</button>', $html);
    }

    public function testTheLoginLinkIsOnlyOnTheLoggedOutProfil(): void
    {
        $app = $this->korbo();
        $this->request($app, 'POST', '/profil/propojit');
        $pending = $this->html($app, '/profil');
        self::assertStringContainsString('data-pairing-poll', $pending);
        self::assertStringNotContainsString('profile-login-', $pending);

        $this->poll($app);
        $paired = $this->html($app, '/profil');
        self::assertStringContainsString('class="profile-who"', $paired);
        self::assertStringNotContainsString('profile-login-', $paired);
    }

    /** shell/write.js sends the start and the logout with `X-Write: 1`: the answer is the address to land on. */
    public function testTheStartAndTheLogoutAnswerAScriptedWriteWithJson(): void
    {
        $app = $this->korbo();

        $start = $this->request($app, 'POST', '/profil/propojit', [], ['X-Write' => '1']);
        self::assertSame(200, $start->getStatusCode());
        self::assertSame('application/json', $start->getHeaderLine('Content-Type'));
        self::assertSame('no-store', $start->getHeaderLine('Cache-Control'));
        self::assertSame('{"next":"/korbo26/profil"}', (string) $start->getBody());
        self::assertStringContainsString('483 291', $this->html($app, '/profil'));

        self::assertSame(['status' => 'approved', 'next' => 'programy/moje'], $this->poll($app));
        $logout = $this->request($app, 'POST', '/profil/odpojit', [], ['X-Write' => '1']);
        self::assertSame(200, $logout->getStatusCode());
        self::assertSame('{"next":"/korbo26/profil"}', (string) $logout->getBody());
        self::assertStringContainsString('Nejsi přihlášen', $this->html($app, '/profil'));
    }

    /** Logged out, pending and paired: every write form on Profil is shell/write.js's. */
    public function testEveryProfilWriteFormCarriesDataWrite(): void
    {
        $app = $this->korbo();
        $forms = static function (string $html): array {
            preg_match_all('#<form method="post" action="/korbo26/profil/(?:propojit|odpojit)"[^>]*>#', $html, $m);

            return $m[0];
        };

        $loggedOut = $forms($this->html($app, '/profil'));
        $this->request($app, 'POST', '/profil/propojit');
        $pending = $forms($this->html($app, '/profil'));
        $this->poll($app);
        $paired = $forms($this->html($app, '/profil'));

        foreach (['logged out' => $loggedOut, 'pending' => $pending, 'paired' => $paired] as $state => $tags) {
            self::assertCount(1, $tags, $state);
            foreach ($tags as $tag) {
                self::assertMatchesRegularExpression('#\sdata-write[\s>]#', $tag, $state);
            }
        }
        self::assertStringContainsString('/profil/odpojit', $paired[0]);
    }

    public function testProfilLinksNoEventWebsite(): void
    {
        $html = $this->html($this->createApp('obrok27'), '/profil');

        self::assertStringNotContainsString('Nejsi ještě registrovaný účastník', $html);
        self::assertStringNotContainsString('https://obrok.skaut.cz/', $html);
    }

    public function testACrossSiteStartIs403AndStartsNothing(): void
    {
        $provider = $this->counted();
        $app = $this->korbo($provider);
        $response = $this->request($app, 'POST', '/profil/propojit', [], ['Sec-Fetch-Site' => 'cross-site']);

        self::assertSame(403, $response->getStatusCode());
        self::assertStringContainsString('Přihlášení se nepodařilo. Načti stránku a zkus to znovu.', (string) $response->getBody());
        self::assertSame(0, $provider->pairingStarts);
        self::assertStringContainsString('Nejsi přihlášen', $this->html($app, '/profil'));
    }

    public function testThreeHundredStartsFromOneAddressMakeTheNextOneWait(): void
    {
        $provider = $this->counted();
        $app = $this->korbo($provider);
        for ($i = 1; $i <= 300; $i++) {
            $this->request($app, 'POST', '/profil/propojit');
        }
        self::assertSame(300, $provider->pairingStarts);
        // a new reader behind the same address
        $_SESSION = [];

        $response = $this->request($app, 'POST', '/profil/propojit');

        self::assertSame(302, $response->getStatusCode());
        self::assertSame(300, $provider->pairingStarts, 'the 301st start must not reach the source');
        $html = $this->html($app, '/profil');
        self::assertStringContainsString('Teď se propojuje moc lidí najednou, zkus to za chvíli.', $html);
        self::assertStringNotContainsString('data-pairing-poll', $html);
        // reading it consumes nothing: a warm-up or a refill of Profil cannot swallow it
        self::assertStringContainsString('Teď se propojuje moc lidí najednou', $this->html($app, '/profil'));
    }

    public function testAFailedStartExplainsItself(): void
    {
        $provider = new class ($this->counted()) extends DelegatingProvider {
            public function startPairing(string $deviceId): Pairing
            {
                throw new \App\Program\ProgramUnavailableException('down');
            }
        };
        $app = $this->korbo($provider);
        self::assertSame(302, $this->request($app, 'POST', '/profil/propojit')->getStatusCode());

        $html = $this->html($app, '/profil');
        self::assertStringContainsString('Propojení se teď nedaří, zkus to prosím později.', $html);
        self::assertStringNotContainsString('data-pairing-poll', $html);
        self::assertStringContainsString('Přihlásit kódem</button>', $html);
    }

    // --- the poll ---

    public function testTheFirstPollApprovesAndThePagesShowWhoIsPaired(): void
    {
        $app = $this->korbo();
        $this->request($app, 'POST', '/profil/propojit');

        self::assertSame(['status' => 'approved', 'next' => 'programy/moje'], $this->poll($app));

        $html = $this->html($app, '/profil');
        self::assertStringContainsString('<span class="tab-avatar" aria-hidden="true">JN</span>', $html);
        self::assertStringContainsString('<meta name="push-identity" content="1">', $html);
        self::assertMatchesRegularExpression('#<h2 class="profile-who"><span class="avatar">JN</span> Jana Nováková</h2>#u', $html);
        self::assertStringContainsString('Odhlásit se z aplikace', $html);
        self::assertStringContainsString('data-confirm="Opravdu odhlásit?"', $html);
        self::assertStringNotContainsString('data-pairing-poll', $html);
        self::assertStringNotContainsString('Nejsi přihlášen', $html);
        self::assertStringContainsString('data-device-card', $html);
        self::assertStringContainsString('Notifikace máš zapnuté.', $html);
        // the identity is the Profil tab's on every screen, not Profil's only
        self::assertStringContainsString('<span class="tab-avatar" aria-hidden="true">JN</span>', $this->html($app, '/'));
    }

    /**
     * Review Focus: the login toast is consumed by the next full document the reader asks
     * for only. The loader's warm-up reads Profil as a fragment, and the worker's fill and
     * refill read it both as a fragment and as a whole document (with X-Worker-Fill); none
     * of them may swallow it.
     */
    public function testTheApprovalIsAToastOnTheNextFullProfilOnly(): void
    {
        $app = $this->korbo();
        $this->pair($app);

        $fragment = (string) $this->request($app, 'GET', '/profil', headers: ['X-Screen' => '1'])->getBody();
        self::assertStringNotContainsString('data-toast', $fragment, 'a fragment leaves the toast for the document');
        $filled = $this->request($app, 'GET', '/profil', headers: ['X-Worker-Fill' => '1']);
        self::assertStringNotContainsString('data-toast', (string) $filled->getBody(), "the worker's fetch of the page leaves it too");
        self::assertFalse($filled->hasHeader('X-Toast'));

        $response = $this->request($app, 'GET', '/profil');
        $first = (string) $response->getBody();
        self::assertStringContainsString('<div class="toast" role="status" data-toast data-key="toast"><p><strong>Jsi přihlášen</strong></p>', $first);
        // the first child of the screen's content, right after its heading
        self::assertMatchesRegularExpression('~<h1 class="sr-only">Profil</h1>\s*<div class="toast"~', $first);
        // marked, so the worker keeps it out of the offline copy
        self::assertSame('1', $response->getHeaderLine('X-Toast'));

        $second = $this->request($app, 'GET', '/profil');
        self::assertStringNotContainsString('data-toast', (string) $second->getBody(), 'shown once');
        self::assertFalse($second->hasHeader('X-Toast'), 'a page without a toast is not marked');
    }

    /** A toast that waited longer than a minute for its page is dropped unsaid. */
    public function testAToastOlderThanAMinuteIsDropped(): void
    {
        $app = $this->korbo();
        $_SESSION['korbo26']['toast'] = ['title' => 'Jsi přihlášen', 'line' => null, 'at' => time() - 61];

        $response = $this->request($app, 'GET', '/profil');

        self::assertStringNotContainsString('data-toast', (string) $response->getBody());
        self::assertFalse($response->hasHeader('X-Toast'));
        self::assertArrayNotHasKey('toast', $_SESSION['korbo26']);

        $_SESSION['korbo26']['toast'] = ['title' => 'Jsi přihlášen', 'line' => null, 'at' => time() - 30];
        self::assertStringContainsString('<strong>Jsi přihlášen</strong>', $this->html($app, '/profil'), 'half a minute is still in time');
    }

    public function testTheLogoutIsAToastToo(): void
    {
        $app = $this->korbo();
        $this->pair($app);
        $this->html($app, '/profil');

        $this->request($app, 'POST', '/profil/odpojit');

        $html = $this->html($app, '/profil');
        self::assertStringContainsString('<p><strong>Odhlášeno</strong><span>Obsah teď můžeš jen prohlížet</span></p>', $html);
        self::assertStringContainsString('Nejsi přihlášen', $html);
        self::assertStringNotContainsString('Jsi přihlášen<', $html);
        self::assertStringNotContainsString('data-toast', $this->html($app, '/profil'));
    }

    /** "Odhlášeno" only after a logout of somebody: a logged-out reader's POST says nothing. */
    public function testALogoutWithNobodyLoggedInIsNoToast(): void
    {
        $app = $this->korbo();

        self::assertSame(302, $this->request($app, 'POST', '/profil/odpojit')->getStatusCode());

        $html = $this->html($app, '/profil');
        self::assertStringNotContainsString('data-toast', $html);
        self::assertStringNotContainsString('Odhlášeno', $html);
        self::assertStringContainsString('Nejsi přihlášen', $html);
    }

    /** A malformed toast in the session (an older shape, a hand-edited file) renders nothing and goes. */
    public function testAMalformedToastIsDropped(): void
    {
        $app = $this->korbo();
        $_SESSION['korbo26']['toast'] = ['title' => 42];

        self::assertStringNotContainsString('data-toast', $this->html($app, '/profil'));
        self::assertArrayNotHasKey('toast', $_SESSION['korbo26']);
    }

    public function testAPollAfterTheApprovalHasNothingToCollect(): void
    {
        $app = $this->korbo();
        $this->pair($app);

        self::assertSame(['status' => 'expired'], $this->poll($app));
        // and it logs nobody out
        self::assertStringContainsString('<span class="tab-avatar" aria-hidden="true">JN</span>', $this->html($app, '/profil'));
    }

    public function testAPollWithoutAPairingIsExpired(): void
    {
        self::assertSame(['status' => 'expired'], $this->poll($this->korbo()));
    }

    public function testThePollIsNeverCached(): void
    {
        $app = $this->korbo();
        $this->request($app, 'POST', '/profil/propojit');
        $response = $this->request($app, 'GET', '/profil/propojit/stav');

        self::assertSame('no-store', $response->getHeaderLine('Cache-Control'));
        self::assertStringStartsWith('application/json', $response->getHeaderLine('Content-Type'));
        self::assertSame('no-store', $this->request($this->korbo(), 'GET', '/profil/propojit/stav')->getHeaderLine('Cache-Control'));
    }

    public function testAParticipantWithoutANicknameGetsTheIconAndAGenericName(): void
    {
        $app = $this->createApp('obrok27');
        $this->pair($app);
        $html = $this->html($app, '/profil');

        self::assertStringNotContainsString('tab-avatar', $html);
        self::assertStringNotContainsString('class="avatar"', $html);
        // on Profil its tab is the current one
        self::assertMatchesRegularExpression('#<a class="tab tab-profile is-active" href="/obrok27/profil" aria-current="page">\s*<i class="fas fa-user-circle" aria-hidden="true"></i>\s*<span>Profil</span>\s*</a>#u', $html);
        // and nowhere else
        self::assertStringContainsString('<a class="tab tab-profile" href="/obrok27/profil">', $this->html($app, '/programy'));
        self::assertMatchesRegularExpression('#<h2 class="profile-who"><i class="fas fa-user-circle" aria-hidden="true"></i> Účastník</h2>#u', $html);
        self::assertStringContainsString('<meta name="push-identity" content="1">', $html);
    }

    public function testNoPageNamesATieCode(): void
    {
        $app = $this->korbo();
        foreach (['/', '/profil', '/programy', '/nastenka'] as $path) {
            self::assertStringNotContainsString('TIE', $this->html($app, $path), $path . ' logged out');
        }
        $this->request($app, 'POST', '/profil/propojit');
        self::assertStringNotContainsString('TIE', $this->html($app, '/profil'), 'pending');
        $this->poll($app);
        foreach (['/', '/profil', '/programy', '/nastenka'] as $path) {
            self::assertStringNotContainsString('TIE', $this->html($app, $path), $path . ' paired');
        }
    }

    public function testProgramMarksTheParticipantsProgrammes(): void
    {
        $app = $this->korbo();
        $this->pair($app);

        self::assertSame(count(self::MINE), substr_count($this->html($app, '/programy'), '<p class="sheet-mine">'));
    }

    /** An outcome line is the explanation of a moment: ten minutes on it is gone. */
    public function testAnOutcomeLineIsGoneAfterTenMinutes(): void
    {
        $app = $this->korbo(new class ($this->counted()) extends DelegatingProvider {
            public function pollPairing(string $deviceCode): PairingPoll
            {
                return new PairingPoll(\App\Program\PairingStatus::Expired);
            }
        });
        $this->request($app, 'POST', '/profil/propojit');
        $this->poll($app);
        self::assertStringContainsString('vypršel', $this->html($app, '/profil'));

        $_SESSION['korbo26']['pairingOutcome']['at'] -= 9 * 60;
        self::assertStringContainsString('vypršel', $this->html($app, '/profil'), 'nine minutes on');
        $_SESSION['korbo26']['pairingOutcome']['at'] -= 61;
        self::assertStringNotContainsString('vypršel', $this->html($app, '/profil'), 'ten minutes and a second on');
    }

    /** An approval ends whatever went before it: a paired Profil carries no old outcome either. */
    public function testAnApprovalClearsAnEarlierOutcome(): void
    {
        $app = $this->korbo();
        $this->pair($app);
        $auth = $app->getContainer()->get(\App\Auth\Authenticator::class);
        $auth->sessionGone((string) $auth->identity()?->sessionToken);
        self::assertSame('gone', $_SESSION['korbo26']['pairingOutcome']['code']);
        $this->pair($app);

        self::assertArrayNotHasKey('pairingOutcome', $_SESSION['korbo26']);
        $this->request($app, 'POST', '/profil/odpojit');
        self::assertStringNotContainsString('Propojení s KissJ už neplatí', $this->html($app, '/profil'));
    }

    // --- the check (the pairing wait without JavaScript) ---

    /** A provider whose poll always answers $status. */
    private function polling(\App\Program\PairingStatus $status): ProgramProviderInterface
    {
        return new class ($this->counted(), $status) extends DelegatingProvider {
            public function __construct(ProgramProviderInterface $inner, private readonly \App\Program\PairingStatus $status)
            {
                parent::__construct($inner);
            }

            public function pollPairing(string $deviceCode): PairingPoll
            {
                return new PairingPoll($this->status);
            }
        };
    }

    public function testThePendingProfilOffersTheCheckButton(): void
    {
        $app = $this->korbo();
        $this->request($app, 'POST', '/profil/propojit');

        $html = $this->html($app, '/profil');
        self::assertStringContainsString('<p class="pairing-status" role="status" data-pairing-status>Čekám na potvrzení v KissJ…</p>', $html);
        self::assertMatchesRegularExpression(
            '#<p class="pairing-status"[^>]*>Čekám na potvrzení v KissJ…</p>\s*<form method="post" action="/korbo26/profil/kontrola" class="stacked-form pairing-check"><button type="submit" class="btn btn-primary">Zkontrolovat přihlášení</button></form>#u',
            $html,
        );
        // a plain form: the script polls, so it never sends this one
        self::assertDoesNotMatchRegularExpression('#<form[^>]*action="/korbo26/profil/kontrola"[^>]*data-write#', $html);
    }

    public function testTheCheckApprovesAndLandsOnMoje(): void
    {
        $app = $this->korbo();
        $this->request($app, 'POST', '/profil/propojit');

        $response = $this->request($app, 'POST', '/profil/kontrola');
        self::assertSame(302, $response->getStatusCode());
        self::assertSame('/korbo26/programy/moje', $response->getHeaderLine('Location'));

        self::assertStringContainsString('<p><strong>Jsi přihlášen</strong>', $this->html($app, '/programy/moje'));
        $html = $this->html($app, '/profil');
        self::assertMatchesRegularExpression('#<h2 class="profile-who"><span class="avatar">JN</span> Jana Nováková</h2>#u', $html);
        self::assertStringNotContainsString('data-pairing-poll', $html);
    }

    public function testTheCheckAnswersAScriptedWriteWithJson(): void
    {
        $app = $this->korbo();
        $this->request($app, 'POST', '/profil/propojit');

        $response = $this->request($app, 'POST', '/profil/kontrola', [], ['X-Write' => '1']);
        self::assertSame(200, $response->getStatusCode());
        self::assertSame('{"next":"/korbo26/programy/moje"}', (string) $response->getBody());
    }

    public function testTheCheckStillWaitingSaysSo(): void
    {
        foreach ([\App\Program\PairingStatus::Pending, \App\Program\PairingStatus::SlowDown] as $status) {
            $_SESSION = [];
            $app = $this->korbo($this->polling($status));
            $this->request($app, 'POST', '/profil/propojit');

            $response = $this->request($app, 'POST', '/profil/kontrola');
            self::assertSame(302, $response->getStatusCode(), $status->value);
            self::assertSame('/korbo26/profil', $response->getHeaderLine('Location'), $status->value);

            $line = '<p class="pairing-status" role="status" data-pairing-status>Zatím nepotvrzeno, zkus to za chvilku.</p>';
            self::assertStringContainsString($line, $this->html($app, '/profil'), $status->value);
            self::assertStringContainsString($line, $this->html($app, '/profil'), $status->value . ': reading consumes nothing');
            self::assertStringContainsString('data-pairing-poll', $this->html($app, '/profil'), $status->value . ': the pairing stays');
        }
    }

    public function testTheCheckOfAnExpiredPairingLandsOnProfil(): void
    {
        $app = $this->korbo($this->polling(\App\Program\PairingStatus::Expired));
        $this->request($app, 'POST', '/profil/propojit');

        $response = $this->request($app, 'POST', '/profil/kontrola');
        self::assertSame(302, $response->getStatusCode());
        self::assertSame('/korbo26/profil', $response->getHeaderLine('Location'));

        $html = $this->html($app, '/profil');
        self::assertStringContainsString('<p class="notice">Kód vypršel, začni znovu.</p>', $html);
        self::assertStringNotContainsString('data-pairing-poll', $html);
    }

    public function testTheCheckRefusesACrossSiteForm(): void
    {
        $provider = $this->counted();
        $app = $this->korbo($provider);
        $this->request($app, 'POST', '/profil/propojit');

        $response = $this->request($app, 'POST', '/profil/kontrola', [], ['Origin' => 'https://evil.example']);

        self::assertSame(403, $response->getStatusCode());
        $body = (string) $response->getBody();
        self::assertStringContainsString('Přihlášení se nepodařilo. Načti stránku a zkus to znovu.', $body);
        self::assertStringContainsString('href="/korbo26/profil"', $body);
        self::assertStringContainsString('Zpět na profil', $body);
        self::assertSame(0, $provider->pairingPolls, 'nothing was asked');
        self::assertStringContainsString('data-pairing-poll', $this->html($app, '/profil'), 'the pairing is still pending, not collected');
    }

    // --- the landing (where an approved login goes) ---

    /** A start sending `program` as the sheet's link and the start forms do. */
    private function startWith(App $app, string $program): ResponseInterface
    {
        return $this->request($app, 'POST', '/profil/propojit', ['program' => $program]);
    }

    public function testThePollAnswersTheLandingWithItsSlashesIntact(): void
    {
        $app = $this->korbo();
        $this->request($app, 'POST', '/profil/propojit');

        self::assertSame('{"status":"approved","next":"programy/moje"}', (string) $this->request($app, 'GET', '/profil/propojit/stav')->getBody());
    }

    public function testTheLandingShowsTheLoginToastOnProgram(): void
    {
        $app = $this->korbo();
        $this->pair($app);

        self::assertStringContainsString('<strong>Jsi přihlášen</strong>', $this->html($app, '/programy/moje'));
        self::assertStringNotContainsString('data-toast', $this->html($app, '/profil'), 'said once, on the landing');
    }

    public function testAReaderWithoutProgrammesLandsOnSeznam(): void
    {
        $app = $this->korbo(new class ($this->counted()) extends DelegatingProvider {
            public function getParticipant(string $sessionToken): Participant
            {
                return new Participant(1, 'Jana Nováková', []);
            }
        });
        $this->request($app, 'POST', '/profil/propojit');

        self::assertSame(['status' => 'approved', 'next' => 'programy/seznam'], $this->poll($app));
    }

    /** While Program opens on Výběr a login lands there; from the event's start on Moje, as before. */
    public function testALoginBeforeTheStartLandsOnVyber(): void
    {
        foreach (['2027-04-01T12:00:00+02:00' => 'programy/vyber', '2027-05-19T00:00:00+02:00' => 'programy/moje'] as $at => $landing) {
            $_SESSION = [];
            $app = $this->createApp('blocks', [ClockInterface::class => new FixedClock(new \DateTimeImmutable($at))], fixtureEvent: true);
            $this->request($app, 'POST', '/profil/propojit');

            self::assertSame(['status' => 'approved', 'next' => $landing], $this->poll($app), $at);
        }
    }

    public function testALoginFromASheetReturnsToIt(): void
    {
        $app = $this->korbo();
        self::assertSame(302, $this->startWith($app, '1')->getStatusCode());
        self::assertSame(['status' => 'approved', 'next' => 'programy#section-1-program-1'], $this->poll($app));

        // the same through the check button, in a browser of its own
        $_SESSION = [];
        $app = $this->korbo();
        $this->startWith($app, '1');
        $response = $this->request($app, 'POST', '/profil/kontrola');
        self::assertSame(302, $response->getStatusCode());
        self::assertSame('/korbo26/programy#section-1-program-1', $response->getHeaderLine('Location'));
    }

    /** Review Focus 2. */
    public function testAMalformedOrUnknownProgrammeIsDropped(): void
    {
        foreach (['abc', '-1', '1#x', '0', '12345678901', '999999'] as $program) {
            $_SESSION = [];
            $app = $this->korbo();
            self::assertSame(302, $this->startWith($app, $program)->getStatusCode(), $program);
            self::assertArrayNotHasKey('pairingReturn', $_SESSION['korbo26'], $program);
            self::assertSame(['status' => 'approved', 'next' => 'programy/moje'], $this->poll($app), $program);
        }
    }

    public function testTheProgrammeIsCheckedOnlyWhenSent(): void
    {
        $provider = $this->counted();
        $app = $this->korbo($provider);

        $this->request($app, 'POST', '/profil/propojit');
        self::assertSame(0, $provider->programReads, 'a start without a programme reads no list');

        $this->startWith($app, '1');
        self::assertSame(1, $provider->programReads, 'a start with one checks it in the list once');
    }

    /**
     * Only a well-formed id is looked up: a malformed one is dropped before the provider is
     * asked, an unknown one costs one read. An event without Program never asks.
     */
    public function testOnlyAWellFormedProgrammeIsLookedUp(): void
    {
        foreach (['abc' => 0, '-1' => 0, '1#x' => 0, '0' => 0, '12345678901' => 0, '999999' => 1] as $program => $reads) {
            $_SESSION = [];
            $provider = $this->counted();
            $this->startWith($this->korbo($provider), (string) $program);
            self::assertSame($reads, $provider->programReads, (string) $program);
        }

        $_SESSION = [];
        $provider = $this->counted();
        $app = $this->createApp('minimal', [ProgramProviderInterface::class => $provider], fixtureEvent: true);
        self::assertSame(302, $this->startWith($app, '1')->getStatusCode());
        self::assertSame(0, $provider->programReads, 'an event without Program looks nothing up');
    }

    public function testAProviderFailureDropsTheTargetButStarts(): void
    {
        $app = $this->korbo(new class ($this->counted()) extends DelegatingProvider {
            public function getPrograms(): array
            {
                throw new \App\Program\ProgramUnavailableException('down');
            }
        });

        $response = $this->startWith($app, '1');
        self::assertSame(302, $response->getStatusCode());
        self::assertSame('/korbo26/profil', $response->getHeaderLine('Location'));
        self::assertStringContainsString('<p class="pairing-code" data-pairing-poll>483 291</p>', $this->html($app, '/profil'));
        self::assertSame(['status' => 'approved', 'next' => 'programy/moje'], $this->poll($app));
    }

    /** Review Focus 5. */
    public function testTheRestartKeepsTheReturnTarget(): void
    {
        $app = $this->korbo();
        $this->startWith($app, '1');

        self::assertMatchesRegularExpression(
            '#<form method="post" action="/korbo26/profil/propojit" class="stacked-form" data-write>\s*<input type="hidden" name="program" value="1">\s*<button type="submit" class="btn">Začít znovu</button>#u',
            $this->html($app, '/profil'),
        );

        // what that form sends
        $this->startWith($app, '1');
        self::assertSame(['status' => 'approved', 'next' => 'programy#section-1-program-1'], $this->poll($app));
    }

    public function testTheStartFormCarriesTheProgrammeFromTheQuery(): void
    {
        $app = $this->korbo();

        self::assertMatchesRegularExpression(
            '#<form method="post" action="/korbo26/profil/propojit" class="stacked-form" data-write>\s*<input type="hidden" name="program" value="7">\s*<button type="submit" class="btn profile-login-code">Přihlásit kódem</button>#u',
            $this->html($app, '/profil?program=7'),
        );
        self::assertStringNotContainsString('name="program"', $this->html($app, '/profil?program=abc'));
        self::assertStringNotContainsString('name="program"', $this->html($app, '/profil'));
    }

    /** Review Focus 4. */
    public function testWithoutProgramTheLandingIsProfil(): void
    {
        $app = $this->createApp('minimal', fixtureEvent: true);
        $this->request($app, 'POST', '/profil/propojit');
        self::assertSame(['status' => 'approved', 'next' => 'profil'], $this->poll($app));

        $_SESSION = [];
        $app = $this->createApp('minimal', fixtureEvent: true);
        $this->request($app, 'POST', '/profil/propojit');
        $response = $this->request($app, 'POST', '/profil/kontrola');
        self::assertSame(302, $response->getStatusCode());
        self::assertSame('/minimal/profil', $response->getHeaderLine('Location'));
        self::assertNotNull($this->auth($app)->identity(), 'the check logged the reader in');
    }

    public function testAnExpiredPairingHasNoNext(): void
    {
        $app = $this->korbo($this->polling(\App\Program\PairingStatus::Expired));
        $this->startWith($app, '1');

        self::assertSame(['status' => 'expired'], $this->poll($app));
    }

    /**
     * The roles fixture event, approved as $participantId: participant 1 is `ist` in `orange`
     * and registered for 107 (only for `purple`), 3 is `tl` in `orange` with no programmes,
     * 4 is `ot`.
     */
    private function rolesApprovingAs(int $participantId, ?ProgramProviderInterface $inner = null): App
    {
        $inner ??= new LocalProgramProvider(dirname(__DIR__) . '/fixtures/events/roles/fixtures', $this->stubState);
        $provider = new class ($inner, $participantId) extends DelegatingProvider {
            public function __construct(ProgramProviderInterface $inner, private readonly int $participantId)
            {
                parent::__construct($inner);
            }

            public function pollPairing(string $deviceCode): PairingPoll
            {
                return new PairingPoll(\App\Program\PairingStatus::Approved, 'stub-' . $this->participantId . '-0000000000000000', new \DateTimeImmutable('+6 months'));
            }
        };

        return $this->createApp('roles', [ProgramProviderInterface::class => $provider], fixtureEvent: true);
    }

    /** A sheet Program would not show the approving reader is no landing: the rules after it decide. */
    public function testALoginFromASheetNotOfferedToTheReaderFallsThrough(): void
    {
        // 103 is for `green` only: participant 1 (in `orange`, with a programme) lands on Moje
        $app = $this->rolesApprovingAs(1);
        $this->startWith($app, '103');
        self::assertSame(['status' => 'approved', 'next' => 'programy/moje'], $this->poll($app));

        // 104 is for `ist` only: participant 3 (`tl`, no programmes) lands on Seznam, here through the check button
        $_SESSION = [];
        $app = $this->rolesApprovingAs(3);
        $this->startWith($app, '104');
        $response = $this->request($app, 'POST', '/profil/kontrola');
        self::assertSame(302, $response->getStatusCode());
        self::assertSame('/roles/programy/seznam', $response->getHeaderLine('Location'));
    }

    public function testALoginFromASheetOfferedToTheReaderReturnsToIt(): void
    {
        // 102 is for `orange`, participant 1's subcamp
        $app = $this->rolesApprovingAs(1);
        $this->startWith($app, '102');
        self::assertSame(['status' => 'approved', 'next' => 'programy#section-1-program-102'], $this->poll($app));

        // 107 is for `purple` only, but participant 1 is registered for it
        $_SESSION = [];
        $app = $this->rolesApprovingAs(1);
        $this->startWith($app, '107');
        self::assertSame(['status' => 'approved', 'next' => 'programy#section-1-program-107'], $this->poll($app));

        // `ot` is shown every programme, 103 for `green` too
        $_SESSION = [];
        $app = $this->rolesApprovingAs(4);
        $this->startWith($app, '103');
        self::assertSame(['status' => 'approved', 'next' => 'programy#section-1-program-103'], $this->poll($app));
    }

    /** A list that cannot be read at the approval keeps the target, as before Program filtered. */
    public function testAnUnreadableListAtTheApprovalKeepsTheTarget(): void
    {
        $inner = new class (new LocalProgramProvider(dirname(__DIR__) . '/fixtures/events/roles/fixtures', $this->stubState)) extends DelegatingProvider {
            public bool $down = false;

            public function getPrograms(): array
            {
                if ($this->down) {
                    throw new \App\Program\ProgramUnavailableException('down');
                }

                return parent::getPrograms();
            }
        };
        $app = $this->rolesApprovingAs(1, $inner);
        $this->startWith($app, '103');
        $inner->down = true;

        self::assertSame(['status' => 'approved', 'next' => 'programy#section-1-program-103'], $this->poll($app));
    }

    /** A list that cannot be read at the approval is no failed login: the landing counts the enrolments only. */
    public function testAnUnreadableListAtTheApprovalLandsByTheEnrolments(): void
    {
        foreach ([1 => 'programy/moje', 2 => 'programy/seznam'] as $participantId => $landing) {
            $_SESSION = [];
            $local = new LocalProgramProvider(dirname(__DIR__) . '/fixtures/events/roles/fixtures', $this->stubState);
            $inner = new class ($local) extends DelegatingProvider {
                public function getPrograms(): array
                {
                    throw new \App\Program\ProgramUnavailableException('down');
                }
            };
            $app = $this->rolesApprovingAs($participantId, $inner);
            $this->request($app, 'POST', '/profil/propojit');

            self::assertSame(['status' => 'approved', 'next' => $landing], $this->poll($app));
            self::assertSame($participantId, $this->auth($app)->identity()?->participantId);
        }
    }

    public function testTheApprovalReadsTheListOnceForTheLandingAndTheReturnTarget(): void
    {
        $provider = $this->counted();
        $app = $this->korbo($provider);
        $this->request($app, 'POST', '/profil/propojit');
        $this->poll($app);
        self::assertSame(1, $provider->programReads, 'no target: the landing reads it once');

        $_SESSION = [];
        $provider = $this->counted();
        $app = $this->korbo($provider);
        $this->startWith($app, '1');
        $this->poll($app);
        self::assertSame(2, $provider->programReads, 'the start once, the approval once for landing and target');
    }

    // --- secrets stay on the server ---

    /** The session token and the device code live in the server-side session only; the user code is the one thing shown. */
    public function testNeitherTheTokenNorTheDeviceCodeIsEverRendered(): void
    {
        $app = $this->korbo();
        $this->request($app, 'POST', '/profil/propojit');
        $deviceCode = $_SESSION['korbo26']['pairing']['deviceCode'];
        self::assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $deviceCode);
        foreach ([[], ['X-Screen' => '1']] as $headers) {
            $pending = (string) $this->request($app, 'GET', '/profil', headers: $headers)->getBody();
            self::assertStringContainsString('483 291', $pending);
            self::assertStringNotContainsString($deviceCode, $pending);
        }

        $this->poll($app);
        $token = $_SESSION['korbo26']['identity']['sessionToken'];
        self::assertMatchesRegularExpression('/^stub-1-[0-9a-f]{16}$/', $token);
        foreach (['/', '/profil', '/programy', '/nastenka'] as $path) {
            foreach ([[], ['X-Screen' => '1']] as $headers) {
                $html = (string) $this->request($app, 'GET', $path, headers: $headers)->getBody();
                self::assertStringNotContainsString($token, $html, $path);
                self::assertStringNotContainsString($deviceCode, $html, $path);
            }
        }
    }

    /** A paired reader's start starts nothing: no pairing at kissj, no attempt counted. */
    public function testAStartWhilePairedChangesNothing(): void
    {
        $provider = $this->counted();
        $app = $this->korbo($provider);
        $this->pair($app);
        $token = $_SESSION['korbo26']['identity']['sessionToken'];

        $response = $this->request($app, 'POST', '/profil/propojit');

        self::assertSame(302, $response->getStatusCode());
        self::assertSame('/korbo26/profil', $response->getHeaderLine('Location'));
        self::assertSame(1, $provider->pairingStarts, 'only the pairing that logged in');
        self::assertArrayNotHasKey('pairing', $_SESSION['korbo26']);
        self::assertSame($token, $_SESSION['korbo26']['identity']['sessionToken']);
        self::assertSame(1, (int) $app->getContainer()->get(\PDO::class)->query('SELECT COUNT(*) FROM pairing_attempts')->fetchColumn(), 'only the start that paired was counted');
    }

    public function testAnExpiredCodeSaysSo(): void
    {
        $app = $this->korbo(new class ($this->counted()) extends DelegatingProvider {
            public function pollPairing(string $deviceCode): PairingPoll
            {
                return new PairingPoll(\App\Program\PairingStatus::Expired);
            }
        });
        $this->request($app, 'POST', '/profil/propojit');

        self::assertSame(['status' => 'expired'], $this->poll($app));
        self::assertStringContainsString('Kód vypršel, začni znovu.', $this->html($app, '/profil'));
        // the pairing is gone with it, and asking again changes nothing
        self::assertSame(['status' => 'expired'], $this->poll($app));
        self::assertStringContainsString('vypršel', $this->html($app, '/profil'), 'the line is still there');
        self::assertStringContainsString(
            'vypršel',
            (string) $this->request($app, 'GET', '/profil', headers: ['X-Screen' => '1'])->getBody(),
            'and in the fragment',
        );

        // a new start is a new attempt: the old outcome goes
        $this->request($app, 'POST', '/profil/propojit');
        self::assertStringNotContainsString('vypršel', $this->html($app, '/profil'));
        self::assertArrayNotHasKey('pairingOutcome', $_SESSION['korbo26']);
    }

    public function testPendingAndSlowDownKeepThePairing(): void
    {
        $statuses = [\App\Program\PairingStatus::Pending, \App\Program\PairingStatus::SlowDown];
        $app = $this->korbo(new class ($this->counted(), $statuses) extends DelegatingProvider {
            public function __construct(ProgramProviderInterface $inner, private array $statuses)
            {
                parent::__construct($inner);
            }

            public function pollPairing(string $deviceCode): PairingPoll
            {
                $next = array_shift($this->statuses);

                return $next === null ? parent::pollPairing($deviceCode) : new PairingPoll($next);
            }
        });
        $this->request($app, 'POST', '/profil/propojit');

        self::assertSame(['status' => 'pending'], $this->poll($app));
        self::assertSame(['status' => 'slowDown'], $this->poll($app));
        self::assertStringContainsString('data-pairing-poll', $this->html($app, '/profil'));
        self::assertSame(['status' => 'approved', 'next' => 'programy/moje'], $this->poll($app));
    }

    public function testAFailedParticipantReadAfterTheApprovalKeepsPolling(): void
    {
        $provider = new class ($this->counted()) extends DelegatingProvider {
            public int $failures = 1;

            public function getParticipant(string $sessionToken): Participant
            {
                if ($this->failures-- > 0) {
                    throw new \App\Program\ProgramUnavailableException('down');
                }

                return parent::getParticipant($sessionToken);
            }
        };
        $app = $this->korbo($provider);
        $this->request($app, 'POST', '/profil/propojit');

        $response = $this->request($app, 'GET', '/profil/propojit/stav');
        self::assertSame(200, $response->getStatusCode());
        self::assertSame('{"status":"pending"}', (string) $response->getBody());
        self::assertNull($this->auth($app)->identity());
        self::assertStringContainsString('data-pairing-poll', $this->html($app, '/profil'));

        // kissj re-issues the approval within a minute: the next poll collects it
        self::assertSame(['status' => 'approved', 'next' => 'programy/moje'], $this->poll($app));
        self::assertSame(1, $this->auth($app)->identity()?->participantId);
    }

    public function testAFailedPollKeepsThePairingAndExplainsNothing(): void
    {
        $provider = new class ($this->counted()) extends DelegatingProvider {
            public int $failures = 1;

            public function pollPairing(string $deviceCode): PairingPoll
            {
                if ($this->failures-- > 0) {
                    throw new \App\Program\ProgramUnavailableException('down');
                }

                return parent::pollPairing($deviceCode);
            }
        };
        $app = $this->korbo($provider);
        $this->request($app, 'POST', '/profil/propojit');

        $response = $this->request($app, 'GET', '/profil/propojit/stav');
        self::assertSame(200, $response->getStatusCode());
        self::assertSame('{"status":"pending"}', (string) $response->getBody());
        $html = $this->html($app, '/profil');
        self::assertStringContainsString('483 291', $html);
        self::assertStringNotContainsString('<p class="notice">', $html);
        self::assertStringNotContainsString('nedaří', $html);

        self::assertSame(['status' => 'approved', 'next' => 'programy/moje'], $this->poll($app));
    }

    public function testAMalformedPollAnswerIsAFailedPollToo(): void
    {
        $app = $this->korbo(new class ($this->counted()) extends DelegatingProvider {
            public function pollPairing(string $deviceCode): PairingPoll
            {
                throw new ProgramDataException('not a poll answer');
            }
        });
        $this->request($app, 'POST', '/profil/propojit');

        self::assertSame(['status' => 'pending'], $this->poll($app));
        self::assertStringContainsString('483 291', $this->html($app, '/profil'));
    }

    // --- the logout ---

    public function testTheLogoutRevokesAndForgetsTheParticipant(): void
    {
        $provider = $this->counted();
        $app = $this->korbo($provider);
        $this->pair($app);

        $response = $this->request($app, 'POST', '/profil/odpojit');
        self::assertSame(302, $response->getStatusCode());
        self::assertSame('/korbo26/profil', $response->getHeaderLine('Location'));
        self::assertSame(1, $provider->revokes);

        $programs = $this->html($app, '/programy');
        self::assertStringNotContainsString('<p class="sheet-mine">', $programs);
        self::assertStringNotContainsString('tab-avatar', $programs);
        self::assertStringContainsString('Nejsi přihlášen', $this->html($app, '/profil'));
    }

    public function testAFailedRevokeStillLogsOut(): void
    {
        $app = $this->korbo(new class ($this->counted()) extends DelegatingProvider {
            public function revokeSession(string $sessionToken): void
            {
                throw new SessionExpiredException();
            }
        });
        $this->pair($app);
        $this->request($app, 'POST', '/profil/odpojit');

        self::assertStringContainsString('Nejsi přihlášen', $this->html($app, '/profil'));
    }

    /**
     * A revoke kissj answers with 401 found the session already gone: that is the outcome the
     * logout wanted, not a fault, so nothing is filed. Any other failure is.
     */
    public function testARevokeOfAnExpiredSessionIsNotReportedButAnOutageIs(): void
    {
        foreach ([[new SessionExpiredException(), 0], [new \App\Program\ProgramUnavailableException('down'), 1]] as [$failure, $expected]) {
            $_SESSION = [];
            $app = $this->korbo(new class ($this->counted(), $failure) extends DelegatingProvider {
                public function __construct(ProgramProviderInterface $inner, private readonly \Throwable $failure)
                {
                    parent::__construct($inner);
                }

                public function revokeSession(string $sessionToken): void
                {
                    throw $this->failure;
                }
            });
            $this->pair($app);

            $captured = $this->capturingSentry(function () use ($app): void {
                $this->request($app, 'POST', '/profil/odpojit');
            });

            self::assertCount($expected, $captured, $failure::class);
            self::assertStringContainsString('Nejsi přihlášen', $this->html($app, '/profil'), $failure::class);
        }
    }

    /**
     * Runs $fn with a Sentry client that records every exception it is handed.
     *
     * @return list<\Throwable>
     */
    private function capturingSentry(\Closure $fn): array
    {
        $captured = [];
        $client = self::createStub(\Sentry\ClientInterface::class);
        // tracing off, so the transaction middleware starts nothing
        $client->method('getOptions')->willReturn(new \Sentry\Options(['traces_sample_rate' => null]));
        $client->method('captureException')->willReturnCallback(static function (\Throwable $e) use (&$captured) {
            $captured[] = $e;

            return null;
        });
        \Sentry\SentrySdk::init($client);
        try {
            $fn();
        } finally {
            \Sentry\SentrySdk::init();
        }

        return $captured;
    }

    public function testACrossSiteLogoutIs403AndKeepsTheReaderLoggedIn(): void
    {
        $provider = $this->counted();
        $app = $this->korbo($provider);
        $this->pair($app);

        $response = $this->request($app, 'POST', '/profil/odpojit', [], ['Sec-Fetch-Site' => 'cross-site']);

        self::assertSame(403, $response->getStatusCode());
        self::assertSame(0, $provider->revokes);
        self::assertStringContainsString('tab-avatar', $this->html($app, '/profil'));
    }

    public function testAnExpiredSessionOnProgramLogsOut(): void
    {
        $app = $this->korbo(new class ($this->counted()) extends DelegatingProvider {
            public function getParticipant(string $sessionToken): Participant
            {
                throw new SessionExpiredException();
            }
        });
        $this->loginAs($app, 1, 'Jana Nováková');

        $html = $this->html($app, '/programy');
        self::assertStringContainsString('Propojení s KissJ už neplatí, přihlas se znovu.', $html);
        self::assertStringNotContainsString('tab-avatar', $html);
        self::assertNull($this->auth($app)->identity());
    }

    public function testTheOldTieRoutesAreGone(): void
    {
        $app = $this->korbo();

        self::assertSame(404, $this->request($app, 'POST', '/profil/tie', ['tieCode' => 'KORBO1'])->getStatusCode());
        self::assertSame(404, $this->request($app, 'GET', '/profil/tie')->getStatusCode());
    }

    public function testPairingOneEventDoesNotLogIntoAnother(): void
    {
        $this->pair($this->korbo());

        self::assertStringContainsString('Nejsi přihlášen', $this->html($this->createApp('obrok27'), '/profil'));
    }

    private function auth(App $app): \App\Auth\Authenticator
    {
        return $app->getContainer()->get(\App\Auth\Authenticator::class);
    }

    // --- what Program shows the reader, on Profil ---

    /**
     * The roles fixture event: participant 1 is `ist` in `orange` (Oranžový), 3 `tl` in
     * `orange`, 4 `ot` in no subcamp. Under the name, the role and the subcamp, then what
     * Program shows them.
     */
    public function testProfilSaysTheRoleTheSubcampAndWhatProgramShows(): void
    {
        $app = $this->createApp('roles', fixtureEvent: true);
        $this->loginAs($app, 3, 'Jana Nováková');

        $html = $this->html($app, '/profil');

        self::assertMatchesRegularExpression(
            '#Jana Nováková</h2>\s*<p class="profile-role">Vedoucí oddílů · Oranžový subcamp</p>\s*<p class="profile-filter">V Programu vidíš jen programy určené pro tebe.</p>#u',
            $html,
        );
    }

    public function testProfilTellsOtThatProgramShowsEverything(): void
    {
        $app = $this->createApp('roles', fixtureEvent: true);
        $this->loginAs($app, 4, 'Jana Nováková');

        $html = $this->html($app, '/profil');

        // ot is in no subcamp: the role alone
        self::assertStringContainsString('<p class="profile-role">Organizační tým</p>', $html);
        self::assertStringContainsString('<p class="profile-filter">V Programu vidíš všechny programy.</p>', $html);
        self::assertStringNotContainsString('jen programy určené pro tebe', $html);
    }

    /** A subcamp name the provider cannot read shows as its code. */
    public function testProfilShowsTheSubcampCodeWhenTheNamesCannotBeRead(): void
    {
        $provider = new class (new LocalProgramProvider(dirname(__DIR__) . '/fixtures/events/roles/fixtures', $this->stubState)) extends DelegatingProvider {
            public function getSubcampNames(): array
            {
                throw new \App\Program\ProgramUnavailableException('kissj is down');
            }
        };
        $app = $this->createApp('roles', [ProgramProviderInterface::class => $provider], fixtureEvent: true);
        $this->loginAs($app, 1, 'Jana Nováková');

        self::assertStringContainsString('<p class="profile-role">IST · orange subcamp</p>', $this->html($app, '/profil'));
    }

    /** A participant without role and subcamp, as from a kissj before 4.1: neither line. */
    public function testProfilWithoutRoleAndSubcampSaysNothingOfThem(): void
    {
        $app = $this->korbo();
        $this->loginAs($app, 1, 'Jana Nováková');

        $html = $this->html($app, '/profil');

        self::assertStringContainsString('Jana Nováková</h2>', $html);
        self::assertStringNotContainsString('profile-role', $html);
        self::assertStringNotContainsString('profile-filter', $html);
    }

    /** An event without Program has the role line but no sentence about Program. */
    public function testProfilOfAnEventWithoutProgramSaysNothingOfProgram(): void
    {
        $app = $this->createApp('inbox', [
            ProgramProviderInterface::class => new LocalProgramProvider(dirname(__DIR__) . '/fixtures/events/roles/fixtures', $this->stubState),
        ], fixtureEvent: true);
        $this->loginAs($app, 3, 'Jana Nováková');

        $html = $this->html($app, '/profil');

        self::assertStringContainsString('<p class="profile-role">Vedoucí oddílů · Oranžový subcamp</p>', $html);
        self::assertStringNotContainsString('profile-filter', $html);
    }

    /** @return iterable<string, array{\Throwable}> */
    public static function profilReadFailures(): iterable
    {
        yield 'an outage' => [new \App\Program\ProgramUnavailableException('kissj is down')];
        yield 'bad data' => [new ProgramDataException('kissj sent no participant for the session endpoint')];
    }

    /** A participant read that fails shows neither line, and logs nobody out. */
    #[\PHPUnit\Framework\Attributes\DataProvider('profilReadFailures')]
    public function testAFailedParticipantReadOnProfilShowsNeitherLine(\Throwable $failure): void
    {
        $provider = new class (new LocalProgramProvider(dirname(__DIR__) . '/fixtures/events/roles/fixtures', $this->stubState), $failure) extends DelegatingProvider {
            public function __construct(ProgramProviderInterface $inner, private readonly \Throwable $failure)
            {
                parent::__construct($inner);
            }

            public function getParticipant(string $sessionToken): Participant
            {
                throw $this->failure;
            }
        };
        $app = $this->createApp('roles', [ProgramProviderInterface::class => $provider], fixtureEvent: true);
        $this->loginAs($app, 3, 'Jana Nováková');

        $html = $this->html($app, '/profil');

        self::assertStringContainsString('Jana Nováková</h2>', $html);
        self::assertStringNotContainsString('profile-role', $html);
        self::assertStringNotContainsString('profile-filter', $html);
    }

    /** kissj no longer knows the session: Profil's own read logs the reader out and says why. */
    public function testAGoneSessionOnProfilLogsOutThere(): void
    {
        $app = $this->korbo(new class ($this->counted()) extends DelegatingProvider {
            public function getParticipant(string $sessionToken): Participant
            {
                throw new SessionExpiredException();
            }
        });
        $this->loginAs($app, 1, 'Jana Nováková');

        $html = $this->html($app, '/profil');

        self::assertStringContainsString('Nejsi přihlášen', $html);
        self::assertStringContainsString('Propojení s KissJ už neplatí', $html);
        self::assertStringNotContainsString('profile-role', $html);
        self::assertNull($this->auth($app)->identity());
    }

    public function testLoggedOutProfilSaysNothingOfRoles(): void
    {
        $html = $this->html($this->createApp('roles', fixtureEvent: true), '/profil');

        self::assertStringContainsString('Nejsi přihlášen', $html);
        self::assertStringNotContainsString('profile-role', $html);
        self::assertStringNotContainsString('profile-filter', $html);
    }

    // --- the reader's KissJ registration, on Profil ---

    /** A paired reader whose registration is not known, on an event with `kissjUrl`: a plain link under the role lines, to a new tab. */
    public function testThePairedProfilLinksTheReadersKissjRegistration(): void
    {
        $app = $this->korbo();
        $this->loginAs($app, 1, 'Jana Nováková');

        $html = $this->html($app, '/profil');

        self::assertStringContainsString('<a class="btn profile-kissj" href="https://kissj.net/v2/event/korbo26" target="_blank" rel="noopener">Moje registrace v KissJ ↗</a>', $html);
        // inside the paired box, after its lines
        self::assertGreaterThan(strpos($html, 'class="profile-who"'), strpos($html, 'Moje registrace v KissJ'));
        self::assertLessThan(strpos($html, 'data-device-card') ?: PHP_INT_MAX, strpos($html, 'Moje registrace v KissJ'));
    }

    /** Review Focus: only `identity` shows the button, not the logged-out nor the pending Profil. */
    public function testOnlyAPairedReaderGetsTheKissjButton(): void
    {
        $app = $this->korbo();
        self::assertStringNotContainsString('Moje registrace v KissJ', $this->html($app, '/profil'));

        $this->request($app, 'POST', '/profil/propojit');
        $html = $this->html($app, '/profil');
        self::assertStringContainsString('data-pairing-poll', $html);
        self::assertStringNotContainsString('Moje registrace v KissJ', $html);
    }

    /** Review Focus: an event without `kissjUrl` boots and its paired Profil has no button. */
    public function testAnEventWithoutKissjUrlHasNoKissjButton(): void
    {
        $app = $this->createApp('roles', fixtureEvent: true);
        $this->loginAs($app, 3, 'Jana Nováková');

        $html = $this->html($app, '/profil');

        self::assertStringContainsString('Jana Nováková</h2>', $html);
        self::assertStringNotContainsString('Moje registrace v KissJ', $html);
        self::assertStringNotContainsString('profile-kissj', $html);
    }

    // --- Moje registrace and Nastavení appky ---

    /** @param array<string, mixed> $overrides */
    private function blocksProfil(?int $participantId, array $overrides = []): string
    {
        $app = $this->createApp('blocks', $overrides, fixtureEvent: true);
        if ($participantId !== null) {
            $this->loginAs($app, $participantId, 'Jana Nováková');
        }
        $response = $this->request($app, 'GET', '/profil');
        self::assertSame(200, $response->getStatusCode());

        return (string) $response->getBody();
    }

    /** "Moje registrace" alone. A failed assertion on it prints the section, so no test looks for an entry code in it. */
    private static function registration(string $html): string
    {
        self::assertSame(1, preg_match('#<section class="profile-registration".*?</section>#s', $html, $section), 'no Moje registrace');

        return $section[0];
    }

    /** @return array<string, string> the facts of the section's list, in their order; the group's without its link */
    private static function facts(string $section): array
    {
        preg_match_all('#<dt>([^<]*)</dt>\s*<dd[^>]*>([^<]*?)\s*(?:<a [^>]*>[^<]*</a>)?</dd>#', $section, $rows);

        return array_combine($rows[1], $rows[2]);
    }

    public function testMojeRegistraceShowsWhatKissjKnows(): void
    {
        $html = $this->blocksProfil(1);
        $section = self::registration($html);

        self::assertStringContainsString('<h2>Moje registrace</h2>', $section);
        self::assertSame(['Stav' => 'Zaplacená', 'Oddíl' => 'Bobři · vede Petr Novák', 'Osobní kód' => 'ABCDEF'], self::facts($section));
        self::assertMatchesRegularExpression('#<svg [^>]*aria-label="Vstupní QR kód".*?</svg>\s*<figcaption>\s*<strong>Vstupní QR kód</strong>\s*Ukaž ho při příjezdu na akci\.#s', $section);
        self::assertStringContainsString('<a class="btn profile-kissj" href="https://kissj.example/v2/event/blocks" target="_blank" rel="noopener">Moje registrace v KissJ ↗</a>', $section);
        self::assertSame(1, substr_count($html, 'Moje registrace v KissJ ↗'), 'the link is there once');
        // the name and what Program shows first, then the registration, then the settings
        $order = array_map(static fn(string $part): int|false => strpos($html, $part), ['class="profile-who"', 'class="profile-filter"', '<h2>Moje registrace</h2>', '<h2>Nastavení appky</h2>']);
        self::assertNotContains(false, $order);
        $sorted = $order;
        sort($sorted);
        self::assertSame($sorted, $order);
    }

    public function testAGroupIsShownWithItsLabel(): void
    {
        $section = self::registration($this->blocksProfil(3));

        self::assertSame(['Stav' => 'Zaplacená', 'Oddíl' => 'Stopaři'], self::facts($section));
        self::assertStringContainsString('<svg', $section);
        self::assertStringNotContainsString('tel:', $section);
        self::assertStringNotContainsString('Zavolat vedoucímu', $section);
    }

    public function testAGroupWithALeadersPhoneOffersACall(): void
    {
        $section = self::registration($this->blocksProfil(1, [
            ProgramProviderInterface::class => new class (new LocalProgramProvider(dirname(__DIR__) . '/fixtures/events/blocks/fixtures', $this->stubState)) extends DelegatingProvider {
                public function getParticipant(string $sessionToken): Participant
                {
                    $group = new Group('troop', 'Stopaři', 'Petr Novák', '+420 777 123 456');

                    return new Participant(1, 'Jana', [], registration: new Registration('paid', null, null, $group, []));
                }
            },
        ]));

        self::assertMatchesRegularExpression('#<div data-key="group"><dt>Oddíl</dt><dd>Stopaři · vede Petr Novák\s*<a class="btn" href="tel:\+420777123456" data-key="leader-call">Zavolat vedoucímu</a></dd></div>#u', $section);
    }

    public function testAnUnpaidReaderHasNoQr(): void
    {
        $section = self::registration($this->blocksProfil(2));

        self::assertSame(['Stav' => 'Schválená, čeká na platbu'], self::facts($section));
        self::assertStringNotContainsString('<svg', $section);
        self::assertStringNotContainsString('Vstupní QR kód', $section);
    }

    /** Whoever holds it enters as the participant: it is in the QR's drawing and in no text, whole or without its dashes. */
    public function testTheEntryCodeIsNowhereButTheQr(): void
    {
        $rows = json_decode((string) file_get_contents(dirname(__DIR__) . '/fixtures/events/blocks/fixtures/registrations.json'), true, flags: JSON_THROW_ON_ERROR);
        foreach ([1, 3] as $id) {
            $html = $this->blocksProfil($id);
            $code = $rows[$id]['entryCode'];

            self::assertStringContainsString('aria-label="Vstupní QR kód"', self::registration($html));
            // bools: a failed string assertion would print the code
            foreach ([$code, str_replace('-', '', $code), base64_encode($code), explode('-', $code)[4]] as $form) {
                self::assertFalse(stripos($html, $form) !== false, 'the entry code of participant ' . $id . ' is in the page');
            }
        }
    }

    public function testWithoutARegistrationThereIsNoSection(): void
    {
        $roles = $this->createApp('roles', fixtureEvent: true);
        $this->loginAs($roles, 3, 'Jana Nováková');
        self::assertStringNotContainsString('profile-registration', $this->html($roles, '/profil'));

        self::assertStringNotContainsString('profile-registration', $this->blocksProfil(null));
        // paired, and KissJ did not answer: no section, the link stays
        $html = $this->blocksProfil(1, [ProgramProviderInterface::class => new class (new LocalProgramProvider(dirname(__DIR__) . '/fixtures/events/blocks/fixtures', $this->stubState)) extends DelegatingProvider {
            public function getParticipant(string $sessionToken): Participant
            {
                throw new \App\Program\ProgramUnavailableException('kissj is down');
            }
        }]);
        self::assertStringContainsString('Jana Nováková</h2>', $html);
        self::assertStringNotContainsString('profile-registration', $html);
        self::assertSame(1, substr_count($html, 'Moje registrace v KissJ ↗'));
    }

    /** The registration stands without the QR, and one line in the log says so, naming only the event. */
    public function testAQrThatCannotBeDrawnIsLeftOutAndLogged(): void
    {
        $log = new \Monolog\Handler\TestHandler();
        $html = $this->blocksProfil(1, [
            \Psr\Log\LoggerInterface::class => new \Monolog\Logger('test', [$log]),
            ProgramProviderInterface::class => new class (new LocalProgramProvider(dirname(__DIR__) . '/fixtures/events/blocks/fixtures', $this->stubState)) extends DelegatingProvider {
                public function getParticipant(string $sessionToken): Participant
                {
                    return new Participant(1, 'Jana', [], registration: new Registration('paid', 'ABCDEF', str_repeat('x', 5000), null, []));
                }
            },
        ]);

        $section = self::registration($html);
        self::assertSame(['Stav' => 'Zaplacená', 'Osobní kód' => 'ABCDEF'], self::facts($section));
        self::assertStringNotContainsString('<svg', $section);
        self::assertStringNotContainsString('Vstupní QR kód', $section);
        self::assertSame([['profile.qr-failed', ['event' => 'blocks']]], array_map(static fn(\Monolog\LogRecord $record): array => [$record->message, $record->context], $log->getRecords()));
    }

    public function testNastaveniAppkyHoldsTheDeviceCardTheLogoutAndOAplikaci(): void
    {
        $app = $this->createApp('obrok27');
        $loggedOut = $this->html($app, '/profil');
        $this->loginAs($app, 1, 'Jana Nováková');
        $paired = $this->html($app, '/profil');

        foreach (['logged out' => $loggedOut, 'paired' => $paired] as $who => $html) {
            self::assertSame(1, preg_match('#<section class="profile-settings".*#s', $html, $settings), $who);
            self::assertStringContainsString('<h2>Nastavení appky</h2>', $settings[0], $who);
            // the card's headings are under the section's
            self::assertStringContainsString('<h3>Nastav si aplikaci</h3>', $settings[0], $who);
            self::assertStringContainsString('<h4>1. Ulož si Obrok 27 na plochu</h4>', $settings[0], $who);
            self::assertStringContainsString('<h4>2. Zapni si notifikace</h4>', $settings[0], $who);
            self::assertSame(1, substr_count($settings[0], '<h2>'), $who);
            self::assertStringContainsString('<h3>O aplikaci</h3>', $settings[0], $who);
            self::assertStringContainsString('src="events/obrok27/SKAUT_horizontalni_logo_podklad_bily.svg"', $settings[0], $who);
            self::assertStringContainsString('Obrok 27 pořádá <a href="https://www.skaut.cz/" target="_blank" rel="noopener">Junák - český skaut</a>', $settings[0], $who);
            self::assertStringContainsString('S ❤ vybrousil Lung', $settings[0], $who);
            self::assertSame($who === 'paired', str_contains($settings[0], 'action="/obrok27/profil/odpojit"'), $who);
        }
        self::assertLessThan(strpos($paired, 'O aplikaci'), strpos($paired, 'Odhlásit se z aplikace'));
        // an event without a footer line: the credit alone, no empty link
        $korbo = $this->html($this->korbo(), '/profil');
        self::assertStringContainsString('S ❤ vybrousil Lung', $korbo);
        self::assertStringNotContainsString('<a href=""', $korbo);
    }
}
