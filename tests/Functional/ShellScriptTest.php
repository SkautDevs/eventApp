<?php

declare(strict_types=1);

namespace Tests\Functional;

use Tests\CoreStylesheet;

/**
 * The installed-app concerns: www/js/shell/ (the worker, the banner, the toast, the
 * confirmations, the loading bar, the install), www/js/ui/reltime.js, Domů's draws
 * (www/js/home/), and the map-offline note (www/js/map/offline.js). What a test
 * can hold here is its contract; the behaviour is proved in a browser (tests/Browser), and
 * the logic that can run on its own in tests/js.
 */
final class ShellScriptTest extends AppTestCase
{
    /** A script under www/js, by its path there. */
    private static function js(string $path): string
    {
        return (string) file_get_contents(dirname(__DIR__, 2) . '/www/js/' . $path);
    }

    /** Domů's draws: every script under www/js/home, one after the other. */
    private static function home(): string
    {
        return self::js('home/index.js') . self::js('home/nextup.js') . self::js('home/countdown.js');
    }

    /** events.js is the one file that spells an event name. */
    private static function assertEventName(string $name): void
    {
        self::assertStringContainsString("= '" . $name . "';", self::js('events.js'), $name);
    }

    public function testTheShellRegistersTheWorkerOnEveryPage(): void
    {
        $html = (string) $this->request($this->createApp(), 'GET', '/informace')->getBody();

        self::assertMatchesRegularExpression('~<script type="module" src="/js/[0-9a-f]{8}/shell/index\.js"></script>~', $html);
        self::assertStringContainsString("navigator.serviceWorker.register('sw.js', {scope: meta('event-base')})", self::js('shell/worker.js'));
    }

    private static function stylesheet(): string
    {
        return CoreStylesheet::read();
    }

    public function testAMapThatCannotLoadOfflineSaysSo(): void
    {
        $offline = self::js('map/offline.js');
        self::assertStringContainsString("document.querySelectorAll('[data-map-offline]')", $offline);
        self::assertStringContainsString("window.addEventListener('online', drawMap);", $offline);
        // one capture-phase listener marks a map loaded, whichever screen it arrives on
        self::assertStringContainsString("document.addEventListener('load', markLoaded, true);", $offline);
        self::assertStringContainsString("iframe.matches('[data-map] iframe')", $offline);
        self::assertStringNotContainsString('mapWatched', $offline);
        // a loaded map offline needs no note
        self::assertStringContainsString("note.hidden = !(map && map.hasAttribute('data-map') && map.hidden);", $offline);
        // the note may carry the plan's button (www/js/map/views.js handles it), so
        // map/offline.js only ever shows or hides it and never rewrites what it says
        self::assertStringNotContainsString('note.textContent', $offline);
        self::assertStringNotContainsString('note.innerHTML', $offline);
        // the shell no longer holds it: the legacy script is gone
        self::assertFileDoesNotExist(dirname(__DIR__, 2) . '/www/js/shell.js');
    }

    /**
     * The device card is rendered hidden on Domů and Profil, step one's four paragraphs too:
     * www/js/shell/install.js unhides the card and at most one of them, by the case it
     * finds (tests/js/install.test.js, InstallTest).
     */
    public function testTheHomepageAndTheProfileOfferAHiddenInstall(): void
    {
        foreach (['/', '/profil'] as $path) {
            $html = (string) $this->request($this->createApp(), 'GET', $path)->getBody();

            foreach ([
                '<section class="device-card" aria-label="Nastav si aplikaci" data-device-card data-key="device-card" data-morph-keep="hidden" hidden>',
                '<p class="install" data-install="offer" data-morph-keep="hidden" hidden><button type="button" class="btn install-btn">Uložit jako aplikaci</button></p>',
                '<p class="install" data-install="inApp" data-morph-keep="hidden" hidden>Tady aplikaci uložit nejde. Otevři stránku v prohlížeči: v menu ⋮ nebo ⋯ zvol Otevřít v prohlížeči.</p>',
                '<p class="install" data-install="ios" data-morph-keep="hidden" hidden>Klepni na Sdílet a pak na Přidat na plochu. Pokud tu volbu nevidíš, otevři stránku v Safari.</p>',
                '<p class="install" data-install="android" data-morph-keep="hidden" hidden>V menu prohlížeče ⋮ zvol Přidat na plochu nebo Instalovat aplikaci. Pokud tu volbu nevidíš, otevři stránku v Chromu.</p>',
                'data-push-toggle>Zapnout notifikace</button>',
            ] as $needle) {
                self::assertStringContainsString($needle, $html, $path);
            }
            self::assertStringNotContainsString('data-install-ios', $html, $path);
            self::assertStringNotContainsString('<span class="notice">Aplikaci si přidáš', $html, $path);
        }
    }

