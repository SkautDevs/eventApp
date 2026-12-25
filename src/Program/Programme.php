<?php

declare(strict_types=1);

namespace App\Program;

use App\Time\Zone;

/**
 * One programme as the providers hand it to the screens. Its row form (fromArray(),
 * toArray()) is the JSON stored in programs.json and in the cache's entries — kissj's
 * programme mapped by KissjProgramProvider — and stays exactly as it was when programmes
 * were arrays: `{id, name, section: {id}, start: {date}, end: {date}, lector, location,
 * perex, tools, preregistered}`, a date being a Prague wall-clock time `Y-m-d H:i:s`, or ''
 * for none. Contract 3.1 adds `placeId` (an id of the provider's places) and `images`
 * (`[{url, thumbUrl, alt}]`); a row spells them out only when there is a place or a photo,
 * so a row without them is exactly the row of the release before. kissj's `targetRoles` and
 * `targetSubcamps` (contract 4.2: the role and subcamp codes the programme is offered to)
 * follow by the same rule, each only when it is not empty, and so does `open` (kissj's
 * `isOpen`: a programme without a capacity, which anyone can come to), only when it is true.
 *
 * Reading is lenient, as the screens were: a missing or irregular field takes the value
 * they used to fall back to (no name '', no section 0, no text null, not preregistered, not open;
 * only an integer `section.id` names a section, so a string one such as "1" is 0 — kissj
 * sends integers),
 * and a date that is empty, missing or does not parse is null. ScheduleBuilder keeps a
 * programme off the screen unless both its dates are set. Only a row without an integer id
 * is no programme at all. `placeId` is an integer >= 1 or none, and `images` a list whose
 * malformed elements are dropped (ProgrammeImage::fromArray()); anything else is no images.
 * `targetRoles` and `targetSubcamps` are lists of codes whose non-string and empty elements
 * are dropped; anything else is none.
 */
