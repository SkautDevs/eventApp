<?php

declare(strict_types=1);

namespace App\Module\Admin\View;

/**
 * One reminder in the send form's picker and in Dosah: the form value `pending:programmes` or
 * `pending:deal:<slug>` (what the message log stores follows the first colon), its label, and
 * the participants it holds for now, none for a refused target the form only keeps selected.
 */
final readonly class ReminderTarget
{
    /** @param list<int> $participantIds kissj's participant ids, each once */
    public function __construct(
        public string $value,
        public string $label,
        public array $participantIds,
    ) {}
}
