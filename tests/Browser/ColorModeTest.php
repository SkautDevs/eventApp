<?php

declare(strict_types=1);

namespace Tests\Browser;

use Facebook\WebDriver\WebDriverKeys;
use PHPUnit\Framework\Attributes\Group;

/**
 * The app bar's sun or moon: it shows what a tap gives, a tap stores the choice only while it
 * differs from the device's own mode, and without a choice the page follows the device. The
 * device's mode is emulated over CDP.
 */
#[Group('browser')]
final class ColorModeTest extends BrowserTestCase
{
    /** korbo26's admin link for this class. */
    private const string ADMIN_TOKEN = 'color-mode-admin-token';

    private const string TO_DARK = 'Přepnout na tmavý vzhled';

    private const string TO_LIGHT = 'Přepnout na světlý vzhled';

    /** Every event with a dark set: two with the plain bar, two whose bar has a cut-out. */
    private const array DARK_EVENTS = ['korbo26', 'miquik26', 'navigamus27', 'obrok27'];

    /** [mode on the root, stored choice, icon, label, theme-color is the mode's own, the button is on show] */
    private const string STATE = <<<'JS'
        const root = document.documentElement;
        const button = document.querySelector('.appbar > [data-mode-toggle]');
        const icon = button.querySelector('i');
        const meta = document.querySelector('meta[name=theme-color]');
        let stored = null;
        try { stored = localStorage.getItem('obrokColorMode'); } catch (e) { stored = 'blocked'; }
        return [
            root.dataset.mode,
            stored,
            ['fa-sun', 'fa-moon'].filter(name => icon.classList.contains(name)).join(' '),
            button.getAttribute('aria-label'),
            meta.content === meta.getAttribute('data-' + root.dataset.mode),
            getComputedStyle(button).visibility === 'visible' && button.getClientRects().length === 1,
        ];
        JS;

    private const array LIGHT = ['light', null, 'fa-moon', self::TO_DARK, true, true];

    private const array DARK = ['dark', null, 'fa-sun', self::TO_LIGHT, true, true];

    protected function setUp(): void
    {
        parent::setUp();
        self::device('light');
        self::visit('/korbo26/offline');
        self::script('localStorage.removeItem("obrokColorMode");');
    }

    protected function tearDown(): void
    {
        try {
            self::script('try { localStorage.removeItem("obrokColorMode"); } catch (e) {}');
            self::devTools()->execute('Emulation.setEmulatedMedia', ['features' => []]);
            self::overrideViewport(self::VIEWPORT_WIDTH, self::VIEWPORT_HEIGHT);
        } finally {
            parent::tearDown();
        }
    }

    public function testTheIconShowsWhatATapGives(): void
    {
        self::open('/korbo26/');
        self::assertSame(self::LIGHT, self::script(self::STATE));

        self::device('dark');
        self::open('/korbo26/');
        self::assertSame(self::DARK, self::script(self::STATE));
        self::assertSame('true', self::script('return document.querySelector("[data-mode-toggle] i").getAttribute("aria-hidden");'));
    }

    public function testATapSwitchesAndASecondTapIsAutomaticAgain(): void
    {
        self::open('/korbo26/');
        self::tap('[data-mode-toggle]');
        self::assertSame(['dark', 'dark', 'fa-sun', self::TO_LIGHT, true, true], self::script(self::STATE));
        self::tap('[data-mode-toggle]');
        self::assertSame(self::LIGHT, self::script(self::STATE));

        self::device('dark');
        self::open('/korbo26/');
        self::tap('[data-mode-toggle]');
        self::assertSame(['light', 'light', 'fa-moon', self::TO_DARK, true, true], self::script(self::STATE));
        self::tap('[data-mode-toggle]');
        self::assertSame(self::DARK, self::script(self::STATE));
    }

