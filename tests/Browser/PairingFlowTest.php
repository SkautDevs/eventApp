<?php

declare(strict_types=1);

namespace Tests\Browser;

use PHPUnit\Framework\Attributes\Group;

/**
 * The pairing as a reader goes through it: Profil, "Přihlásit kódem", the code on
 * the screen, and the page's own poll logging the app in and landing where the poll's
 * `next` says (Moje, Seznam, or the sheet the login started from) — no reload by hand,
 * and no history entry of its own: the start and the approval each replace Profil's. The
 * local source approves on the first poll, so the poll is held back in the page until the
 * code has been seen.
 */
#[Group('browser')]
final class PairingFlowTest extends BrowserTestCase
{
    /** Holds every pairing poll of a document until window.__releasePoll is set. */
    private const string HOLD_POLL = <<<'JS'
        (function () {
            var original = window.fetch;
            window.fetch = function (input, init) {
                var url = typeof input === 'string' ? input : (input && input.url) || '';
                if (String(url).indexOf('profil/propojit/stav') === -1 || window.__releasePoll) {
                    return original.apply(this, arguments);
                }
                return new Promise(function (resolve, reject) {
                    var timer = setInterval(function () {
                        if (window.__releasePoll) {
                            clearInterval(timer);
                            original.call(window, input, init).then(resolve, reject);
                        }
                    }, 50);
                });
            };
        })();
        JS;

    public function testTheCodeIsShownAndTheApprovalLandsOnMoje(): void
    {
        // logged out, whatever ran before
        self::visit('/korbo26/');
        self::$browser->manage()->deleteAllCookies();

        $devTools = self::devTools();
        $hold = (string) $devTools->execute('Page.addScriptToEvaluateOnNewDocument', ['source' => self::HOLD_POLL])['identifier'];
        try {
            self::visit('/korbo26/profil');
            self::waitFor('return document.readyState === "complete";');
            self::assertStringContainsString('Nejsi přihlášen', (string) self::script('return document.querySelector(\'[data-screen="/korbo26/profil"]\').textContent;'));
            self::tap('[data-screen="/korbo26/profil"] form[action="/korbo26/profil/propojit"] button.profile-login-code');

            self::waitFor('const code = document.querySelector("[data-pairing-poll]"); return code !== null && code.textContent.trim() === "483 291";');
            self::assertSame('Čekám na potvrzení v KissJ…', self::script('return document.querySelector("[data-pairing-status]").textContent.trim();'));
            // drawn, not just present: the push script once hid it as one of its own status lines
            self::waitFor('return document.readyState === "complete";');
            self::assertTrue(self::script('const line = document.querySelector("[data-pairing-status]"); return !line.hidden && line.getClientRects().length > 0;'), 'the waiting line is visible');
            self::assertSame(
                ['https://kissj.example/pairing', '_blank'],
                self::script('const a = Array.from(document.querySelectorAll("a.btn-primary")).find(l => l.textContent.includes("Otevřít KissJ")); return [a.href, a.target];'),
            );
            self::script('window.__beforeApproval = 1;');

            // KissJ approves: the page's next poll collects it and lands on the poll's next, Moje
            self::script('window.__releasePoll = true;');
            self::waitFor('return document.readyState === "complete" && location.pathname === "/korbo26/programy/moje";', [], 10);
            self::assertNull(self::script('return window.__beforeApproval === undefined ? null : window.__beforeApproval;'), 'the landing is a new document');
            self::waitFor('const a = document.querySelector(".tab-avatar"); return a !== null && a.textContent.trim() === "JN";');
            self::assertSame('list', self::script('return document.querySelector("[data-pg-root]").dataset.view;'));
            self::assertTrue(self::script('const t = document.querySelector("[data-toast]"); return t !== null && t.textContent.includes("Jsi přihlášen");'), 'the login toast is on the landing');
        } finally {
            $devTools->execute('Page.removeScriptToEvaluateOnNewDocument', ['identifier' => $hold]);
        }

        // the participant's programmes are marked
        self::waitFor('return document.querySelector(".pl-item.is-registered") !== null;');
    }

