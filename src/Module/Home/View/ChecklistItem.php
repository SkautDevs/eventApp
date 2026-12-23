<?php

declare(strict_types=1);

namespace App\Module\Home\View;

/** One line of Domů's checklist. */
final readonly class ChecklistItem
{
    /**
     * @param string $key `login`, `status`, `deal-<slug>` or `programmes`
     * @param string $state `todo`, `waiting` or `done`; a string, because the template compares it with one
     * @param string|null $href null for none; a deal's is the reader's own secret link: rendered, never logged
     * @param bool $external whether $href leaves the app
     */
    public function __construct(
        public string $key,
        public string $state,
        public string $label,
        public ?string $href,
        public bool $external,
    ) {}
}
