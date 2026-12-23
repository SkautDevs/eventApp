<?php

declare(strict_types=1);

namespace App\Module\Programs\View;

/** One programme of a block on Výběr. */
final readonly class ChoiceCard
{
    /**
     * @param string $section the section's name
     * @param bool $registered false too when the reader's own list was not read
     * @param string|null $places `Volno 8 z 30` or `Plno`; null when the occupancy is not known
     * @param string $href the sheet's hash on the address on show
     */
    public function __construct(
        public int $id,
        public string $name,
        public string $section,
        public ?string $location,
        public bool $registered,
        public ?string $places,
        public string $href,
    ) {}
}