    /** A participant with no programmes lands on Seznam. */
    public function testALoginWithoutProgrammesLandsOnSeznam(): void
    {
        self::resetStubState();
        self::writeStubRegistrations('korbo26', ['1' => []]);
        try {
            self::visit('/korbo26/');
            self::$browser->manage()->deleteAllCookies();
            self::visit('/korbo26/profil');
            self::waitFor('return document.readyState === "complete";');
            self::tap('[data-screen="/korbo26/profil"] form[action="/korbo26/profil/propojit"] button.profile-login-code');

            self::waitFor('return document.readyState === "complete" && location.pathname === "/korbo26/programy/seznam";', [], 20);
            self::assertSame('overview', self::script('return document.querySelector("[data-pg-root]").dataset.view;'));
            self::assertTrue(self::script('const t = document.querySelector("[data-toast]"); return t !== null && t.textContent.includes("Jsi přihlášen");'), 'the login toast is on the landing');
        } finally {
            self::resetStubState();
        }
    }

    /**
     * Review Focus 3: a login started from a programme's sheet comes back to that sheet, on
     * miquik26, whose programme 4 takes enrolment.
     */
    public function testALoginFromASheetComesBackToIt(): void
    {
        self::visit('/miquik26/');
        self::$browser->manage()->deleteAllCookies();
        self::visit('/miquik26/programy#section-2-program-4');
        self::waitFor('return document.querySelector(\'.sheet.is-open .sheet-body.is-open[data-pg-detail="4"]\') !== null;');
        self::script('window.__sheet = 1;');

        self::tap('.sheet-body.is-open .sheet-footer a[data-key="unpaired"]');
        self::waitFor('return location.pathname === "/miquik26/profil" && location.search === "?program=4" && window.__sheet === undefined && document.readyState === "complete";');
        $start = '[data-screen="/miquik26/profil"] form[action="/miquik26/profil/propojit"]';
        self::assertNotNull(self::script('return document.querySelector(arguments[0] + \' input[name="program"][value="4"]\');', [$start]), 'the start form carries the programme');

        self::tap($start . ' button.profile-login-code');
        self::waitFor('return document.readyState === "complete" && location.pathname === "/miquik26/programy" && location.hash === "#section-2-program-4" && document.querySelector(\'.sheet.is-open .sheet-body.is-open[data-pg-detail="4"]\') !== null;', [], 20);
        self::assertTrue(self::script('const t = document.querySelector("[data-toast]"); return t !== null && t.textContent.includes("Jsi přihlášen");'), 'the login toast is over the sheet');
    }

    /**
     * The return target belongs to the address that named it: Profil opened from a sheet
     * (`?program=1`) and then left, comes back by its tab without the programme.
     */
    public function testATabVisitToProfilCarriesNoOldReturnTarget(): void
    {
        self::visit('/korbo26/');
        self::$browser->manage()->deleteAllCookies();
        self::visit('/korbo26/profil?program=1');
        self::waitFor('return document.readyState === "complete";');
        $field = '[data-screen="/korbo26/profil"] form[action="/korbo26/profil/propojit"] input[name="program"]';
        self::assertSame('1', self::script('const f = document.querySelector(arguments[0]); return f === null ? null : f.value;', [$field]));

        self::tap('.tabbar a[href="/korbo26/"]');
        self::waitFor('const s = document.querySelector(\'[data-screen="/korbo26/"]\'); return s !== null && !s.hidden && location.pathname === "/korbo26/";');
        self::tap('.tabbar a[href="/korbo26/profil"]');
        // the copy served for ?program=1 is on show at once, then revalidated for the plain address
        self::waitFor('const s = document.querySelector(\'[data-screen="/korbo26/profil"]\'); return s !== null && !s.hidden && location.pathname === "/korbo26/profil" && s.querySelector(\'form[action="/korbo26/profil/propojit"]\') !== null && document.querySelector(arguments[0]) === null;', [$field]);
        self::assertSame('', self::script('return location.search;'));
        self::assertNull(self::script('const f = document.querySelector(arguments[0]); return f === null ? null : f.value;', [$field]), 'the Profil tab brought back the old return target');
    }