    /** One case draws the card and its paragraphs: the card shows when there is one, and only its paragraph. */
    public function testTheCardAndItsParagraphsAreDrawnByOneCase(): void
    {
        $js = self::js('shell/install.js');

        // the cases themselves are tests/js/install.test.js's, the drawing InstallTest's
        foreach ([
            "document.querySelectorAll('[data-device-card]')",
            "querySelectorAll('[data-install]')",
            'export function installCase(',
            '/FBAN|FBAV|FB_IAB|Instagram|Messenger|Line\\/|LinkedInApp/',
        ] as $needle) {
            self::assertStringContainsString($needle, $js);
        }
    }

    /**
     * The home screen's next programmes and countdown, drawn from the device clock. The
     * leads, which cards show, the day count and its unit are tests/js/home.test.js's.
     */
    public function testTheHomeScreenIsDrawnFromTheDeviceClock(): void
    {
        $js = self::home();

        // the server writes data-until as "do HH:MM", so the running lead reads "Právě · do HH:MM"
        foreach (["'Právě · ' + card.until", "'Za '", 'data-countdown', 'data-next-lead', "['den', 'dny', 'dní']"] as $needle) {
            self::assertStringContainsString($needle, $js);
        }
        // up to three cards: the running one and the next two
        self::assertStringContainsString('export const NEXT_SHOWN = 3;', self::js('home/nextup.js'));
        // the countdown counts Prague days, whatever zone the phone is in: on the clock's calendar
        self::assertStringContainsString("import {pragueDay, pragueParts} from '../ui/clock.js';", self::js('home/countdown.js'));
        self::assertStringContainsString("timeZone: 'Europe/Prague'", self::js('ui/clock.js'));
        // drawn on the clock's redraws (DOMContentLoaded, pg:tick, …), next-up, countdown, date
        $index = self::js('home/index.js');
        $nextUp = strpos($index, 'onClockRedraw(drawNextUp);');
        $countdown = strpos($index, 'onClockRedraw(drawCountdown);');
        $date = strpos($index, 'onClockRedraw(drawHomeDate);');
        self::assertNotFalse($nextUp);
        self::assertGreaterThan($nextUp, $countdown);
        self::assertGreaterThan($countdown, $date);
        $clock = self::js('ui/clock.js');
        self::assertStringContainsString("document.addEventListener('DOMContentLoaded', redraw);", $clock);
        self::assertStringContainsString('onTick(redraw);', $clock);
        self::assertEventName('pg:tick');
    }

    public function testAnInstalledAppIsRecognised(): void
    {
        // standalone() itself is tests/js/install.test.js's: iOS's own flag, then the display mode
        self::assertStringContainsString('nav.standalone === true', self::js('shell/install.js'));
    }

