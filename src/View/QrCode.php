<?php

declare(strict_types=1);

namespace App\View;

use chillerlan\QRCode\Common\EccLevel;
use chillerlan\QRCode\Data\QRMatrix;
use chillerlan\QRCode\QRCode as Encoder;
use chillerlan\QRCode\QROptions;

/**
 * A QR code as one inline SVG: a light square and one path of the dark modules, read off
 * chillerlan/php-qrcode's module matrix, which needs no gd or imagick. Error correction is
 * level M, as in KissJ's own codes.
 *
 * The two colours are attributes of the drawing, not roles of a stylesheet: a scanner needs
 * dark on light whatever the event's palette or the reader's mode, and the CSP allows no
 * `style` attribute. The payload may be a secret (the entry code): it is in the path's data
 * and in nothing else, an exception included.
 */
final class QrCode
{
    /** the light margin every scanner is promised, in modules */
    private const int QUIET_ZONE = 4;

    /**
     * @param string $payload encoded as it is, with nothing around it
     * @param string $label the drawing's accessible name
     * @throws \RuntimeException when it cannot be drawn: empty, or longer than a QR code holds
     */
    public static function svg(#[\SensitiveParameter] string $payload, string $label): string
    {
        try {
            $matrix = self::matrix($payload);
            $path = self::path($matrix);
        } catch (\Throwable) {
            // not chained: the library's exception carries the payload in its trace
            throw new \RuntimeException('The QR code could not be drawn');
        }

        return sprintf(
            '<svg xmlns="http://www.w3.org/2000/svg" role="img" aria-label="%s" viewBox="0 0 %2$d %2$d" shape-rendering="crispEdges"><rect width="%2$d" height="%2$d" fill="#fff"/><path fill="#000" d="%3$s"/></svg>',
            htmlspecialchars($label, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'),
            $matrix->getSize() + 2 * self::QUIET_ZONE,
            $path,
        );
    }

    private static function matrix(#[\SensitiveParameter] string $payload): QRMatrix
    {
        return (new Encoder(new QROptions(['eccLevel' => EccLevel::M, 'addQuietzone' => false])))
            ->addByteSegment($payload)
            ->getQRMatrix();
    }

    /** One closed bar per run of dark modules in a row. */
    private static function path(QRMatrix $matrix): string
    {
        $size = $matrix->getSize();
        $path = '';
        for ($y = 0; $y < $size; $y++) {
            for ($x = 0; $x < $size; $x++) {
                $start = $x;
                while ($x < $size && $matrix->check($x, $y)) {
                    $x++;
                }
                if ($x > $start) {
                    $path .= sprintf('M%d %dh%3$dv1h-%3$dz', $start + self::QUIET_ZONE, $y + self::QUIET_ZONE, $x - $start);
                }
            }
        }

        return $path;
    }
}
