<?php

declare(strict_types=1);

namespace App\Module\Profile\View;

use App\Auth\IdentityView;
use App\Toast\Toast;

/**
 * Everything templates/profile.twig is rendered with, one property per template variable:
 * who is paired (null when nobody is), the pairing in progress (only while nobody is
 * paired), the Czech line saying how the last pairing ended (while it lasts), the
 * login's or the logout's toast, the programme id both start forms carry on as their
 * hidden `program` field (null for none), the paired reader's role and subcamp line, the
 * sentence saying what Program shows them, and their registration in KissJ (each null when
 * there is none). ShowAction renders get_object_vars() of it.
 */
final readonly class ProfilePage
{
    public function __construct(
        public ?IdentityView $identity,
        public ?PairingView $pairing,
        public ?string $outcome,
        public ?Toast $toast,
        public ?int $returnProgram,
        public ?string $roleLine = null,
        public ?string $programFilter = null,
        public ?RegistrationView $registration = null,
    ) {}
}
