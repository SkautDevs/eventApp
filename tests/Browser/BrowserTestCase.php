<?php

declare(strict_types=1);

namespace Tests\Browser;

use Facebook\WebDriver\Chrome\ChromeDevToolsDriver;
use Facebook\WebDriver\Chrome\ChromeOptions;
use Facebook\WebDriver\Remote\DesiredCapabilities;
use Facebook\WebDriver\Remote\RemoteWebDriver;
use Facebook\WebDriver\WebDriverBy;
use Symfony\Component\Panther\Client;
use Symfony\Component\Panther\PantherTestCase;
use Symfony\Component\Panther\ProcessManager\WebServerManager;
use Symfony\Component\Process\ExecutableFinder;

/**
 * The app in a real Chrome, driven from PHP — there is no Node in this project. Two ways
 * to get a Chrome:
 *
 *  - local (CI): chromedriver on this machine, PANTHER_CHROME_DRIVER_BINARY or
 *    `chromedriver` on PATH, starts a headless Chrome next to the test;
 *  - remote (the dev compose): PANTHER_SELENIUM_URL names a Selenium server (the
 *    `chrome` service), and BROWSER_TEST_HOST is the name Chrome reaches this
 *    container by (`test`, through `docker compose run --use-aliases`).
 *
 * Either way the app is served by a PHP built-in server this class starts itself, with
 * bin/router.php and an environment of its own (`PROGRAM_PROVIDER_<SLUG>=local` for every event, a
 * throwaway push database, a session store in a temporary directory of the class's own,
 * so a run leaves no var/sessions behind — the compose `test` service runs as root), so a test can stop it to take the network away — CDP's offline emulation
 * does not reach the service worker's own fetches, and Panther's stopWebServer() would
 * quit the browser too. Without either Chrome every test is skipped, unless
 * PANTHER_NO_SKIP=1 (CI), where that is a failure.
 */
abstract class BrowserTestCase extends PantherTestCase
{
    protected const int PORT = 9080;

    /** A phone: the app is laid out as one at every width, and this is its shape. */
    protected const int VIEWPORT_WIDTH = 412;

    protected const int VIEWPORT_HEIGHT = 915;

    /** The server's PUSH_DB_PATH, relative to the repository root; created by the app, removed here. */
    protected const string DATABASE = 'var/browser-test.sqlite';

    private const string NO_CHROME = 'No chromedriver on PATH and no PANTHER_SELENIUM_URL — run with --exclude-group browser or install Chrome';

    /**
     * Where libfaketime is installed: Alpine's `libfaketime` (the compose `test` image,
     * docker/test.Dockerfile) and Debian's or Ubuntu's (CI's runner).
     */
    private const array FAKETIME_LIBRARIES = [
        '/usr/lib/faketime/libfaketime.so.1',
        '/usr/lib/x86_64-linux-gnu/faketime/libfaketime.so.1',
        '/usr/lib/aarch64-linux-gnu/faketime/libfaketime.so.1',
    ];

    /**
     * Before korbo26's camp, for freezeServerClock(): on the real clock its programmes have
     * started, and nobody registers for a started one or leaves it.
     */
    protected const string BEFORE_KORBO = '2026-09-10T12:00:00+02:00';

    /** While the `blocks` fixture event's registration is open and none of its programmes has started. */
    protected const string BLOCKS_OPEN = '2027-04-01T12:00:00+02:00';

    /** A page whose data-fetched-at is the server's request time: freezeServerClock() reads it back. */
    private const string CLOCK_PAGE = '/obrok27/offline';

    protected static ?Client $browser = null;

    private static ?WebServerManager $server = null;

    /** The server's SESSION_PATH: a temporary directory per class, outlives a stopServer()/startServer() pair. */
    private static ?string $sessions = null;

    /** The server's STUB_STATE_PATH, the local programme source's registrations: as $sessions. */
    private static ?string $stubState = null;

    /** @var list<string> the CDP identifiers of the clocks pinClock() installed */
    private static array $clocks = [];

