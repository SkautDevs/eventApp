<?php

declare(strict_types=1);

namespace App\Module\Programs;

/**
 * What one register or unregister came to (RegistrationWriter::write()): where the reader
 * goes next, and whether the provider took the write: false for a refusal and for a provider
 * that could not be reached, null for a session kissj no longer knows.
 */
final readonly class RegistrationOutcome
{
    /**
     * @param string $next     the programme's deep link on the view the write was sent from
     * @param ?bool  $accepted whether the provider registered or unregistered the reader; null for a gone session
     */
    public function __construct(
        public string $next,
        public ?bool $accepted,
    ) {}
}