    /** The network banner's two sentences, and the offline toast's (spec: Network banner, Toasts). */
    public function testTheBannerAndToastWordingIsTheSpecs(): void
    {
        $js = self::js('shell/netstate.js') . self::js('shell/toast.js');

        foreach ([
            'Jsi offline. Data byla naposledy aktualizována v ',
            'Nepodařilo se načíst aktuální data. Zobrazuji stav z ',
            'Akci není možné provést, protože jsi offline.',
            'Zkus to znovu až najdeš místo se signálem.',
            'data-netstate',
            'data-toast',
            // never "(před 0 min)" (spec: Network banner)
            "'(právě teď)'",
            "'(před ' + minutes + ' min)'",
            "'(před ' + Math.floor(minutes / 60) + ' h)'",
            "'z ' + at.getDate() + '. ' + (at.getMonth() + 1) + '.'",
        ] as $needle) {
            self::assertStringContainsString($needle, $js);
        }
        // navigator.onLine is read at each draw: the Chrome tests replace it after load
        self::assertStringContainsString('navigator.onLine !== false', $js);
        self::assertStringContainsString("section.getAttribute('data-stale') === '1'", $js);
        // the per-screen line is gone for the banner
        self::assertStringNotContainsString('data-freshness', $js);
        self::assertStringNotContainsString('aktualizováno ', $js);
    }

    /** Carry-over: a deferred morph updates the attributes late, so the banner never remembers them. */
    public function testTheBannerIsReadFromTheVisibleScreenEveryTimeItIsDrawn(): void
    {
        $js = self::js('shell/netstate.js');

        self::assertSame(1, substr_count($js, "section.getAttribute('data-fetched-at')"));
        foreach (['onScreenShown(drawNetstate);', 'onScreenMorphed(drawNetstate);', 'onScreenFreshness(drawNetstate);', 'onTick(drawNetstate);'] as $trigger) {
            self::assertStringContainsString($trigger, $js);
        }
        foreach (['screen:shown', 'screen:morphed', 'screen:freshness', 'pg:tick'] as $name) {
            self::assertEventName($name);
        }
        self::assertStringContainsString("document.addEventListener('DOMContentLoaded', drawNetstate);", $js);
        self::assertStringContainsString("window.addEventListener('online', drawNetstate);", $js);
        self::assertStringContainsString("window.addEventListener('offline', drawNetstate);", $js);
        self::assertStringContainsString('setInterval(drawNetstate, 60000);', $js);
        self::assertStringContainsString("document.addEventListener('visibilitychange', () => {", $js);
        // its own triggers only: the clock's redraw as well would draw it twice
        self::assertStringNotContainsString('onClockRedraw', $js);
    }

    /**
     * The banner is bottom chrome: its height is published on the root, and the docked view
     * switcher, every screen's foot and the one-screenful heights make room for it. Its
     * ticking age is not what a screen reader hears: a live region of its own says the rest.
     */
    public function testTheBannerMakesRoomForItselfAndSpeaksWithoutItsAge(): void
    {
        $js = self::js('shell/netstate.js');
        $css = self::stylesheet();

        self::assertStringContainsString("root.style.setProperty('--netstate-height', height + 'px');", $js);
        self::assertStringContainsString("document.querySelector('[data-netstate-live]')", $js);
        // a box that changes by itself (a font, a rotation) is measured again
        self::assertStringContainsString('}).observe(banner);', $js);

        self::assertStringContainsString('--netstate-height: 0px;', $css);
        self::assertStringContainsString('- env(safe-area-inset-bottom, 0px) - var(--netstate-height));', $css, '--screen-height leaves it out');
        self::assertSame(1, preg_match('/^\.tabs-wrap \{([^}]*)\}/m', $css, $wrap));
        self::assertStringContainsString('bottom: calc(var(--tabbar-height) + env(safe-area-inset-bottom, 0px) + var(--netstate-height));', $wrap[1]);
        self::assertSame(1, preg_match('/^\.screen \{([^}]*)\}/m', $css, $screen));
        self::assertStringContainsString('var(--netstate-height)', $screen[1]);
        self::assertSame(1, preg_match('/^\.screen\[data-tab="programs"\] \{([^}]*)\}/m', $css, $programs));
        self::assertStringContainsString('var(--netstate-height)', $programs[1]);
    }

