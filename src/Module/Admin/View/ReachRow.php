<?php

declare(strict_types=1);

namespace App\Module\Admin\View;

/**
 * One row of the admin page's Dosah table: `Všem`, a role's label or a subcamp's
 * (`<name> subcamp`), how many participants it names (null only for `Všem` when that is not
 * known: an event without roles, or roles that could not be read; the subcamps are not
 * added to it), how many of them have a subscription, and, for `Všem` only, how many
 * subscriptions were saved by no logged-in participant.
 */
final readonly class ReachRow
{
    public function __construct(
        public string $label,
        public ?int $participants,
        public int $subscribed,
        public int $unpaired,
    ) {}
}