    /**
     * Back to the entry that named the target brings it back: the `profil?program=1` entry,
     * after a tab visit dropped the field, shows the start form with `program` = 1 again.
     */
    public function testBackToTheQueriedProfilEntryBringsItsReturnTargetBack(): void
    {
        self::visit('/korbo26/');
        self::$browser->manage()->deleteAllCookies();
        self::visit('/korbo26/profil?program=1');
        self::waitFor('return document.readyState === "complete";');
        $profil = '[data-screen="/korbo26/profil"]';
        $field = $profil . ' form[action="/korbo26/profil/propojit"] input[name="program"]';
        self::assertSame('1', self::script('const f = document.querySelector(arguments[0]); return f === null ? null : f.value;', [$field]));
        self::script('window.__noReload = 1;');

        self::tap('.tabbar a[href="/korbo26/"]');
        self::waitFor('const s = document.querySelector(\'[data-screen="/korbo26/"]\'); return s !== null && !s.hidden && location.pathname === "/korbo26/";');
        self::tap('.tabbar a[href="/korbo26/profil"]');
        self::waitFor('const s = document.querySelector(arguments[0]); return s !== null && !s.hidden && location.pathname === "/korbo26/profil" && document.querySelector(arguments[1]) === null;', [$profil, $field]);

        self::script('history.back();');
        self::waitFor('const s = document.querySelector(\'[data-screen="/korbo26/"]\'); return s !== null && !s.hidden && location.pathname === "/korbo26/";');
        self::script('history.back();');
        self::waitFor('const s = document.querySelector(arguments[0]); return s !== null && !s.hidden && location.pathname === "/korbo26/profil" && location.search === "?program=1";', [$profil]);
        self::waitFor('const f = document.querySelector(arguments[0]); return f !== null && f.value === "1";', [$field]);
        self::assertSame(1, self::script('return window.__noReload;'), 'Back loaded a document');
    }

    /**
     * The start and the approval each replace their entry: Back from the landing goes to
     * the screen before Profil, never to a Profil still showing a code.
     */
    public function testTheApprovalReplacesTheWaitingProfil(): void
    {
        // logged out, whatever ran before
        self::visit('/korbo26/');
        self::$browser->manage()->deleteAllCookies();
        self::visit('/korbo26/');
        self::waitFor('return document.readyState === "complete" && document.querySelector(".tab-avatar") === null;');

        self::tap('.tabbar a[href="/korbo26/profil"]');
        $start = '[data-screen="/korbo26/profil"] form[action="/korbo26/profil/propojit"] button.profile-login-code';
        self::waitFor('const s = document.querySelector(\'[data-screen="/korbo26/profil"]\'); return s !== null && !s.hidden && document.querySelector(arguments[0]) !== null;', [$start]);
        self::assertSame('/korbo26/profil', self::script('return location.pathname;'));
        $n = self::script('return history.length;');

        self::tap($start);
        self::waitFor('return document.readyState === "complete" && location.pathname === "/korbo26/programy/moje";', [], 20);
        self::assertSame($n, self::script('return history.length;'), 'the start or the approval added a history entry');

        self::script('history.back();');
        self::waitFor('return location.pathname === "/korbo26/" && document.readyState === "complete";');
        self::waitFor('const s = document.querySelector(\'[data-screen="/korbo26/"]\'); return s !== null && !s.hidden;');
        self::assertNull(self::script('return document.querySelector("[data-pairing-poll]");'), 'Back showed a Profil with a code');
    }

    /** An invented login token; the local source takes it for the fixture participant. */
    private const string LOGIN_ADDRESS = '/obrok27/prihlaseni?kod=ab12ab12ab12ab12ab12ab12ab12ab12ab12ab12ab12ab12ab12ab12ab12ab12';

    private const string CONFIRM = 'form[action="/obrok27/prihlaseni"] button[type="submit"]';

    /** Logged out in obrok27, its worker installed and its Profil stored logged out. */
    private static function loggedOutObrok27(): string
    {
        self::resetStubState('obrok27');
        self::visit('/obrok27/');
        self::$browser->manage()->deleteAllCookies();
        self::visit('/obrok27/');

        return self::waitForPrecache('obrok27');
    }

    /** Whether any cache of the browser has the login address, its page or its token. */
    private static function loginAddressIsCached(): bool
    {
        return (bool) self::asyncScript(<<<'JS'
            const done = arguments[arguments.length - 1];
            caches.keys()
                .then(keys => Promise.all(keys.map(key => caches.open(key).then(cache => cache.keys().then(requests => Promise.all(requests.map(request =>
                    cache.match(request).then(response => response.clone().text()).then(text => request.url.includes('prihlaseni') || text.includes('name="kod"') || text.includes('ab12ab12'))
                )))))))
                .then(found => done(found.flat().includes(true)), error => done('error: ' + error));
            JS);
    }