    /**
     * The server's relative times and Domů's date are redrawn from the device clock, with
     * NotificationList::relative()'s bands, on the home screen's triggers.
     */
    public function testRelativeTimesAndTheHomeDateAreRedrawnFromTheDeviceClock(): void
    {
        $reltime = self::js('ui/reltime.js');
        $home = self::home();

        // the bands themselves are tests/js/reltime.test.js's, case for case with NotificationListTest
        foreach (["document.querySelectorAll('[data-sent-at]')", "return 'právě teď';", "'před ' + Math.floor(seconds / 60) + ' min'", "'před ' + Math.floor(seconds / 3600) + ' h'", "'včera ' + time"] as $needle) {
            self::assertStringContainsString($needle, $reltime);
        }
        self::assertStringContainsString("document.querySelectorAll('[data-home-date]')", self::js('home/countdown.js'));
        // the date label itself (the Prague day across a UTC midnight) is tests/js/home.test.js's
        self::assertStringContainsString("hourCycle: 'h23'", self::js('ui/clock.js'));
        // the relative times are drawn on the clock's redraws, and only there
        self::assertStringContainsString('onClockRedraw(drawSentAt);', $reltime);
        self::assertStringNotContainsString('drawSentAt', $home);
    }

    /** The offline toast's two sentences are shell/toast.js's, said by a write that cannot leave and by the #offline landing. */
    public function testTheOfflineToastIsTheToastModules(): void
    {
        $js = self::js('shell/toast.js');

        self::assertStringContainsString('export function showOfflineToast() {', $js);
        self::assertStringContainsString("showToast('Akci není možné provést, protože jsi offline.', 'Zkus to znovu až najdeš místo se signálem.');", $js);
    }

    /** A write is sent by shell/write.js with the header the server answers with `{"next"}`. */
    public function testAWriteIsSentWithTheWriteHeader(): void
    {
        $js = self::js('shell/write.js');

        self::assertStringContainsString("'X-Write': '1'", $js);
        self::assertStringContainsString("closest('form[data-write]')", $js);
        // after the toast it uses, before the confirmations, whose first tap stops at click
        $index = self::js('shell/index.js');
        $toast = strpos($index, "import './toast.js';");
        $write = strpos($index, "import './write.js';");
        $confirm = strpos($index, "import './confirm.js';");
        self::assertNotFalse($toast);
        self::assertGreaterThan($toast, $write);
        self::assertGreaterThan($write, $confirm);
    }

    /** A toast is the shell's: one at a time, gone after 6 s or on its close button. */
    public function testTheToastIsShownOnceAndLeavesByItself(): void
    {
        $js = self::js('shell/toast.js');

        self::assertStringContainsString('export function showToast(title, line) {', $js);
        self::assertStringContainsString('const TOAST_MS = 6000;', $js);
        self::assertStringContainsString("closest('[data-toast-close]')", $js);
        // a toast leaving with the focus hands it to the visible screen, not to <body> — or,
        // with the programme sheet open, to the sheet's card, the one thing not inert
        self::assertStringContainsString('const focused = toast.contains(document.activeElement);', $js);
        self::assertStringContainsString("const dialog = section.querySelector('.sheet.is-open [role=\"dialog\"]');", $js);
        self::assertStringContainsString('(dialog || section).focus({preventScroll: true});', $js);
        // #offline is the worker's redirect after a write that never reached the server
        self::assertStringContainsString("location.hash === '#offline'", $js);
        self::assertStringContainsString('history.replaceState(history.state, \'\', location.pathname + location.search);', $js);
        // built from text, never from markup
        self::assertStringNotContainsString('innerHTML', $js);
    }

