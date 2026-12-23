<?php

declare(strict_types=1);

namespace Tests\Browser;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * The device card (www/js/shell/install.js) and its first step: one paragraph per platform,
 * the step left out where nothing applies, its done line in an installed app, the card gone
 * once both steps are finished, and an accepted offer that goes on to the notifications.
 * Step two alone is PushToggleTest's. Headless Chrome offers the install at a moment of its own
 * choosing, so noInstallOffers() stops its trusted offer and only the synthetic offers below
 * reach the page. Each step runs in one synchronous script.
 */
#[Group('browser')]
final class InstallTest extends BrowserTestCase
{
    /**
     * Pretends a user agent (null: keep the page's) and an installed app, redraws the visible
     * screen and says whether its first step shows, and which paragraphs, whether its done
     * line does, and whether the card around them is displayed.
     */
    private const string DRAWN = <<<'JS'
        const [ua, installed] = arguments;
        if (ua !== null) { Object.defineProperty(navigator, 'userAgent', {get: () => ua, configurable: true}); }
        if (installed) { Object.defineProperty(navigator, 'standalone', {get: () => true, configurable: true}); }
        const screen = document.querySelector('.screen:not([hidden])');
        screen.dispatchEvent(new CustomEvent('screen:shown', {bubbles: true}));
        const card = screen.querySelector('[data-device-card]');
        const on = selector => !card.querySelector(selector).hidden;
        return [!card.hidden, on('[data-install-step]'), on('[data-install-done]'), Array.from(card.querySelectorAll('[data-install]')).filter(p => !p.hidden).map(p => p.dataset.install)];
        JS;

    /** What DRAWN answers for a browser tab with nothing to install: the card is there for step two. */
    private const array NO_STEP = [true, false, false, []];

    /**
     * A synthetic offer whose prompt counts its showings and whose dialog window.answerOffer()
     * closes with the given outcome; says whether the page kept it (default prevented).
     */
    private const string OFFER = <<<'JS'
        const [outcome] = arguments;
        window.prompted = 0;
        const offer = new Event('beforeinstallprompt', {cancelable: true});
        let answer;
        offer.userChoice = new Promise(resolve => { answer = resolve; });
        offer.prompt = () => { window.prompted++; return Promise.resolve(); };
        window.answerOffer = () => answer({outcome, platform: 'web'});
        window.dispatchEvent(offer);
        return offer.defaultPrevented;
        JS;

    private const string IPHONE_SAFARI = 'Mozilla/5.0 (iPhone; CPU iPhone OS 17_0 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.0 Mobile/15E148 Safari/604.1';
    private const string ANDROID_FIREFOX = 'Mozilla/5.0 (Android 14; Mobile; rv:121.0) Gecko/121.0 Firefox/121.0';
    private const string DESKTOP = 'Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0.0.0 Safari/537.36';

    protected function setUp(): void
    {
        parent::setUp();
        self::noInstallOffers();
    }

    /** @return array<string, array{string, string|null}> UA => the paragraph shown (null: the step is left out) */
    public static function platforms(): array
    {
        return [
            'iPhone Safari' => [self::IPHONE_SAFARI, 'ios'],
            'iPhone Chrome' => ['Mozilla/5.0 (iPhone; CPU iPhone OS 17_0 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) CriOS/120.0.6099.119 Mobile/15E148 Safari/604.1', 'ios'],
            'Android Firefox' => [self::ANDROID_FIREFOX, 'android'],
            'Instagram on Android' => ['Mozilla/5.0 (Linux; Android 14; Pixel 8 Build/UQ1A.240205.004; wv) AppleWebKit/537.36 (KHTML, like Gecko) Version/4.0 Chrome/120.0.6099.230 Mobile Safari/537.36 Instagram 312.0.0.0.0 Android', 'inApp'],
            'Facebook on iPhone' => ['Mozilla/5.0 (iPhone; CPU iPhone OS 17_0 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Mobile/15E148 [FBAN/FBIOS;FBAV/450.0.0.38.108;FBBV/565075686]', 'inApp'],
            'a computer' => [self::DESKTOP, null],
        ];
    }

    #[DataProvider('platforms')]
    public function testEachPlatformGetsItsParagraph(string $ua, ?string $paragraph): void
    {
        $expected = $paragraph === null ? self::NO_STEP : [true, true, false, [$paragraph]];
        foreach (['/korbo26/', '/korbo26/profil'] as $path) {
            self::visit($path);
            self::waitFor('return document.readyState === "complete";');

            self::assertSame($expected, self::script(self::DRAWN, [$ua, false]), $path);
        }
    }