    /**
     * An address from KissJ, with the worker in control: the page is no screen, one tap logs
     * in and lands on Výběr in place of its history entry, and the stored Profil of the
     * logged-out reader is gone. Back never meets the address again.
     */
    public function testALoginAddressLogsInAndTheStoredProfilFollows(): void
    {
        self::loggedOutObrok27();

        self::visit(self::LOGIN_ADDRESS);
        self::waitFor('return document.readyState === "complete" && document.querySelector(arguments[0]) !== null;', [self::CONFIRM]);
        self::assertTrue(self::script('return navigator.serviceWorker.controller !== null;'), 'the worker controls the page');
        self::assertTrue(self::script('return history.state === null;'), 'the loader wrote no entry for it');
        self::assertFalse(self::loginAddressIsCached(), 'the page was stored');
        $n = self::script('return history.length;');

        self::tap(self::CONFIRM);
        self::waitFor('return document.readyState === "complete" && location.pathname === "/obrok27/programy/vyber";', [], 20);
        self::assertTrue(self::script('const t = document.querySelector("[data-toast]"); return t !== null && t.textContent.includes("Jsi přihlášen");'), 'the login toast is on the landing');

        self::assertSame('1', self::script('return document.querySelector("meta[name=push-identity]").content;'));
        self::tap('.tabbar a[href="/obrok27/profil"]');
        self::waitFor('const s = document.querySelector(\'[data-screen="/obrok27/profil"]\'); return s !== null && !s.hidden && s.querySelector(".profile-who") !== null;');
        self::assertFalse(self::loginAddressIsCached(), 'the address was stored');

        // the landing took the address's entry, with Domů put under it by the loader (+1), and Profil's own (+1)
        self::assertSame($n + 2, self::script('return history.length;'));
        self::script('history.back();');
        self::waitFor('return location.pathname === "/obrok27/programy/vyber";');
        self::script('history.back();');
        self::waitFor('return location.pathname === "/obrok27/" && document.readyState === "complete";');
        self::script('history.back();');
        self::waitFor('return location.pathname === "/obrok27/" && document.readyState === "complete";');
    }

    /** Two taps are one exchange: the button is disabled with the first, whose answer is held back here. */
    public function testADoubleTapSendsOneConfirm(): void
    {
        self::loggedOutObrok27();
        self::visit(self::LOGIN_ADDRESS);
        self::waitFor('return document.readyState === "complete";');
        self::script(<<<'JS'
            window.__posts = 0;
            window.fetch = () => {
                window.__posts += 1;
                return new Promise(() => {});
            };
            JS);

        self::script('const b = document.querySelector(arguments[0]); b.click(); b.click();', [self::CONFIRM]);

        self::assertSame([1, true], self::script('return [window.__posts, document.querySelector(arguments[0]).disabled];', [self::CONFIRM]));
    }

    /** An answer the script cannot read is not a reason to send the token again: Profil shows how it stands. */
    public function testAnUnreadableAnswerDoesNotSendTheTokenAgain(): void
    {
        self::loggedOutObrok27();
        self::visit(self::LOGIN_ADDRESS);
        self::waitFor('return document.readyState === "complete";');
        self::script('window.fetch = () => Promise.resolve(new Response("Bad gateway", {status: 502}));');

        self::tap(self::CONFIRM);

        self::waitFor('return document.readyState === "complete" && location.pathname === "/obrok27/profil";');
        self::assertSame('', self::script('return document.querySelector("meta[name=push-identity]").content;'), 'the form was sent again and logged in');
        self::waitFor('const t = document.querySelector("[data-toast] strong"); return t !== null && t.textContent === "Přihlášení se teď nedaří, zkus to prosím později.";');
        self::assertSame('', self::script('return location.hash;'), 'a reload would say it again');
    }

    /** The login was made and only its answer was lost: the landing's own toast is right, and no line contradicts it. */
    public function testALostAnswerToALoginThatWorkedSaysNoFailure(): void
    {
        self::loggedOutObrok27();
        self::visit(self::LOGIN_ADDRESS);
        self::waitFor('return document.readyState === "complete";');
        self::script(<<<'JS'
            const send = window.fetch.bind(window);
            window.fetch = (...request) => send(...request).then(() => new Response('Bad gateway', {status: 502}));
            JS);

        self::tap(self::CONFIRM);

        self::waitFor('return document.readyState === "complete" && location.pathname === "/obrok27/profil" && location.hash === "";');
        self::assertSame('1', self::script('return document.querySelector("meta[name=push-identity]").content;'));
        self::assertSame(['Jsi přihlášen'], self::script('return Array.from(document.querySelectorAll("[data-toast] strong")).map(t => t.textContent);'));
    }

