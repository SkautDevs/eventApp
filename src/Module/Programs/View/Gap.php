<?php

declare(strict_types=1);

namespace App\Module\Programs\View;

/**
 * A row of Moje for a required block the reader has yet to pick in (DayListBuilder::withGaps()):
 * its key (`gap-` and the reader's own block's key), its times as ListItem has them, the words
 * (`Vybrat z nabídky N programů`, `Vybrat program` for a block of one) and the link to the block on
 * Výběr, whose key, the hash of that link, may be another's: see withGaps().
 */
final readonly class Gap
{
    public function __construct(
        public string $key,
        public string $blockKey,
        public string $time,
        public string $until,
        public string $start,
        public string $end,
        public string $label,
        public string $href,
    ) {}
}