    public function testAnOfferShowsTheButtonAndADeclinedOneLeavesTheStepOut(): void
    {
        self::visit('/korbo26/profil');
        self::waitFor('return document.readyState === "complete";');

        self::assertSame(self::NO_STEP, self::script(self::DRAWN, [self::DESKTOP, false]));
        // the offer is kept, not shown at once
        self::assertTrue(self::script(self::OFFER, ['dismissed']));
        self::assertSame([true, true, false, ['offer']], self::script(self::DRAWN, [null, false]));
        self::assertSame(0, self::script('return window.prompted;'));

        // the tap shows the kept offer once, and the step stays under its dialog
        self::script(<<<'JS'
            document.querySelector('.screen:not([hidden]) .install-btn').click();
            document.querySelector('.screen:not([hidden]) .install-btn').click();
            JS);
        self::assertSame([true, true, false, ['offer']], self::script(self::DRAWN, [null, false]));
        self::assertSame(1, self::script('return window.prompted;'));

        // declined: nothing is installed and nothing more is asked
        self::fakePermission('granted');
        self::script('window.answerOffer();');
        self::waitFor('return document.querySelector(".screen:not([hidden]) [data-install-step]").hidden;');
        self::assertSame(self::NO_STEP, self::script(self::DRAWN, [null, false]));
        self::assertSame(0, self::script('return window.__asked;'));

        $manifest = self::asyncScript(<<<'JS'
            const done = arguments[arguments.length - 1];
            fetch(document.querySelector('link[rel=manifest]').href).then(response => response.json()).then(done, error => done({error: String(error)}));
            JS);
        self::assertContains('maskable', array_column($manifest['icons'] ?? [], 'purpose'));
    }

    public function testALateOfferReplacesTheAndroidParagraph(): void
    {
        self::visit('/korbo26/');
        self::waitFor('return document.readyState === "complete";');

        self::assertSame([true, true, false, ['android']], self::script(self::DRAWN, [self::ANDROID_FIREFOX, false]));
        self::assertTrue(self::script(self::OFFER, ['dismissed']));
        self::assertSame([true, true, false, ['offer']], self::script(self::DRAWN, [null, false]));
    }

    /** The browser's own menu installed it: the step is finished in this very tab, and nothing is asked without a tap. */
    public function testAppInstalledFinishesTheStep(): void
    {
        self::visit('/korbo26/');
        self::waitFor('return document.readyState === "complete";');
        self::fakePermission('granted');

        self::assertTrue(self::script(self::OFFER, ['dismissed']));
        self::assertSame([true, true, false, ['offer']], self::script(self::DRAWN, [null, false]));
        self::script("window.dispatchEvent(new Event('appinstalled'));");
        self::assertSame([true, false, true, []], self::script(self::DRAWN, [null, false]));
        self::assertSame(0, self::script('return window.__asked;'));
    }

    /** `Na ploše už ji máš.` in an installed app, whatever the platform and even with an offer kept; `Notifikace máš zapnuté.` once subscribed. */
    public function testAFinishedStepShowsItsLine(): void
    {
        foreach (['/korbo26/', '/korbo26/profil'] as $path) {
            self::visit($path);
            self::waitFor('return document.readyState === "complete";');

            self::assertTrue(self::script(self::OFFER, ['dismissed']), $path);
            self::assertSame([true, false, true, []], self::script(self::DRAWN, [self::DESKTOP, true]), $path);
            self::assertSame(['Na ploše už ji máš.'], self::shownLines(), $path);
            self::assertTrue(self::script('return !document.querySelector(".screen:not([hidden]) [data-push-step]").hidden;'), $path . ': step two is still open');
        }

        // a browser tab, subscribed: step one is open and the other one a line
        self::visit('/korbo26/profil');
        self::subscribed();
        self::waitFor('return !document.querySelector(".screen:not([hidden]) [data-push-on]").hidden;');
        self::assertSame([true, true, false, ['android']], self::script(self::DRAWN, [self::ANDROID_FIREFOX, false]));
        self::assertSame(['Notifikace máš zapnuté.'], self::shownLines());
        self::assertTrue(self::script('return document.querySelector(".screen:not([hidden]) [data-push-step]").hidden;'));
    }

