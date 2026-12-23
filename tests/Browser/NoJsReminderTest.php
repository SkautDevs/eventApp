<?php

declare(strict_types=1);

namespace Tests\Browser;

use Facebook\WebDriver\WebDriverBy;
use PHPUnit\Framework\Attributes\Group;

/**
 * A reminder without JavaScript, on the `blocks` fixture event with its registration window
 * open: an organiser picks it in Komu and sends it with the form alone, and the participant
 * who still has blocks to pick reads it on Informace and Domů. Nobody has a subscription, so
 * no push goes out. The admin link opens with this class's own ADMIN_TOKEN_BLOCKS.
 */
#[Group('browser')]
final class NoJsReminderTest extends NoJsTestCase
{
    private const string ADMIN_TOKEN = 'nojs-reminder-admin-token';

    /** @return array<string, string> */
    protected static function serverEnvironment(): array
    {
        return ['ADMIN_TOKEN_BLOCKS' => self::ADMIN_TOKEN] + parent::serverEnvironment();
    }

    public function testAReminderIsSentAndReadWithoutScript(): void
    {
        self::resetStubState('blocks');
        self::freezeServerClock(self::BLOCKS_OPEN);
        self::pairWithoutScript('blocks');

        self::visit('/blocks/admin/notify?token=' . self::ADMIN_TOKEN);
        self::assertSame('Připomenutí', self::attribute('optgroup:has(option[value="pending:programmes"])', 'label'));
        self::$browser->findElement(WebDriverBy::cssSelector('#target option[value="pending:programmes"]'))->click();
        foreach (['title' => 'Vyber si programy', 'body' => 'Ještě ti něco chybí.', 'signature' => 'Lung'] as $field => $text) {
            self::$browser->findElement(WebDriverBy::cssSelector('#notify-form [name="' . $field . '"]'))->sendKeys($text);
        }
        self::follow('#notify-form button[type="submit"]');

        self::assertSame('/blocks/admin/notify', self::path());
        self::assertStringContainsString('adresátů bez notifikací: 1', self::text('.stacked-form ~ .notify-log-entry p:nth-of-type(4)'));
        self::assertStringEndsWith('· Připomenutí: Nemají vybrané programy', self::text('.notify-log-entry > p'));
        foreach (['/blocks/informace', '/blocks/'] as $path) {
            self::visit($path);
            self::assertStringContainsString('Vyber si programy', self::text('.news'), $path);
        }
    }
}