    public function testTheChoiceSurvivesAScreenChangeAndAReload(): void
    {
        $chosen = ['dark', 'dark', 'fa-sun', self::TO_LIGHT, true, true];
        self::open('/korbo26/');
        self::tap('[data-mode-toggle]');
        self::script('window.__same = true;');
        self::tap('.tabbar .tab[href="/korbo26/profil"]');
        self::waitFor('return location.pathname === "/korbo26/profil" && document.querySelector(".appbar-title").textContent === "Profil";');
        self::assertTrue(self::script('return window.__same === true;'), 'the loader switched the screen, not a page load');
        self::assertSame($chosen, self::script(self::STATE));

        self::open('/korbo26/profil');
        self::assertSame($chosen, self::script(self::STATE));
    }

    /** Ruling 3: without a choice the open page follows the device at once; a choice holds through the change. */
    public function testAnOpenPageFollowsTheDeviceOnlyWithoutAChoice(): void
    {
        self::open('/korbo26/');
        self::device('dark');
        self::waitFor('return document.documentElement.dataset.mode === "dark";');
        self::assertSame(self::DARK, self::script(self::STATE));
        self::device('light');
        self::waitFor('return document.documentElement.dataset.mode === "light";');
        self::assertSame(self::LIGHT, self::script(self::STATE));

        self::tap('[data-mode-toggle]');
        $chosen = ['dark', 'dark', 'fa-sun', self::TO_LIGHT, true, true];
        foreach (['dark', 'light', 'dark'] as $device) {
            self::device($device);
            self::asyncScript('const done = arguments[arguments.length - 1]; requestAnimationFrame(() => setTimeout(done, 50));');
            self::assertSame($chosen, self::script(self::STATE), 'the device turned ' . $device);
        }
        // the device is dark by now: the tap leaves it, and the next one is automatic again
        self::tap('[data-mode-toggle]');
        self::assertSame(['light', 'light', 'fa-moon', self::TO_DARK, true, true], self::script(self::STATE));
        self::tap('[data-mode-toggle]');
        self::assertSame(self::DARK, self::script(self::STATE));
    }

    /** A value nobody writes is automatic from the first load, and gone. */
    public function testAnUnknownStoredValueIsAutomatic(): void
    {
        self::script('localStorage.setItem("obrokColorMode", "system");');
        self::open('/korbo26/');
        self::assertSame(self::LIGHT, self::script(self::STATE));
        self::device('dark');
        self::waitFor('return document.documentElement.dataset.mode === "dark";');
        self::assertSame(self::DARK, self::script(self::STATE));
    }

    /** A stored light or dark that is the device's own mode is a choice all the same: it stays over loads and holds when the device changes, until a tap back to the device's mode. */
    public function testAStoredChoiceEqualToTheDevicesModeStays(): void
    {
        $light = ['light', 'light', 'fa-moon', self::TO_DARK, true, true];
        $dark = ['dark', 'dark', 'fa-sun', self::TO_LIGHT, true, true];
        foreach (['light' => [$light, self::DARK, 'dark'], 'dark' => [$dark, self::LIGHT, 'light']] as $mode => [$chosen, $automatic, $other]) {
            self::script('localStorage.setItem("obrokColorMode", arguments[0]);', [$mode]);
            self::device($mode);
            self::open('/korbo26/');
            self::open('/korbo26/profil');
            self::assertSame($chosen, self::script(self::STATE), $mode);
            self::device($other);
            self::open('/korbo26/');
            self::assertSame($chosen, self::script(self::STATE), $mode . ' on a device that is ' . $other);
            // only the tap to the device's own mode ends it
            self::tap('[data-mode-toggle]');
            self::assertSame($automatic, self::script(self::STATE), $mode);
        }
    }

