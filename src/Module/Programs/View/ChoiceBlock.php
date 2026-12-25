<?php

declare(strict_types=1);

namespace App\Module\Programs\View;

/** One time block of Výběr: its folded row, and the programmes to pick from inside. */
final readonly class ChoiceBlock
{
    /**
     * @param string $key Block::$key, the element's id too
     * @param string $label `Čt 20. 5. · 9:00–12:30`
     * @param bool $claims whether the row may say what the reader holds: only when their own list was read
     * @param string|null $picked the names of the programmes held, joined by `, `; null for none
     * @param string $unpicked what the row says when none is held: `Vybrat z nabídky 3 programů`, or `Nevybráno` for
     *                         one, and for any once nothing in it can be picked any more
     * @param bool $optional no pick is asked for: the block is not Block::$required
     * @param list<ChoiceCard> $cards by start, then name
     */
    public function __construct(
        public string $key,
        public string $label,
        public bool $claims,
        public ?string $picked,
        public string $unpicked,
        public bool $optional,
        public array $cards,
    ) {}
}
