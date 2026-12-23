<?php

declare(strict_types=1);

namespace App\Module\Home\View;

/** What the event still wants from the reader, on Domů (Home\Checklist::build()). */
final readonly class Checklist
{
    /**
     * @param non-empty-list<ChecklistItem> $items the open ones first, then the waiting, then the done
     * @param bool $done whether every item is done
     */
    public function __construct(
        public array $items,
        public bool $done,
    ) {}
}