    /** The two-tap confirmation is the shell's, so Profil's logout and the sheet's unregister share it. */
    public function testTheTwoTapConfirmationIsTheShells(): void
    {
        $js = self::js('shell/confirm.js');

        self::assertStringContainsString("event.target.closest('[data-confirm]')", $js);
        self::assertStringContainsString("button.textContent = button.getAttribute('data-confirm');", $js);
        self::assertStringNotContainsString('data-confirm', self::js('profile/index.js') . self::js('profile/pairing.js') . self::js('profile/mode.js'));
        // a closed sheet withdraws the question its unregister button was asking
        self::assertStringContainsString('onSheetClosed(', $js);
        self::assertEventName('sheet:closed');
        self::assertStringContainsString('emitSheetClosed(parts.sheet);', self::js('programs/sheet.js'));
    }

    public function testTheInstallPromptWaitsForTheReader(): void
    {
        $js = self::js('shell/install.js');

        self::assertStringContainsString("window.addEventListener('beforeinstallprompt', event => {", $js);
        self::assertStringContainsString('event.preventDefault();', $js);
        self::assertStringContainsString('offer.prompt();', $js);
        self::assertStringContainsString("window.addEventListener('appinstalled', () => {", $js);
        self::assertStringContainsString("'(display-mode: standalone)'", $js);
    }

    public function testTheLoadingBarFollowsTheLoaderEvents(): void
    {
        $js = self::js('shell/progress.js');

        self::assertStringContainsString('onScreenLoading(() => {', $js);
        self::assertStringContainsString("root.setAttribute('data-loading', '');", $js);
        self::assertStringContainsString('onScreenLoaded(() => {', $js);
        self::assertStringContainsString("root.removeAttribute('data-loading');", $js);
        self::assertEventName('screen:loading');
        self::assertEventName('screen:loaded');
    }

    public function testTheLoadingBarIsDrawnInTheTabBarsInk(): void
    {
        self::assertSame(1, preg_match('/^\.progress \{([^}]*)\}/m', self::stylesheet(), $block));
        self::assertStringContainsString('background: var(--on-structure);', $block[1]);
        self::assertStringContainsString(':root[data-loading] .progress {', self::stylesheet());
    }

    /** The freshness line and its height plumbing are gone with it. */
    public function testTheStylesheetCarriesNoFreshnessLine(): void
    {
        $css = self::stylesheet();

        self::assertStringNotContainsString('.freshness', $css);
        self::assertStringNotContainsString('--freshness-', $css);
        self::assertSame(1, preg_match('/^\.pg \{([^}]*)\}/m', $css, $pg));
        self::assertStringContainsString('min-height: var(--screen-height);', $pg[1]);
    }

    /** The banner docks above the tab bar; the toast sits under the app bar. Both are bars: structure under its ink, with a hairline. */
    public function testTheBannerAndTheToastAreStructureWithAHairline(): void
    {
        $css = self::stylesheet();

        foreach (['.netstate', '.toast'] as $selector) {
            self::assertSame(1, preg_match('/^' . preg_quote($selector, '/') . ' \{([^}]*)\}/m', $css, $rule), $selector);
            self::assertStringContainsString('position: fixed;', $rule[1], $selector);
            self::assertStringContainsString('background-color: var(--structure);', $rule[1], $selector);
            self::assertStringContainsString('color: var(--on-structure);', $rule[1], $selector);
            self::assertStringContainsString('var(--edge-width) solid var(--edge)', $rule[1], $selector);
        }
        self::assertSame(1, preg_match('/^\.netstate \{([^}]*)\}/m', $css, $banner));
        self::assertStringContainsString('bottom: calc(var(--tabbar-height) + env(safe-area-inset-bottom, 0px));', $banner[1]);
        self::assertSame(1, preg_match('/^\.toast \{([^}]*)\}/m', $css, $toast));
        self::assertStringContainsString('top: calc(var(--appbar-height) + var(--appbar-inset) + 8px);', $toast[1]);
        self::assertSame(1, preg_match('/^\.toast-close \{([^}]*)\}/m', $css, $close));
        self::assertStringContainsString('width: 2.75rem;', $close[1]);
        self::assertStringContainsString('height: 2.75rem;', $close[1]);
    }
}
