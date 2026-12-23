<?php

declare(strict_types=1);

namespace App\Program;

/**
 * One programme section as the screens read it: kissj's section (Sections::fromKissj()
 * maps its `name`, `description` and `isExclusive`), with no description as null. Its row form
 * (fromArray(), toArray()) `{id, title, description, exclusive}` is what the cache's `list`
 * entry keeps. Of two programmes that overlap in time and are both of an exclusive section,
 * the same one or not, a participant can hold only one (contract 6.0).
 */
final readonly class Section
{
    public function __construct(public int $id, public string $title, public ?string $description, public bool $exclusive = false) {}

    /**
     * A row of the cache's `list` entry. Lenient like Programme::fromArray(): a missing or
     * irregular field is 0, '', null or false.
     *
     * @param array<mixed> $row
     */
    public static function fromArray(array $row): self
    {
        $id = $row['id'] ?? null;
        $title = $row['title'] ?? null;
        $description = $row['description'] ?? null;

        return new self(
            is_int($id) ? $id : 0,
            is_string($title) ? $title : '',
            is_string($description) ? $description : null,
            ($row['exclusive'] ?? null) === true,
        );
    }

    /** @return array{id: int, title: string, description: ?string, exclusive: bool} */
    public function toArray(): array
    {
        return ['id' => $this->id, 'title' => $this->title, 'description' => $this->description, 'exclusive' => $this->exclusive];
    }
}