    /** A phone that knows it is offline: the page stays with its unused token, and the same tap works once the signal is back. */
    public function testATapOnTheLoginPageOfflineKeepsThePage(): void
    {
        self::loggedOutObrok27();
        self::visit(self::LOGIN_ADDRESS);
        self::waitFor('return document.readyState === "complete" && navigator.serviceWorker.controller !== null;');
        self::script('window.__same = 1;');
        self::networkOffline(true);
        try {
            self::waitFor('return navigator.onLine === false;');
            self::tap(self::CONFIRM);
            self::waitFor('const t = document.querySelector("[data-toast]"); return t !== null && t.textContent.includes("Akci není možné provést, protože jsi offline.");');
            self::assertSame(['/obrok27/prihlaseni', 1, false, null], self::script('const b = document.querySelector(arguments[0]); return [location.pathname, window.__same, b.disabled, b.getAttribute("aria-busy")];', [self::CONFIRM]));
        } finally {
            self::networkOffline(false);
        }

        self::waitFor('return navigator.onLine === true;');
        self::tap(self::CONFIRM);
        self::waitFor('return document.readyState === "complete" && location.pathname === "/obrok27/programy/vyber";', [], 20);
        self::assertSame('1', self::script('return document.querySelector("meta[name=push-identity]").content;'));
    }

    /** Out by a tab is a full load, and so is Back to the page, whose token is still unused. */
    public function testTheLoginPageIsLeftAndReachedByFullLoads(): void
    {
        self::loggedOutObrok27();
        self::visit(self::LOGIN_ADDRESS);
        self::waitFor('return document.readyState === "complete";');
        self::script('window.__same = 1;');

        self::tap('.tabbar a[href="/obrok27/nastenka"]');
        self::waitFor('return document.readyState === "complete" && location.pathname === "/obrok27/nastenka";');
        self::assertNull(self::script('return window.__same === undefined ? null : 1;'), 'the tab swapped the screen in place');
        self::assertNull(self::script('return document.querySelector(\'[data-screen="/obrok27/prihlaseni"]\');'));
        self::assertFalse(self::script('return document.referrer.includes("kod=");'));

        // without a Referer the tab's page counts as opened from outside: Domů is under it
        self::script('history.back();');
        self::waitFor('return location.pathname === "/obrok27/";');
        self::script('history.back();');
        self::waitFor('return document.readyState === "complete" && location.pathname === "/obrok27/prihlaseni" && document.querySelector(arguments[0]) !== null;', [self::CONFIRM]);
        self::assertFalse(self::loginAddressIsCached());
    }

    /** No signal: the address opens as the browser's own error, never as a stored page. */
    public function testTheLoginAddressIsNeverAnsweredFromTheCache(): void
    {
        self::loggedOutObrok27();
        self::visit(self::LOGIN_ADDRESS);
        self::waitFor('return document.readyState === "complete";');
        self::stopServer();
        try {
            try {
                self::visit(self::LOGIN_ADDRESS);
            } catch (\Facebook\WebDriver\Exception\WebDriverException) {
                // Chrome reports its own error page
            }
            $page = self::$browser->getPageSource();
            self::assertFalse(str_contains($page, 'name="kod"'), 'a stored copy of the page');
            self::assertFalse(str_contains($page, 'class="offline"'), 'the offline page');
        } finally {
            self::startServer();
        }
    }

    /** A tap whose request may have left, with no answer, goes to Domů with the offline toast, as the page sends no Referer to go back to. */
    public function testATapOnTheLoginPageWithoutSignalSaysSo(): void
    {
        self::loggedOutObrok27();
        self::visit(self::LOGIN_ADDRESS);
        self::waitFor('return document.readyState === "complete";');
        self::stopServer();
        try {
            self::tap(self::CONFIRM);
            self::waitFor('const t = document.querySelector("[data-toast]"); return t !== null && t.textContent.includes("Akci není možné provést, protože jsi offline.");');
            self::assertSame('/obrok27/', self::script('return location.pathname + location.search + location.hash;'));
        } finally {
            self::startServer();
        }
    }

