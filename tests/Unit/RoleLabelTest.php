<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Program\RoleLabel;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** The Czech label of a kissj role code, as readers and the admin page read it. */
final class RoleLabelTest extends TestCase
{
    /** @return iterable<string, array{string, string}> */
    public static function codes(): iterable
    {
        yield 'ist' => ['ist', 'IST'];
        yield 'ot' => ['ot', 'Organizační tým'];
        yield 'tl' => ['tl', 'Vedoucí oddílů'];
        yield 'tp' => ['tp', 'Účastníci oddílů'];
        yield 'pl' => ['pl', 'Vedoucí patrol'];
        yield 'ttl' => ['ttl', 'Vedoucí technického týmu'];
        yield 'guest' => ['guest', 'Hosté'];
    }

    #[DataProvider('codes')]
    public function testEachKnownCodeHasItsLabel(string $code, string $label): void
    {
        self::assertSame($label, RoleLabel::of($code));
    }

    /** A role kissj adds later shows as its code. */
    public function testAnUnknownCodeIsItsOwnLabel(): void
    {
        self::assertSame('xyz', RoleLabel::of('xyz'));
    }
}