    /**
     * What the head script alone has set before any module runs: the document is interactive then
     * and the deferred modules have not started, so the button is still hidden and an unknown
     * value still stored.
     */
    public function testTheHeadScriptSetsTheModeBeforeAnyModuleRuns(): void
    {
        $script = self::devTools()->execute('Page.addScriptToEvaluateOnNewDocument', ['source' => <<<'JS'
            document.addEventListener('readystatechange', () => {
                const button = document.querySelector('[data-mode-toggle]');
                if (document.readyState !== 'interactive' || !button) {
                    return;
                }
                const root = document.documentElement;
                const meta = document.querySelector('meta[name=theme-color]');
                window.__early = [root.dataset.mode, meta.content === meta.getAttribute('data-' + root.dataset.mode), getComputedStyle(root).colorScheme, localStorage.getItem('obrokColorMode'), button.hidden];
            });
            JS]);
        try {
            foreach (['light', 'dark'] as $device) {
                self::device($device);
                foreach (['dark' => 'dark', 'light' => 'light', 'system' => $device, '' => $device] as $stored => $mode) {
                    self::script('if (arguments[0] === "") { localStorage.removeItem("obrokColorMode"); } else { localStorage.setItem("obrokColorMode", arguments[0]); }', [$stored]);
                    self::open('/korbo26/');
                    self::assertSame([$mode, true, $mode, $stored === '' ? null : $stored, true], self::script('return window.__early;'), 'stored "' . $stored . '" on a ' . $device . ' device');
                }
            }
        } finally {
            self::devTools()->execute('Page.removeScriptToEvaluateOnNewDocument', ['identifier' => $script['identifier']]);
        }
    }

    /** Back can show a page as it was before the mode was changed on the next one. */
    public function testAPageRestoredByBackFollowsTheStoredMode(): void
    {
        self::open('/korbo26/');
        self::assertSame(self::LIGHT, self::script(self::STATE));
        self::script('localStorage.setItem("obrokColorMode", "dark");');

        self::script('window.dispatchEvent(new PageTransitionEvent("pageshow", {persisted: false}));');
        self::assertSame('light', self::script(self::STATE)[0]);
        self::script('window.dispatchEvent(new PageTransitionEvent("pageshow", {persisted: true}));');
        self::assertSame(['dark', 'dark', 'fa-sun', self::TO_LIGHT, true, true], self::script(self::STATE));
    }

    /** Storage that throws: the page follows the device, and a tap still switches this page and holds. */
    public function testATapWorksWithoutStorage(): void
    {
        $script = self::devTools()->execute('Page.addScriptToEvaluateOnNewDocument', [
            'source' => "Object.defineProperty(window, 'localStorage', {get() { throw new DOMException('blocked', 'SecurityError'); }});",
        ]);
        try {
            self::device('dark');
            self::open('/korbo26/');
            self::assertSame(['dark', 'blocked', 'fa-sun', self::TO_LIGHT, true, true], self::script(self::STATE));
            self::tap('[data-mode-toggle]');
            $light = ['light', 'blocked', 'fa-moon', self::TO_DARK, true, true];
            self::assertSame($light, self::script(self::STATE));
            foreach (['light', 'dark'] as $device) {
                self::device($device);
                self::asyncScript('const done = arguments[arguments.length - 1]; requestAnimationFrame(() => setTimeout(done, 50));');
                self::assertSame($light, self::script(self::STATE), 'the device turned ' . $device);
            }
            self::tap('[data-mode-toggle]');
            self::assertSame(['dark', 'blocked', 'fa-sun', self::TO_LIGHT, true, true], self::script(self::STATE));
        } finally {
            self::devTools()->execute('Page.removeScriptToEvaluateOnNewDocument', ['identifier' => $script['identifier']]);
            self::visit('/korbo26/offline');
        }
    }

    /** The keyboard's Enter and Space both switch, and the focus stays on the button. */
    public function testTheKeyboardSwitchesAndKeepsTheFocus(): void
    {
        self::open('/korbo26/');
        self::script('document.querySelector("[data-mode-toggle]").focus();');
        foreach ([WebDriverKeys::ENTER => 'dark', WebDriverKeys::SPACE => 'light'] as $key => $mode) {
            self::$browser->getKeyboard()->sendKeys((string) $key);
            self::assertSame([$mode, true], self::script('return [document.documentElement.dataset.mode, document.activeElement === document.querySelector("[data-mode-toggle]")];'));
        }
    }

