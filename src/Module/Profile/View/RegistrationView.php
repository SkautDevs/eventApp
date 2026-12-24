<?php

declare(strict_types=1);

namespace App\Module\Profile\View;

use App\Program\Registration;
use App\View\QrCode;

/**
 * Profil's `Moje registrace`: what KissJ knows of the reader's registration, in the words the
 * screen shows, each null when there is nothing to show. `leaderCall` is the `tel:` address
 * of the group leader's phone, without its whitespace. `qr` is markup, the only one here,
 * and the only place the entry code goes: drawn, never written out.
 */
final readonly class RegistrationView
{
    private const string QR_LABEL = 'Vstupní QR kód';

    /**
     * @param string|null $status null for a status this app has no word for
     * @param string|null $group the name, then ` · vede <leader>` when the leader is known
     * @param string|null $qr the entry code's QR as an inline SVG; null without an entry code, and when it cannot be drawn
     */
    private function __construct(
        public ?string $status,
        public ?string $groupLabel,
        public ?string $group,
        public ?string $leaderCall,
        public ?string $personalCode,
        public ?string $qr,
        public ?string $kissjUrl,
    ) {}

    public static function of(#[\SensitiveParameter] Registration $registration, ?string $kissjUrl): self
    {
        $group = $registration->group;

        return new self(
            status: match ($registration->status) {
                'open' => 'Rozpracovaná',
                'closed' => 'Čeká na schválení',
                'approved' => 'Schválená, čeká na platbu',
                'paid' => 'Zaplacená',
                default => null,
            },
            groupLabel: match ($group?->kind) {
                null => null,
                'troop' => 'Oddíl',
                'patrol' => 'Patrola',
            },
            group: $group === null ? null : $group->name . ($group->leaderName === null ? '' : ' · vede ' . $group->leaderName),
            leaderCall: $group?->leaderPhone === null ? null : 'tel:' . preg_replace('/\s+/u', '', $group->leaderPhone),
            personalCode: $registration->personalCode,
            qr: $registration->entryCode === null ? null : self::qr($registration->entryCode),
            kissjUrl: $kissjUrl,
        );
    }

    private static function qr(#[\SensitiveParameter] string $entryCode): ?string
    {
        try {
            return QrCode::svg($entryCode, self::QR_LABEL);
        } catch (\RuntimeException) {
            // the rest of Profil stands without it; ShowAction logs that it is missing
            return null;
        }
    }
}
