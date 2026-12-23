<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\View\QrCode;
use PHPUnit\Framework\TestCase;

/** The QR as Profil prints it. A failed assertion here never prints a payload: each is compared as a bool. */
final class QrCodeTest extends TestCase
{
    /** A made-up entry code: a UUID, as KissJ's are. */
    private const string CODE = '11111111-2222-4333-8444-555555555555';

    public function testItIsOneInlineSvgWithItsLabel(): void
    {
        $svg = QrCode::svg(self::CODE, 'Vstupní "QR" <kód>');

        self::assertStringStartsWith('<svg', $svg);
        self::assertStringEndsWith('</svg>', $svg);
        self::assertStringContainsString('role="img"', $svg);
        self::assertStringContainsString('aria-label="Vstupní &quot;QR&quot; &lt;kód&gt;"', $svg);
        self::assertMatchesRegularExpression('/ viewBox="0 0 (\d+) \1"/', $svg);
        self::assertSame(1, substr_count($svg, '<rect'));
        self::assertSame(1, substr_count($svg, '<path'));
        self::assertNotFalse(simplexml_load_string($svg), 'well-formed');
    }

    /** The CSP allows neither a style attribute nor a <style> element. */
    public function testItCarriesNoStyleAndNotThePayload(): void
    {
        $svg = QrCode::svg(self::CODE, 'Kód');

        self::assertStringNotContainsString('style=', $svg);
        self::assertStringNotContainsString('<style', $svg);
        self::assertFalse(str_contains($svg, self::CODE), 'the payload is in the markup');
    }

    public function testTheSamePayloadIsTheSameDrawing(): void
    {
        self::assertTrue(QrCode::svg(self::CODE, 'Kód') === QrCode::svg(self::CODE, 'Kód'), 'one payload, two drawings');
        self::assertFalse(QrCode::svg(self::CODE, 'Kód') === QrCode::svg(strrev(self::CODE), 'Kód'), 'two payloads, one drawing');
    }

    /** A UUID needs version 3 at level M: 29 modules, and the quiet zone's four on each side. */
    public function testTheDarkModulesStandInAQuietZoneOfFour(): void
    {
        $svg = QrCode::svg(self::CODE, 'Kód');

        self::assertSame(1, preg_match('/viewBox="0 0 (\d+) /', $svg, $box));
        $side = (int) $box[1];
        self::assertGreaterThanOrEqual(25, $side - 8);
        self::assertStringContainsString(sprintf('<rect width="%1$d" height="%1$d" fill="#fff"/>', $side), $svg);
        self::assertGreaterThan(0, preg_match_all('/M(\d+) (\d+)h(\d+)v1h-\3z/', $svg, $runs, PREG_SET_ORDER));
        $columns = [];
        $rows = [];
        foreach ($runs as [, $x, $y, $width]) {
            array_push($columns, (int) $x, (int) $x + (int) $width);
            $rows[] = (int) $y;
        }
        // the finder patterns reach every edge but the bottom right's
        self::assertSame([4, $side - 4], [min($columns), max($columns)]);
        self::assertSame([4, $side - 5], [min($rows), max($rows)]);
    }

    /** Whatever the library throws, the message, the chain and the trace keep the payload out. */
    public function testAFailureSaysNothingOfThePayload(): void
    {
        $previous = ini_set('zend.exception_ignore_args', '0');
        try {
            foreach (['', str_repeat('secret-entry-code', 500)] as $payload) {
                try {
                    QrCode::svg($payload, 'Kód');
                    self::fail('it was drawn');
                } catch (\RuntimeException $e) {
                    self::assertSame('The QR code could not be drawn', $e->getMessage());
                    self::assertNull($e->getPrevious());
                    // the only frame under this test, and its argument is redacted
                    $frame = $e->getTrace()[0];
                    self::assertSame('svg', $frame['function']);
                    self::assertTrue(($frame['args'][0] ?? null) instanceof \SensitiveParameterValue, 'the payload is in the trace');
                }
            }
        } finally {
            ini_set('zend.exception_ignore_args', (string) $previous);
        }
    }
}