    /**
     * Every event's bar at 320 and 390 px: the icon is whole inside the bar's fill, clear of the
     * title, and nothing in the bar moves when the script shows it. obrok19 has no dark set: no icon.
     */
    public function testTheBarMakesRoomForTheIcon(): void
    {
        foreach ([320, 390] as $width) {
            self::overrideViewport($width, 700);
            foreach (self::DARK_EVENTS as $slug) {
                foreach (['', 'profil', 'nastenka', 'neexistuje'] as $path) {
                    self::open('/' . $slug . '/' . $path);
                    self::asyncScript('const done = arguments[arguments.length - 1]; document.fonts.ready.then(() => done(true));');
                    $at = $slug . '/' . $path . ' at ' . $width;
                    $seen = self::script(<<<'JS'
                        const box = selector => { const el = document.querySelector(selector); if (!el) { return null; } const r = el.getBoundingClientRect(); return [r.left, r.top, r.width, r.height]; };
                        const boxes = () => [box('.appbar'), box('.appbar-brand'), box('.appbar-logo'), box('.appbar-title')];
                        const button = document.querySelector('[data-mode-toggle]');
                        const shown = boxes();
                        button.hidden = true;
                        const before = boxes();
                        const hidden = getComputedStyle(button).visibility;
                        button.hidden = false;
                        const b = button.getBoundingClientRect();
                        const i = button.querySelector('i').getBoundingClientRect();
                        const t = document.querySelector('.appbar-title').getBoundingClientRect();
                        const bar = document.querySelector('.appbar').getBoundingClientRect();
                        return {still: JSON.stringify(shown) === JSON.stringify(before), hidden,
                            clear: t.right <= b.left, inside: b.right <= bar.right && i.top >= bar.top && i.bottom <= bar.bottom - 10,
                            size: [b.width, b.height], overflow: document.documentElement.scrollWidth - innerWidth};
                        JS);
                    self::assertSame(['clear' => true, 'hidden' => 'hidden', 'inside' => true, 'overflow' => 0, 'size' => [44, 44], 'still' => true], $seen, $at);
                }
            }
            self::visit('/obrok19/');
            self::waitFor('return document.readyState === "complete";');
            self::assertFalse(self::script('return document.querySelector("[data-mode-toggle]") !== null || document.documentElement.hasAttribute("data-mode");'), 'obrok19');
        }
    }

    /** Pages the loader does not drive: the login page, an error page and the organisers' page switch as well. */
    public function testPagesOutsideTheLoaderSwitchToo(): void
    {
        foreach (['/korbo26/prihlaseni?kod=' . str_repeat('ab12', 16), '/korbo26/neexistuje', '/korbo26/admin/notify?token=' . self::ADMIN_TOKEN] as $path) {
            self::open($path);
            self::assertSame(self::LIGHT, self::script(self::STATE), $path);
            self::tap('[data-mode-toggle]');
            self::assertSame(['dark', 'dark', 'fa-sun', self::TO_LIGHT, true, true], self::script(self::STATE), $path);
            self::tap('[data-mode-toggle]');
            self::assertSame(self::LIGHT, self::script(self::STATE), $path);
        }
    }

    /** @return array<string, string> */
    protected static function serverEnvironment(): array
    {
        return ['ADMIN_TOKEN_KORBO26' => self::ADMIN_TOKEN] + parent::serverEnvironment();
    }

    private static function open(string $path): void
    {
        self::visit($path);
        self::waitFor('const b = document.querySelector("[data-mode-toggle]"); return document.readyState === "complete" && b !== null && !b.hidden;');
    }

    /** The device's own mode, for this tab and every page it opens. */
    private static function device(string $mode): void
    {
        self::devTools()->execute('Emulation.setEmulatedMedia', ['features' => [['name' => 'prefers-color-scheme', 'value' => $mode]]]);
    }
}
