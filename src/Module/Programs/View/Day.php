<?php

declare(strict_types=1);

namespace App\Module\Programs\View;

/**
 * One day of Seznam or Moje (DayListBuilder::buildDays()): its key (`day-YYYYMMDD`), the
 * day (`Y-m-d`), its heading and chip label (`čt 3. 6.`) and its rows in start order, on Moje
 * with a Gap for each block still to pick (DayListBuilder::withGaps()).
 *
 * @template-covariant TItem of ListItem|Gap = ListItem|Gap
 */
final readonly class Day
{
    /** @param list<TItem> $items */
    public function __construct(
        public string $key,
        public string $day,
        public string $label,
        public array $items,
    ) {}
}
