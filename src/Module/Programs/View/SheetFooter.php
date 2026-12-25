<?php

declare(strict_types=1);

namespace App\Module\Programs\View;

/**
 * What a sheet's footer offers (SheetBuilder::footer()): `state` is `open`, `add` or `remove`
 * for an open programme, else `unpaired`, `before`, `after`, `none`, `fixed`, `started`,
 * `register`, `unregister` or `swap` (a string, because the template compares it with one),
 * and `line` the sentence of an open programme without a form, of a window that is not open, of a programme that has started, or of what a swap gives up.
 * `swapIds` are the programmes a swap withdraws the reader from, the ones its `line` names;
 * empty in every other state.
 */
final readonly class SheetFooter
{
    /** @param list<int> $swapIds */
    public function __construct(
        public string $state,
        public ?string $line,
        public array $swapIds = [],
    ) {}
}
