<?php

declare(strict_types=1);

namespace App\Event;

/** A titled group of an event's frequently asked questions (EventConfig::faq()). */
final readonly class FaqGroup
{
    /** @param list<FaqItem> $items */
    public function __construct(
        public string $title,
        public array $items,
    ) {}
}
