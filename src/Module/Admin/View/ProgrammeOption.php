<?php

declare(strict_types=1);

namespace App\Module\Admin\View;

/**
 * One programme in the send form's picker: its id and `HH:MM Name – Place`, with ` (bez zápisu)`
 * after an open one, whose message is pushed only to those who have it in Moje.
 */
final readonly class ProgrammeOption
{
    public function __construct(
        public int $id,
        public string $label,
    ) {}
}