final readonly class Programme
{
    /**
     * @param int $sectionId 0 when the row names none
     * @param \DateTimeImmutable|null $start Prague wall clock; null when the row's value is empty, missing or unparsable
     * @param string|null $location as given: not trimmed
     * @param int|null $placeId an id of the provider's places; null when the row names none
     * @param list<ProgrammeImage> $images in the source's order
     * @param list<string> $targetRoles the role codes it is offered to, in the source's order; empty: every role
     * @param list<string> $targetSubcamps the subcamp codes it is offered to, in the source's order; empty: every subcamp
     * @param bool $open whoever wants just comes; keeping it in Moje holds no place
     */
    public function __construct(
        public int $id,
        public string $name,
        public int $sectionId,
        public ?\DateTimeImmutable $start,
        public ?\DateTimeImmutable $end,
        public ?string $lector,
        public ?string $location,
        public ?string $perex,
        public ?string $tools,
        public bool $preregistered,
        public ?int $placeId = null,
        public array $images = [],
        public array $targetRoles = [],
        public array $targetSubcamps = [],
        public bool $open = false,
    ) {}

    /**
     * Keeps the first record of every id. What a participant has to pick (Pending) and what the
     * Program screen shows must be made of the same record. On the screen two records sharing one
     * id render two cards but a single detail body, so both cards open the second one's sheet;
     * and the morph keys on the id, where a duplicate is re-created instead of matched and loses
     * its live state.
     *
     * @param list<self> $programmes
     * @return list<self>
     */
    public static function withUniqueIds(array $programmes): array
    {
        $byId = [];
        foreach ($programmes as $programme) {
            $byId[$programme->id] ??= $programme;
        }

        return array_values($byId);
    }

    /** Whether a participant enrols in it for a place: neither auto-enrolled nor open. */
    public function takesEnrolment(): bool
    {
        return !$this->preregistered && !$this->open;
    }

    /**
     * One row of programs.json or of a cache entry. Null when `id` is not an integer.
     * A date string is a Prague wall-clock time; one that carries an offset is converted to Prague.
     *
     * @param array<mixed> $row
     */
    public static function fromArray(array $row): ?self
    {
        $id = $row['id'] ?? null;
        if (!is_int($id)) {
            return null;
        }
        $section = $row['section'] ?? null;
        $sectionId = is_array($section) ? ($section['id'] ?? null) : null;
        $placeId = $row['placeId'] ?? null;

        return new self(
            id: $id,
            name: self::text($row['name'] ?? null) ?? '',
            sectionId: is_int($sectionId) ? $sectionId : 0,
            start: self::date($row['start'] ?? null),
            end: self::date($row['end'] ?? null),
            lector: self::text($row['lector'] ?? null),
            location: self::text($row['location'] ?? null),
            perex: self::text($row['perex'] ?? null),
            tools: self::text($row['tools'] ?? null),
            preregistered: ($row['preregistered'] ?? false) === true,
            placeId: is_int($placeId) && $placeId >= 1 ? $placeId : null,
            images: self::images($row['images'] ?? null),
            targetRoles: self::codes($row['targetRoles'] ?? null),
            targetSubcamps: self::codes($row['targetSubcamps'] ?? null),
            open: ($row['open'] ?? false) === true,
        );
    }

    /**
     * The same row: keys id, name, section{id}, start{date}, end{date}, lector, location,
     * perex, tools, preregistered, then placeId only when there is one, images only when
     * there are any, targetRoles and targetSubcamps each only when it is not empty and open
     * only when it is true; a null date is ''.
     *
     * @return array{id: int, name: string, section: array{id: int}, start: array{date: string}, end: array{date: string}, lector: ?string, location: ?string, perex: ?string, tools: ?string, preregistered: bool, placeId?: int, images?: non-empty-list<array{url: string, thumbUrl: string, alt: string}>, targetRoles?: non-empty-list<string>, targetSubcamps?: non-empty-list<string>, open?: true}
     */
    public function toArray(): array
    {
        $row = [
            'id' => $this->id,
            'name' => $this->name,
            'section' => ['id' => $this->sectionId],
            'start' => ['date' => $this->start?->format('Y-m-d H:i:s') ?? ''],
            'end' => ['date' => $this->end?->format('Y-m-d H:i:s') ?? ''],
            'lector' => $this->lector,
            'location' => $this->location,
            'perex' => $this->perex,
            'tools' => $this->tools,
            'preregistered' => $this->preregistered,
        ];
        if ($this->placeId !== null) {
            $row['placeId'] = $this->placeId;
        }
        if ($this->images !== []) {
            $row['images'] = array_map(static fn(ProgrammeImage $image): array => $image->toArray(), $this->images);
        }
        if ($this->targetRoles !== []) {
            $row['targetRoles'] = $this->targetRoles;
        }
        if ($this->targetSubcamps !== []) {
            $row['targetSubcamps'] = $this->targetSubcamps;
        }
        if ($this->open) {
            $row['open'] = true;
        }

        return $row;
    }

    /**
     * The photos of a row: a list's well-formed elements, anything else none.
     *
     * @return list<ProgrammeImage>
     */
    private static function images(mixed $value): array
    {
        if (!is_array($value) || !array_is_list($value)) {
            return [];
        }

        return array_values(array_filter(array_map(ProgrammeImage::fromArray(...), $value)));
    }

    /**
     * A list of codes: a list's non-empty strings, anything else none.
     *
     * @return list<string>
     */
    private static function codes(mixed $value): array
    {
        if (!is_array($value) || !array_is_list($value)) {
            return [];
        }

        return array_values(array_filter($value, static fn(mixed $code): bool => is_string($code) && $code !== ''));
    }

    /** A text field: a string as it is, a number as its digits, anything else none. */
    private static function text(mixed $value): ?string
    {
        return match (true) {
            is_string($value) => $value,
            is_int($value), is_float($value) => (string) $value,
            default => null,
        };
    }

    /** A `{date: …}` value as a Prague time; null for a missing, empty or unparsable one. */
    private static function date(mixed $value): ?\DateTimeImmutable
    {
        $date = is_array($value) ? ($value['date'] ?? null) : null;
        if (!is_string($date) || trim($date) === '') {
            return null;
        }
        $prague = Zone::prague();
        try {
            // the zone is the fallback for a wall-clock time; a string with an offset of its own is converted
            return (new \DateTimeImmutable($date, $prague))->setTimezone($prague);
        } catch (\Exception) {
            return null;
        }
    }
}