    /** Both steps finished: no card on either screen, and it is not shown for a moment while the browser is being asked. */
    public function testAnInstalledSubscribedAppHasNoCard(): void
    {
        foreach (['/korbo26/', '/korbo26/profil'] as $path) {
            self::visit($path);
            self::waitFor('return document.readyState === "complete";');
            self::script(self::DRAWN, [null, true]);
            self::subscribed(<<<'JS'
                window.__shown = 0;
                const card = document.querySelector('.screen:not([hidden]) [data-device-card]');
                card.hidden = true;
                new MutationObserver(() => { if (!card.hidden) { window.__shown++; } }).observe(card, {attributes: true, attributeFilter: ['hidden']});
                JS);
            self::waitFor('return !document.querySelector(".screen:not([hidden]) [data-push-on]").hidden;');

            self::assertFalse(self::script(self::DRAWN, [null, true])[0], $path);
            self::assertSame(0, self::script('return window.__shown;'), $path);

            // nor does a refresh bring it back
            self::script(<<<'JS'
                const section = document.querySelector('.screen:not([hidden])');
                section.dispatchEvent(new CustomEvent('screen:morphed', {bubbles: true}));
                JS);
            self::assertFalse(self::script(self::DRAWN, [null, true])[0], $path . ' after a morph');
        }
    }

    /** An accepted offer is the first half of one tap: the step is done and the subscribe flow starts, without a second tap. */
    public function testATakenInstallOfferGoesOnToTheNotifications(): void
    {
        self::visit('/korbo26/');
        self::waitFor('return document.readyState === "complete";');
        // the reader closes the question: nothing is forbidden, so no line says so
        self::fakePermission('default');
        self::assertTrue(self::script(self::OFFER, ['accepted']));
        self::script(self::DRAWN, [self::DESKTOP, false]);

        self::script('document.querySelector(".screen:not([hidden]) .install-btn").click();');
        self::assertSame(0, self::script('return window.__asked;'), 'not before the install is answered');
        self::script('window.answerOffer();');

        self::waitFor('return window.__asked === 1;');
        self::waitFor('return !document.querySelector(".screen:not([hidden]) [data-push-toggle]").disabled;');
        self::assertSame([true, false, true, []], self::script(self::DRAWN, [null, false]));
        self::assertTrue(self::script('const s = document.querySelector(".screen:not([hidden]) [data-push-step]"); return !s.hidden && !s.querySelector(".push-enable").hidden && s.querySelector(".push-status").hidden;'), 'step two stays with its button');

        // refused for good: the step says how to allow it again
        self::fakePermission('denied');
        self::script('document.dispatchEvent(new CustomEvent("install:accepted"));');
        self::waitFor('const s = document.querySelector(".screen:not([hidden]) .push-status"); return !s.hidden && s.textContent.startsWith("Notifikace máš v prohlížeči zakázané.");');
    }

    /** The focused button goes with the finished step: the focus lands on the card, and the live region says the done line. */
    public function testAnAcceptedOfferKeepsTheFocusAndIsAnnounced(): void
    {
        self::visit('/korbo26/');
        self::waitFor('return document.readyState === "complete";');
        self::fakePermission('default');
        self::assertTrue(self::script(self::OFFER, ['accepted']));
        self::script(self::DRAWN, [self::DESKTOP, false]);
        self::script('const b = document.querySelector(".screen:not([hidden]) .install-btn"); b.focus(); b.click();');
        self::script('window.answerOffer();');

        self::waitFor('return document.querySelector("[data-screen-live]").textContent === "Na ploše už ji máš.";');
        self::waitFor('return window.__asked === 1 && !document.querySelector(".screen:not([hidden]) [data-push-toggle]").disabled;');
        self::assertTrue(self::script('return document.activeElement === document.querySelector(".screen:not([hidden]) [data-device-card]");'));
    }

    /** The question answers $permission and counts how often it was asked (window.__asked). */
    private static function fakePermission(string $permission): void
    {
        self::script('window.__asked = 0; const [p] = arguments; Notification.requestPermission = () => { window.__asked++; return Promise.resolve(p); };', [$permission]);
    }

    /** Restarts www/js/push/ in a browser that holds a subscription; $before runs right before the restart. */
    private static function subscribed(string $before = ''): void
    {
        self::waitFor('return document.readyState === "complete";');
        self::asyncScript(<<<'JS'
            const done = arguments[arguments.length - 1];
            Object.defineProperty(Notification, 'permission', {get: () => 'granted', configurable: true});
            PushManager.prototype.getSubscription = () => Promise.resolve({endpoint: 'https://push.example/1'});
            localStorage.setItem('pushIdentity:/korbo26/', document.querySelector('meta[name="push-identity"]').content);
            navigator.serviceWorker.ready.then(() => {
            JS . $before . <<<'JS'

                document.dispatchEvent(new Event('DOMContentLoaded'));
                done(true);
            });
            JS);
    }

    /** @return list<string> the done lines on show on the visible screen */
    private static function shownLines(): array
    {
        return self::script('return Array.from(document.querySelectorAll(".screen:not([hidden]) .device-done")).filter(p => p.getClientRects().length > 0).map(p => p.textContent);');
    }
}