    /** On a small phone, in both modes, logged out and over a login: nothing overflows, the button is whole above the tab bar. */
    public function testTheLoginPageFitsASmallPhone(): void
    {
        self::loggedOutObrok27();
        try {
            foreach (['', '1'] as $identity) {
                if ($identity !== '') {
                    self::tap(self::CONFIRM);
                    self::waitFor('return document.readyState === "complete" && location.pathname === "/obrok27/programy/vyber";', [], 20);
                }
                foreach ([[320, 'light'], [320, 'dark'], [390, 'light'], [390, 'dark']] as [$width, $mode]) {
                    self::overrideViewport($width, 700);
                    self::script('localStorage.setItem("obrokColorMode", arguments[0]);', [$mode]);
                    self::visit(self::LOGIN_ADDRESS);
                    self::waitFor('return document.readyState === "complete";');
                    $at = $width . ' ' . $mode . ' ' . $identity;
                    $seen = self::script(<<<'JS'
                        const button = document.querySelector(arguments[0]);
                        const box = button.getBoundingClientRect();
                        const notice = document.querySelector('.login-box .notice');
                        return {
                            identity: document.querySelector('meta[name=push-identity]').content,
                            mode: document.documentElement.dataset.mode,
                            overflow: document.documentElement.scrollWidth - window.innerWidth,
                            height: box.height,
                            whole: box.left >= 0 && box.right <= window.innerWidth && box.bottom <= document.querySelector('.tabbar').getBoundingClientRect().top,
                            notice: notice !== null && notice.getClientRects().length > 0,
                        };
                        JS, [self::CONFIRM]);
                    self::assertSame([$identity, $mode, $identity !== ''], [$seen['identity'], $seen['mode'], $seen['notice']], $at);
                    self::assertLessThanOrEqual(0, $seen['overflow'], $at);
                    self::assertGreaterThanOrEqual(44, $seen['height'], $at);
                    self::assertTrue($seen['whole'], $at);
                }
            }
        } finally {
            self::script('localStorage.removeItem("obrokColorMode");');
            self::overrideViewport(self::VIEWPORT_WIDTH, self::VIEWPORT_HEIGHT);
        }
    }

    /**
     * The way over KissJ is the browser's own navigation, in this tab: no script takes the
     * click. The click is stopped last of all, on the window, so the test asks nothing of KissJ.
     */
    public function testTheKissjLinkIsLeftToTheBrowser(): void
    {
        self::visit('/korbo26/');
        self::$browser->manage()->deleteAllCookies();
        self::visit('/korbo26/profil');
        self::waitFor('return document.readyState === "complete";');
        self::script(<<<'JS'
            window.__click = null;
            window.addEventListener('click', event => {
                const link = event.target.closest('a');
                window.__click = [event.defaultPrevented, link.href, link.target];
                event.preventDefault();
            });
            JS);

        self::tap('[data-screen="/korbo26/profil"] .profile-login-kissj');

        self::assertSame([false, 'https://kissj.net/v2/event/korbo26#devicePairing', ''], self::script('return window.__click;'));
    }

    /** The logout asks first: the first tap turns the button into the question, the second logs out. */
    public function testTheLogoutTakesASecondTap(): void
    {
        self::pair();
        self::visit('/korbo26/profil');
        self::waitFor('return document.readyState === "complete";');
        $button = '[data-screen="/korbo26/profil"] .profile-logout button';
        self::assertSame('Odhlásit se z aplikace', self::script('return document.querySelector(arguments[0]).textContent.trim();', [$button]));

        self::tap($button);
        self::assertSame('Opravdu odhlásit?', self::script('return document.querySelector(arguments[0]).textContent.trim();', [$button]));
        self::assertNotNull(self::script('return document.querySelector(".tab-avatar");'), 'the first tap logged out');

        self::tap($button);
        self::waitFor('return document.readyState === "complete" && document.querySelector(".tab-avatar") === null && document.body.textContent.includes("Nejsi přihlášen");');
        self::waitFor('const t = document.querySelector("[data-toast]"); return t !== null && t.textContent.includes("Odhlášeno") && t.textContent.includes("Obsah teď můžeš jen prohlížet");');
    }
}