    /** The instant freezeServerClock() froze the server's clock at, or null: the real clock. */
    private static ?\DateTimeImmutable $serverFrozenAt = null;

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        $mode = self::mode();
        if ($mode === null) {
            if (self::env('PANTHER_NO_SKIP') === '1') {
                self::fail(self::NO_CHROME);
            }
            self::markTestSkipped(self::NO_CHROME);
        }

        self::removeDatabase();
        self::startServer();
        self::$browser = $mode === 'remote' ? self::remoteClient() : self::localClient();
        self::$browser->manage()->timeouts()->setScriptTimeout(30);
        self::ensureViewport();
    }

    /** A pinned clock, and a frozen server clock, belong to the test that set them, not to the next one in the class. */
    protected function tearDown(): void
    {
        try {
            self::unpinClock();
        } finally {
            try {
                self::thawServerClock();
            } finally {
                parent::tearDown();
            }
        }
    }

    public static function tearDownAfterClass(): void
    {
        // the frozen clock is a static every browser class shares: the next class's server
        // starts on the real clock even if a thaw above never ran
        self::$serverFrozenAt = null;
        self::$browser?->quit();
        self::$browser = null;
        self::stopServer();
        self::removeDatabase();
        self::removeSessions();
        self::removeStubState();
        parent::tearDownAfterClass();
    }

    protected static function visit(string $path): void
    {
        self::$browser->request('GET', $path);
    }

    protected static function script(string $js, array $arguments = []): mixed
    {
        return self::$browser->executeScript($js, $arguments);
    }

    /** The script gets `done` as its last argument and must call it. */
    protected static function asyncScript(string $js, array $arguments = []): mixed
    {
        return self::$browser->executeAsyncScript($js, $arguments);
    }

    /** Polls $js — a function body that `return`s — until it answers something truthy. */
    protected static function waitFor(string $js, array $arguments = [], int $seconds = 10): void
    {
        self::$browser->wait($seconds, 100)->until(
            static fn($driver): bool => (bool) $driver->executeScript($js, $arguments),
            'Timed out waiting for: ' . $js,
        );
    }

    protected static function tap(string $selector): void
    {
        self::$browser->findElement(WebDriverBy::cssSelector($selector))->click();
    }

    /**
     * Returns once Chrome has drawn the page as it stands now: a screenshot is taken from a
     * drawn frame. For a tap where a cross-origin iframe lay a moment before (Google's map,
     * just hidden): Chrome sends a tap to whichever document the last drawn frame shows at
     * that point, so before the next one the hidden iframe still takes it. The DOM's own
     * state says nothing about that, and two animation frames are not enough either.
     */
    protected static function waitForDrawnPage(): void
    {
        self::$browser->takeScreenshot();
    }

    /**
     * Pairs the browser as a reader does: Profil, "Přihlásit kódem z KissJ", and the page's
     * own poll, which the local source approves at once and which then lands on Program
     * (the poll's `next`), paired; it ends on that landing. A browser already paired (the
     * session outlives a test) is left as it is, on Profil. A caller that needs Profil
     * afterwards visits it.
     */
    protected static function pair(string $slug = 'korbo26'): void
    {
        self::visit('/' . $slug . '/profil');
        self::waitFor('return document.readyState === "complete";');
        if (self::script('return document.querySelector(".profile-who") !== null;')) {
            return;
        }
        // the start, or "Začít znovu" over a pairing an earlier test left pending
        self::tap('[data-screen="/' . $slug . '/profil"] form[action="/' . $slug . '/profil/propojit"] button[type="submit"]');
        self::waitFor(
            'const m = document.querySelector(\'meta[name="push-identity"]\'); return document.readyState === "complete" && location.pathname.startsWith(arguments[0]) && m !== null && m.content !== "";',
            ['/' . $slug . '/programy'],
            20,
        );
    }

    /**
     * Waits until the event's worker is installed (its precache complete), active and in
     * control of the page; returns the name of its cache.
     *
     * Polls for the completion marker — the list itself, stored last in a cache named
     * eventapp-<slug>-<8 hex> — rather than awaiting navigator.serviceWorker.ready:
     * an install that fails (one asset request reset by the built-in server, and fill()
     * deletes its half-filled cache) leaves the worker redundant and `ready` pending
     * forever, which used to surface only as a bare script timeout 30 s later. A worker
     * seen to go redundant fails the test at once, and says so.
     */
    protected static function waitForPrecache(string $slug): string
    {
        $result = self::waitForAsync(<<<'JS'
            const done = arguments[arguments.length - 1];
            const slug = arguments[0];
            const mine = new RegExp('^eventapp-' + slug + '-[0-9a-f]{8}$');
            // a worker seen once is watched: one that goes redundant was a failed install
            const watch = worker => {
                if (!worker) {
                    return;
                }
                window.__precacheSeen = true;
                if (worker.state === 'redundant') {
                    window.__precacheRedundant = true;
                } else if (!worker.__precacheWatched) {
                    worker.__precacheWatched = true;
                    worker.addEventListener('statechange', () => {
                        if (worker.state === 'redundant') {
                            window.__precacheRedundant = true;
                        }
                    });
                }
            };
            navigator.serviceWorker.getRegistration('/' + slug + '/').then(registration => {
                if (registration) {
                    [registration.installing, registration.waiting, registration.active].forEach(watch);
                    if (window.__precacheSeen && !registration.installing && !registration.waiting && !registration.active) {
                        window.__precacheRedundant = true;
                    }
                }
                if (window.__precacheRedundant && !(registration && registration.active)) {
                    return {failed: 'the ' + slug + ' worker went redundant: its install failed'};
                }
                const scope = registration ? registration.scope : null;
                if (scope === null) {
                    return null;
                }
                return caches.keys().then(keys => Promise.all(keys.filter(key => mine.test(key)).map(key =>
                    caches.open(key).then(cache => cache.match(scope + 'precache.json')).then(marker => (marker ? key : null))
                ))).then(complete => complete.filter(Boolean).pop() || null);
            }).then(done, error => done({failed: 'error: ' + error}));
            JS, [$slug], 20);
        if (is_array($result)) {
            self::fail((string) ($result['failed'] ?? 'waitForPrecache: unexpected answer'));
        }
        self::assertIsString($result);
        self::assertMatchesRegularExpression('/^eventapp-' . preg_quote($slug, '/') . '-[0-9a-f]{8}$/', $result);
        self::waitFor('return navigator.serviceWorker.controller !== null;');

        return $result;
    }

    /** Polls an async script (it gets `done` last) until it hands back something truthy. */
    protected static function waitForAsync(string $js, array $arguments = [], int $seconds = 15): mixed
    {
        $deadline = microtime(true) + $seconds;
        do {
            $value = self::asyncScript($js, $arguments);
            if ($value) {
                return $value;
            }
            usleep(200_000);
        } while (microtime(true) < $deadline);

        self::fail('Timed out waiting for: ' . $js);
    }

    protected static function baseUri(): string
    {
        return 'http://' . self::host() . ':' . self::PORT;
    }

    protected static function startServer(): void
    {
        if (self::$server !== null) {
            return;
        }
        $root = dirname(__DIR__, 2);
        $server = new WebServerManager(
            $root . '/www',
            // Chrome in the selenium container comes in over the compose network
            self::host() === '127.0.0.1' ? '127.0.0.1' : '0.0.0.0',
            self::PORT,
            $root . '/tests/Browser/router.php',
            '/',
            [...static::serverEnvironment(), ...self::frozenClockEnvironment()],
        );
        $server->start();
        // kept only once it answers: a start that throws must leave no half-started server
        // behind for every later class's startServer() to mistake for a running one
        self::$server = $server;
    }

    /**
     * Restarts the server with its clock frozen at $atom (libfaketime preloaded into the
     * PHP server, as bin/gate.php serves the app), for the rest of the test: tearDown()
     * restarts it on the real clock. Chrome keeps the real clock. Where libfaketime is not
     * installed the test is skipped, or fails under PANTHER_NO_SKIP=1 (CI).
     */
    protected static function freezeServerClock(string $atom): void
    {
        if (self::faketimeLibrary() === null) {
            $message = 'libfaketime is not installed (apk add libfaketime, apt-get install libfaketime): the server clock cannot be frozen';
            if (self::env('PANTHER_NO_SKIP') === '1') {
                self::fail($message);
            }
            self::markTestSkipped($message);
        }
        self::stopServer();
        self::$serverFrozenAt = new \DateTimeImmutable($atom);
        self::startServer();

        // the server's own word for its time, so a preload that did not take fails here
        $html = @file_get_contents('http://127.0.0.1:' . self::PORT . self::CLOCK_PAGE);
        $seen = is_string($html) && preg_match('/data-fetched-at="([^"]*)"/', $html, $m) === 1 ? $m[1] : '';
        self::assertNotSame('', $seen, 'the server answered ' . self::CLOCK_PAGE . ' with its time');
        self::assertSame(
            self::$serverFrozenAt->getTimestamp(),
            (new \DateTimeImmutable($seen))->getTimestamp(),
            'the server\'s clock is frozen at ' . $atom,
        );
    }

    /**
     * Puts the server back on the real clock, if freezeServerClock() froze it, and drops
     * the browser's cookies: a session written under the frozen clock carries its times.
     */
    protected static function thawServerClock(): void
    {
        if (self::$serverFrozenAt === null) {
            return;
        }
        self::stopServer();
        self::$serverFrozenAt = null;
        self::startServer();
        self::$browser?->manage()->deleteAllCookies();
    }

    /**
     * The server's environment for a frozen clock, empty for the real one. The instant is
     * given in UTC, under TZ=UTC, so libc needs no time zone data to read it; the app keeps
     * its own zone.
     *
     * @return array<string, string>
     */
    private static function frozenClockEnvironment(): array
    {
        $library = self::faketimeLibrary();
        if (self::$serverFrozenAt === null || $library === null) {
            return [];
        }

        return [
            'LD_PRELOAD' => $library,
            'FAKETIME' => self::$serverFrozenAt->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s'),
            'TZ' => 'UTC',
        ];
    }

    private static function faketimeLibrary(): ?string
    {
        foreach (self::FAKETIME_LIBRARIES as $library) {
            if (is_file($library)) {
                return $library;
            }
        }

        return null;
    }

    /** Returns only once nothing answers on the port: PHP_CLI_SERVER_WORKERS forks workers. */
    protected static function stopServer(): void
    {
        if (self::$server === null) {
            return;
        }
        self::$server->quit();
        self::$server = null;

        $deadline = microtime(true) + 5;
        while (($socket = @fsockopen('127.0.0.1', self::PORT, $errno, $error, 0.2)) !== false) {
            fclose($socket);
            if (microtime(true) > $deadline) {
                throw new \RuntimeException(sprintf('The PHP server still answers on port %d after it was stopped', self::PORT));
            }
            usleep(100_000);
        }
    }

    protected static function env(string $name): string
    {
        $value = $_SERVER[$name] ?? $_ENV[$name] ?? getenv($name);

        return is_string($value) ? $value : '';
    }

    /** 'remote', 'local', or null when there is no Chrome to drive */
    protected static function mode(): ?string
    {
        if (self::env('PANTHER_SELENIUM_URL') !== '') {
            return 'remote';
        }

        return self::chromeDriver() !== null ? 'local' : null;
    }

    private static function chromeDriver(): ?string
    {
        $configured = self::env('PANTHER_CHROME_DRIVER_BINARY');
        if ($configured !== '') {
            return is_executable($configured) ? $configured : null;
        }

        return (new ExecutableFinder())->find('chromedriver');
    }

    /** The name Chrome reaches the app by: this machine, or this container on the compose network. */
    private static function host(): string
    {
        $host = self::env('BROWSER_TEST_HOST');

        return $host !== '' ? $host : '127.0.0.1';
    }

    /**
     * Passed to the server process explicitly, on top of the inherited environment.
     * Dotenv never overwrites a variable that is already set, so these beat a local .env.
     *
     * @return array<string, string>
     */
    protected static function serverEnvironment(): array
    {
        $root = dirname(__DIR__, 2);
        $catalog = new \App\EventCatalog($root . '/events');
        $local = [];
        // every event, so a dev .env that points one at kissj never reaches a real API from a
        // test, and the fixture event tests/Browser/router.php serves
        foreach ([...$catalog->slugs(), 'blocks'] as $slug) {
            $local[\App\Environment::eventKey($slug, 'PROGRAM_PROVIDER')] = 'local';
        }

        return $local + [
            'APP_DEBUG' => '0',
            'SENTRY_DSN' => '',
            'PUSH_DB_PATH' => self::DATABASE,
            'SESSION_PATH' => self::sessionDirectory(),
            'STUB_STATE_PATH' => self::stubStateDirectory(),
            // tests/bootstrap.php's, so the server creates no var/cache
            'CACHE_PATH' => (string) ($_ENV['CACHE_PATH'] ?? ''),
            // the worker's install fetches a dozen files at once; one PHP worker would queue them
            'PHP_CLI_SERVER_WORKERS' => '4',
            // tests/bootstrap.php's throwaway pair: every event has push and refuses to boot without one
            'VAPID_PUBLIC_KEY' => (string) ($_ENV['VAPID_PUBLIC_KEY'] ?? ''),
            'VAPID_PRIVATE_KEY' => (string) ($_ENV['VAPID_PRIVATE_KEY'] ?? ''),
            'VAPID_SUBJECT' => (string) ($_ENV['VAPID_SUBJECT'] ?? ''),
        ];
    }

    /** The window as `width,height`. A phone; bin/baseline.php narrows it to the baseline's 390 × 844. */
    protected static function windowSize(): string
    {
        return self::VIEWPORT_WIDTH . ',' . self::VIEWPORT_HEIGHT;
    }

    /** @return list<string> */
    private static function chromeArguments(): array
    {
        return [
            '--headless=new',
            '--window-size=' . static::windowSize(),
            // no classic scrollbar eating into the width, so clientWidth is the viewport's
            '--hide-scrollbars',
            '--disable-gpu',
            // the screen slide and the sheet animate otherwise, and a test would wait them out
            '--force-prefers-reduced-motion',
            // Only the test server resolves, so every third-party request (the Maps
            // iframe, Chrome's own Google traffic) fails at once. Otherwise one request
            // that hangs after it is sent blocks the load event. Chrome has no timeout for
            // that case, so the WebDriver navigate never returns and php-webdriver's 180 s
            // curl timeout errors the test. The lane is hermetic, and the fonts and icons
            // are self-hosted, so it still renders the real look.
            '--host-resolver-rules=MAP * ~NOTFOUND, EXCLUDE ' . self::host(),
        ];
    }

    /**
     * Headless Chrome clamps its window to a minimum of 500px wide, so --window-size alone
     * does not give a phone: where the page reports another width, the device metrics are
     * overridden over CDP (chromedriver's goog/cdp endpoint, which Selenium forwards too).
     * The override belongs to the tab and outlives every navigation in it.
     */
    private static function ensureViewport(): void
    {
        if (self::script('return window.innerWidth;') === self::VIEWPORT_WIDTH) {
            return;
        }
        self::overrideViewport(self::VIEWPORT_WIDTH, self::VIEWPORT_HEIGHT);
    }

    /**
     * Sets the page's viewport over CDP, the only way below headless Chrome's 500px
     * window minimum. A test that narrows it puts it back to VIEWPORT_WIDTH × _HEIGHT,
     * since the browser is shared by the whole class.
     */
    protected static function overrideViewport(int $width, int $height): void
    {
        $driver = self::$browser->getWebDriver();
        if (!$driver instanceof RemoteWebDriver) {
            throw new \RuntimeException('Cannot reach CDP to set the viewport');
        }
        (new ChromeDevToolsDriver($driver))->execute('Emulation.setDeviceMetricsOverride', [
            'width' => $width,
            'height' => $height,
            'deviceScaleFactor' => 1,
            'mobile' => false,
        ]);
    }

    /**
     * Pins the page's clock for www/js/ui/clock.js's now() (window.pgClock) on every document loaded
     * after this call, before any of its scripts runs. Removed again after the test.
     */
    protected static function pinClock(string $atom): void
    {
        $ms = (new \DateTimeImmutable($atom))->getTimestamp() * 1000;
        $result = self::devTools()->execute('Page.addScriptToEvaluateOnNewDocument', [
            'source' => 'window.pgClock = function () { return ' . $ms . '; };',
        ]);
        self::$clocks[] = (string) $result['identifier'];
    }

    /**
     * Turns www/js/loader/warmup.js's warm-up off (window.appWarm = false) on every document loaded
     * after this call, for a test that needs a screen the loader has never fetched.
     * Removed again after the test, with the clocks.
     */
    protected static function coldScreens(): void
    {
        $result = self::devTools()->execute('Page.addScriptToEvaluateOnNewDocument', [
            'source' => 'window.appWarm = false;',
        ]);
        self::$clocks[] = (string) $result['identifier'];
    }

    /**
     * Stops Chrome's own install offer on every document loaded after this call: headless
     * Chrome fires a trusted beforeinstallprompt at a moment of its own choosing, which would
     * change the device card's first step under a test. Only a test's synthetic offers (untrusted)
     * reach www/js/shell/install.js. Removed again after the test, with the clocks.
     */
    protected static function noInstallOffers(): void
    {
        $result = self::devTools()->execute('Page.addScriptToEvaluateOnNewDocument', [
            'source' => "window.addEventListener('beforeinstallprompt', function (e) { if (e.isTrusted) { e.stopImmediatePropagation(); } }, true);",
        ]);
        self::$clocks[] = (string) $result['identifier'];
    }

    protected static function unpinClock(): void
    {
        if (self::$clocks === [] || self::$browser === null) {
            self::$clocks = [];

            return;
        }
        $devTools = self::devTools();
        foreach (self::$clocks as $identifier) {
            $devTools->execute('Page.removeScriptToEvaluateOnNewDocument', ['identifier' => $identifier]);
        }
        self::$clocks = [];
    }

    /** A stopped server leaves navigator.onLine true; a phone with no signal does not. */
    protected static function networkOffline(bool $offline): void
    {
        $devTools = self::devTools();
        if ($offline) {
            $devTools->execute('Network.enable');
        }
        $devTools->execute('Network.emulateNetworkConditions', ['offline' => $offline, 'latency' => 0, 'downloadThroughput' => -1, 'uploadThroughput' => -1]);
        if (!$offline) {
            $devTools->execute('Network.disable');
        }
    }

    protected static function devTools(): ChromeDevToolsDriver
    {
        $driver = self::$browser->getWebDriver();
        if (!$driver instanceof RemoteWebDriver) {
            throw new \RuntimeException('Cannot reach CDP');
        }

        return new ChromeDevToolsDriver($driver);
    }

    protected static function localClient(): Client
    {
        return Client::createChromeClient(self::chromeDriver(), [
            ...self::chromeArguments(),
            // ubuntu-24.04 runners restrict unprivileged user namespaces, so Chrome's sandbox
            // cannot start there; this browser only ever loads our own local test server
            '--no-sandbox',
            // a CI container's /dev/shm is small enough to crash a renderer
            '--disable-dev-shm-usage',
        ], [], self::baseUri());
    }

    protected static function remoteClient(): Client
    {
        $options = new ChromeOptions();
        $options->addArguments([
            ...self::chromeArguments(),
            // http://test:9080 is not a secure context, and without one register() throws:
            // every worker test would then fail, honestly, rather than skip
            '--unsafely-treat-insecure-origin-as-secure=' . self::baseUri(),
        ]);
        $capabilities = DesiredCapabilities::chrome();
        $capabilities->setCapability(ChromeOptions::CAPABILITY, $options);

        return Client::createSeleniumClient(self::env('PANTHER_SELENIUM_URL'), $capabilities, self::baseUri());
    }

    /** Created 0700 on first use, as Session would create var/sessions. */
    private static function sessionDirectory(): string
    {
        if (self::$sessions === null) {
            $dir = sys_get_temp_dir() . '/eventapp-browser-sessions-' . bin2hex(random_bytes(6));
            if (!mkdir($dir, 0o700)) {
                throw new \RuntimeException('Could not create the browser tests\' session directory ' . $dir);
            }
            self::$sessions = $dir;
        }

        return self::$sessions;
    }

    /**
     * Changes the browser's server-side session in its file, between two requests: $edit
     * gets the event's bag (`$_SESSION[$slug]`) and returns the new one. For a state no
     * route can be asked to set at will, such as a toast pending without a login. The store
     * uses PHP's own `php` serializer: `name|<serialized value>` per top-level key.
     *
     * @param callable(array): array $edit
     */
    protected static function editSession(string $slug, callable $edit): void
    {
        $cookie = self::$browser->manage()->getCookieNamed('eventapp');
        self::assertNotNull($cookie, 'the browser has no session to edit');
        $file = self::sessionDirectory() . '/sess_' . $cookie->getValue();
        self::assertFileExists($file);

        $raw = (string) file_get_contents($file);
        $data = [];
        $offset = 0;
        while ($offset < strlen($raw)) {
            $bar = strpos($raw, '|', $offset);
            self::assertIsInt($bar, 'an unreadable session file');
            $name = substr($raw, $offset, $bar - $offset);
            $value = @unserialize(substr($raw, $bar + 1), ['allowed_classes' => false]);
            $data[$name] = $value;
            // the value's own length, read back by serializing it again
            $offset = $bar + 1 + strlen(serialize($value));
        }
        $data[$slug] = $edit(is_array($data[$slug] ?? null) ? $data[$slug] : []);

        $out = '';
        foreach ($data as $name => $value) {
            $out .= $name . '|' . serialize($value);
        }
        file_put_contents($file, $out, LOCK_EX);
    }

    protected static function removeSessions(): void
    {
        if (self::$sessions === null) {
            return;
        }
        foreach (glob(self::$sessions . '/sess_*') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir(self::$sessions);
        self::$sessions = null;
    }

    private static function stubStateDirectory(): string
    {
        if (self::$stubState === null) {
            $dir = sys_get_temp_dir() . '/eventapp-browser-stub-' . bin2hex(random_bytes(6));
            if (!mkdir($dir, 0o700)) {
                throw new \RuntimeException('Could not create the browser tests\' stub state directory ' . $dir);
            }
            self::$stubState = $dir;
        }

        return self::$stubState;
    }

    /**
     * Puts the local source of `$slug` back to its fixtures — no registration made in the
     * app, no session revoked — without a tap, so a test that failed half-way leaves the
     * next one nothing to inherit.
     */
    protected static function resetStubState(string $slug = 'korbo26'): void
    {
        @unlink(self::stubStateDirectory() . '/' . $slug . '.json');
    }

    /**
     * Sets participants' programmes in the local source of `$slug`, as a write from another
     * device would: `['1' => [10, 26]]`; `[]` keeps the fixtures'. `$full` lists the
     * programmes whose register the stub refuses as full.
     *
     * @param array<string, list<int>> $registrations
     * @param list<int> $full
     */
    protected static function writeStubRegistrations(string $slug, array $registrations, array $full = []): void
    {
        file_put_contents(
            self::stubStateDirectory() . '/' . $slug . '.json',
            json_encode(['registrations' => (object) $registrations, 'revoked' => [], 'full' => $full], JSON_THROW_ON_ERROR),
        );
    }

    protected static function removeStubState(): void
    {
        if (self::$stubState === null) {
            return;
        }
        foreach (glob(self::$stubState . '/*') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir(self::$stubState);
        self::$stubState = null;
    }

    protected static function removeDatabase(): void
    {
        $file = dirname(__DIR__, 2) . '/' . self::DATABASE;
        foreach ([$file, $file . '-wal', $file . '-shm'] as $path) {
            if (is_file($path)) {
                unlink($path);
            }
        }
    }
}
