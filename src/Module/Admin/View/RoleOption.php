<?php

declare(strict_types=1);

namespace App\Module\Admin\View;

/** One role in the send form's picker: the form value `role:<code>` and the role's Czech label. */
final readonly class RoleOption
{
    public function __construct(
        public string $value,
        public string $label,
    ) {}
}
