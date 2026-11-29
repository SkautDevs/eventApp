<?php

declare(strict_types=1);

namespace App\Program;

/**
 * The Czech label of a kissj role code (contract 4.1), as readers see it on a role message's
 * `Pro:` line and organisers in the send form and the reach table. A code not in the map is
 * its own label, so a role kissj adds later shows as its code.
 */
final class RoleLabel
{
    /** kissj role code => Czech label */
    private const array LABELS = [
        'ist' => 'IST',
        'ot' => 'Organizační tým',
        'tl' => 'Vedoucí oddílů',
        'tp' => 'Účastníci oddílů',
        'pl' => 'Vedoucí patrol',
        'ttl' => 'Vedoucí technického týmu',
        'guest' => 'Hosté',
    ];

    public static function of(string $code): string
    {
        return self::LABELS[$code] ?? $code;
    }
}
