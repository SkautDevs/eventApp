<?php

declare(strict_types=1);

namespace App\Module\Admin\View;

/** One subcamp in the send form's picker: the form value `subcamp:<code>` and `<name> subcamp`. */
final readonly class SubcampOption
{
    public function __construct(
        public string $value,
        public string $label,
    ) {}
}
