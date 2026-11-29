<?php

declare(strict_types=1);

namespace App\Module\Admin\View;

/**
 * One row of the admin page's Dosah table: `Všem` or a role's label, how many participants
 * it names (null when that is not known: an event without roles, or roles that could not be
 * read), how many of them have a subscription, and, for `Všem` only, how many subscriptions
 * were saved by no logged-in participant.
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
