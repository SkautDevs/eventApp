<?php

declare(strict_types=1);

namespace App\Event;

/** One frequently asked question of an event's `content/faq.php`; the answer is plain text whose line breaks are meant. */
final readonly class FaqItem
{
    public function __construct(
        public string $question,
        public string $answer,
    ) {}
}
