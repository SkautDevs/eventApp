<?php

declare(strict_types=1);

namespace Tests\Functional;

/**
 * The opt-in's behaviour is proved in a browser (PushToggleTest), and urlB64ToUint8Array(),
 * classifyFailure() and cardState() in tests/js/push.test.js. What a test can hold here is the script's
 * contract: no alert(), the order of the unsubscribe, the answer keys it reads, every line
 * it can show, and the entry that ships it.
 */
final class PushScriptTest extends AppTestCase
{
    /** Every script under www/js/push, one after the other. */
    private static function script(): string
    {
        $js = '';
        foreach (glob(dirname(__DIR__, 2) . '/www/js/push/*.js') ?: [] as $file) {
            $js .= (string) file_get_contents($file);
        }

        return $js;
    }

    /**
     * The script with every whole-line `//` comment dropped, so a literal that survives
     * only in a comment does not satisfy (or break) a check meant for the code.
     */
    private static function code(): string
    {
        $lines = preg_split('/\R/', self::script()) ?: [];

        return implode("\n", array_filter($lines, static fn(string $line): bool => !str_starts_with(ltrim($line), '//')));
    }

    public function testThereIsNoAlertLeft(): void
    {
        self::assertDoesNotMatchRegularExpression('/\balert\s*\(/', self::script());
    }

    /** There is no off switch: once subscribed, the button is hidden and only the browser's settings turn it off. */
    public function testTheOptInCannotTurnNotificationsOff(): void
    {
        $js = self::code();

        self::assertStringNotContainsString('push/unsubscribe', $js);
        self::assertStringNotContainsString('disablePush', $js);
        // which part shows when is cardState()'s, proved in tests/js/push.test.js
        self::assertStringContainsString("querySelectorAll('[data-push-step]')", $js);
        self::assertStringContainsString("querySelectorAll('[data-push-on]')", $js);
    }

    /** A successful opt-in says so in a toast, with the welcome's line only when it arrived. */
    public function testASuccessfulOptInSaysSoInAToast(): void
    {
        $js = self::code();

        self::assertStringContainsString("import {showToast} from '../shell/toast.js';", $js);
        self::assertStringContainsString('showToast(TEXT.toast, result.welcome === true ? TEXT.toastWelcome : undefined);', $js);
    }

    public function testTheSubscribeAnswerIsReadBySavedAndWelcome(): void
    {
        $js = self::code();

        self::assertStringContainsString('result.saved !== true', $js);
        self::assertStringContainsString('result.welcome === true', $js);
        // the body key Task 7 removed is not read any more
        self::assertDoesNotMatchRegularExpression('/\bresult\.ok\b/', $js);
        // the ManifestTest and CspTest contract strings survive the rewrite
        self::assertStringContainsString("fetch(meta('event-base') + 'push/subscribe'", $js);
        self::assertStringContainsString("querySelectorAll('[data-push-toggle]')", $js);
    }

    public function testSubscribingWaitsForAnActiveWorker(): void
    {
        $js = self::script();
        self::assertStringContainsString("preparing: 'Připravuji…',", $js);
        self::assertStringContainsString('navigator.serviceWorker.ready,', $js);
        self::assertStringContainsString('const READY_TIMEOUT = 10000;', $js);
        self::assertStringContainsString('const registration = await workerReady();', $js);
        // the deadline is cleared once the worker is ready
        self::assertStringContainsString('.finally(() => clearTimeout(timer));', $js);
    }

    public function testEveryLineTheOptInShowsIsInTheScript(): void
    {
        $js = self::code();

        foreach ([
            'Notifikace zapnuté, jupí!',
            'Právě ti přišla uvítací notifikace.',
            'Notifikace jsou vypnuté.',
            'Notifikace máš v prohlížeči zakázané. Povol je v nastavení stránky a zkus to znovu.',
            'Notifikace se nepodařilo zapnout. Zkontroluj připojení a zkus to znovu.',
            'Teď si notifikace zapíná moc lidí najednou, zkus to za chvíli.',
            'Prohlížeč poslal neplatné údaje, zkus notifikace zapnout znovu.',
            'Na iPhonu zapneš notifikace, až si aplikaci přidáš na plochu.',
            'Připravuji…',
        ] as $line) {
            self::assertStringContainsString("'" . $line . "'", $js);
        }
        self::assertStringNotContainsString('Hotovo!', self::script());
        self::assertStringNotContainsString('Povolit notifikace', self::script());
        self::assertStringNotContainsString('Vypnout notifikace', self::script());
        self::assertStringNotContainsString('nepodporuje', self::script());
    }

    /** Only the push service's own refusal proves a subscription dead. */
    public function testARejectedResyncLetsGoOfTheBrowserSubscription(): void
    {
        $js = self::code();

        self::assertStringContainsString("rejected: status === 502 && body.error === 'subscription-rejected',", $js);
        // a failed answer is classified by its status and its body
        self::assertStringContainsString("throw Object.assign(new Error('push subscribe failed'), classifyFailure(response.status, result));", $js);
        self::assertStringContainsString('if (e.rejected === true) {', $js);
        // enablePush() drops half a subscription, syncIdentity() a rejected one
        self::assertSame(2, substr_count($js, 'await subscription.unsubscribe().catch(() => {});'));
    }

    /** FF-I2: a 429 is the address's limit, not the subscription's fault, and keeps it; a 400 invalid-key has its own line. */
    public function testTooManyAndAnInvalidKeyHaveTheirOwnLines(): void
    {
        $js = self::code();

        self::assertStringContainsString('tooMany: status === 429,', $js);
        self::assertStringContainsString("invalidKey: status === 400 && body.error === 'invalid-key',", $js);
        // the 429 branch returns before the half-subscription is dropped
        $tooMany = strpos($js, 'if (e.tooMany === true) {');
        self::assertNotFalse($tooMany);
        self::assertLessThan(strpos($js, 'await subscription.unsubscribe().catch(() => {});', $tooMany), strpos($js, 'status = TEXT.tooMany;', $tooMany));
        self::assertStringContainsString('status = e.invalidKey === true ? TEXT.invalidKey : TEXT.enableFailed;', $js);
    }

    /** The card waits for the detection, so a slow re-sync must not come first (PushToggleTest has it in Chrome). */
    public function testTheSubscriptionIsDetectedBeforeTheResync(): void
    {
        // one chain, however the formatter breaks its lines
        self::assertMatchesRegularExpression('/detectSubscription\(\)\s*\.then\(\(\) => \(subscribed && !enabling \? syncIdentity\(\) : null\)\)\s*\.catch\(\(\) => \{\}\);/', self::code());
    }

    public function testTheLayoutShipsTheNewScript(): void
    {
        $html = (string) $this->request($this->createApp(), 'GET', '/')->getBody();

        self::assertMatchesRegularExpression('~<script type="module" src="/js/[0-9a-f]{8}/push/index\.js"></script>~', $html);
        self::assertSame(1, substr_count($html, '/push/index.js"></script>'));
    }
}
