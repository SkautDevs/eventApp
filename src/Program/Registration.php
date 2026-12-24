<?php

declare(strict_types=1);

namespace App\Program;

/**
 * The participant's registration in KissJ (contract 6.1). `personalCode`, `entryCode` and a
 * deal's `url` are secrets: whoever holds the entry code enters the event as the participant.
 * They live in the session's cache entry, on the participant's own Profil (the codes) and
 * Domů's checklist (a deal's address), and in the copies of those screens the service worker
 * stores on their phone; and in no log line, exception message, span or file name. The phone
 * of the group's leader is another person's, and kept out of those the same way.
 *
 * Its row form is kissj's own: the five keys of the session's `participant`, of a row of the
 * local source's registrations.json and of the cache entry's `registration` alike.
 *
 * @phpstan-type Row array{status: string, personalCode: ?string, entryCode: ?string, group: array{kind: string, name: string, leaderName: ?string, leaderPhone: ?string}|null, deals: list<array{slug: string, name: string, isDone: bool, url: ?string}>}
 */
final readonly class Registration
{
    /** not sent yet, waiting for approval, waiting for the payment, paid */
    private const array STATUSES = ['open', 'closed', 'approved', 'paid'];

    /**
     * @param string $status `open`, `closed`, `approved` or `paid`
     * @param string|null $personalCode null when KissJ does not show the participant one
     * @param string|null $entryCode what the entry QR code encodes; null unless paid
     * @param list<Deal> $deals in KissJ's order
     */
    public function __construct(
        public string $status,
        public ?string $personalCode,
        public ?string $entryCode,
        public ?Group $group,
        public array $deals,
    ) {}

    /**
     * Strict: every key is required. Only what people type is forgiven for being blank: a
     * group with a blank name is no group, a leader's blank name or phone is null. A message names
     * the key that is wrong, never its value.
     *
     * @param array<mixed> $row
     * @param string $where what the message names: the endpoint, in words
     * @throws ProgramDataException when a key is missing or of the wrong shape
     */
    public static function fromKissj(array $row, string $where): self
    {
        $status = $row['status'] ?? null;
        if (!is_string($status) || !in_array($status, self::STATUSES, true)) {
            throw self::unusable('participant', 'status', $where);
        }

        return new self(
            $status,
            self::code($row, 'personalCode', $where),
            self::code($row, 'entryCode', $where),
            self::group($row, $where),
            self::deals($row['deals'] ?? null, $where),
        );
    }

    /** A stored row, or null for anything fromKissj() would refuse. */
    public static function fromArray(mixed $row): ?self
    {
        try {
            return is_array($row) ? self::fromKissj($row, 'a stored registration') : null;
        } catch (ProgramDataException) {
            return null;
        }
    }

    /** @return Row what fromArray() reads back */
    public function toArray(): array
    {
        return [
            'status' => $this->status,
            'personalCode' => $this->personalCode,
            'entryCode' => $this->entryCode,
            'group' => $this->group === null ? null : [
                'kind' => $this->group->kind,
                'name' => $this->group->name,
                'leaderName' => $this->group->leaderName,
                'leaderPhone' => $this->group->leaderPhone,
            ],
            'deals' => array_map(
                static fn(Deal $deal): array => ['slug' => $deal->slug, 'name' => $deal->name, 'isDone' => $deal->done, 'url' => $deal->url],
                $this->deals,
            ),
        ];
    }

    /** @param array<mixed> $row */
    private static function code(array $row, string $key, string $where): ?string
    {
        $code = $row[$key] ?? null;
        if (!array_key_exists($key, $row) || ($code !== null && (!is_string($code) || $code === ''))) {
            throw self::unusable('participant', $key, $where);
        }

        return $code;
    }

    /** @param array<mixed> $row */
    private static function group(array $row, string $where): ?Group
    {
        $group = $row['group'] ?? null;
        if (!array_key_exists('group', $row) || ($group !== null && !is_array($group))) {
            throw self::unusable('participant', 'group', $where);
        }
        if ($group === null) {
            return null;
        }
        $kind = $group['kind'] ?? null;
        if ($kind !== 'troop' && $kind !== 'patrol') {
            throw self::unusable('group', 'kind', $where);
        }
        $name = $group['name'] ?? null;
        if (!is_string($name)) {
            throw self::unusable('group', 'name', $where);
        }
        $leaderName = self::typed($group, 'leaderName', $where);
        $leaderPhone = self::typed($group, 'leaderPhone', $where);

        // a leader types the name, and kissj's trim() keeps a non-breaking or other Unicode space:
        // a group without a name is no group, never a failed read for its members
        if (self::blank($name)) {
            return null;
        }

        return new Group($kind, $name, $leaderName, $leaderPhone);
    }

    /**
     * What the group's leader typed about themselves; blank is none.
     *
     * @param array<mixed> $group
     */
    private static function typed(array $group, string $key, string $where): ?string
    {
        $value = $group[$key] ?? null;
        if (!array_key_exists($key, $group) || ($value !== null && !is_string($value))) {
            throw self::unusable('group', $key, $where);
        }

        return $value === null || self::blank($value) ? null : $value;
    }

    /** @return list<Deal> */
    private static function deals(mixed $rows, string $where): array
    {
        if (!is_array($rows) || !array_is_list($rows)) {
            throw self::unusable('participant', 'list of deals', $where);
        }
        $deals = [];
        foreach ($rows as $row) {
            if (!is_array($row)) {
                throw new ProgramDataException(sprintf('kissj sent a deal that is not an object for %s', $where));
            }
            $slug = self::text($row, 'slug', 'deal', $where);
            $name = self::text($row, 'name', 'deal', $where);
            $done = $row['isDone'] ?? null;
            if (!is_bool($done)) {
                throw self::unusable('deal', 'isDone', $where);
            }
            $url = $row['url'] ?? null;
            // a screen renders it as a link: only an absolute web address may become one
            if (!array_key_exists('url', $row) || ($url !== null && (!is_string($url) || preg_match('#^https?://[^/\s]\S*$#iD', $url) !== 1))) {
                throw self::unusable('deal', 'url', $where);
            }
            // a slug names a deal's item on the checklist: a repeated one is dropped, never a failed read
            $deals[$slug] ??= new Deal($slug, $name, $done, $url);
        }

        return array_values($deals);
    }

    /**
     * A required text that is not blank.
     *
     * @param array<mixed> $row
     */
    private static function text(array $row, string $key, string $what, string $where): string
    {
        $text = $row[$key] ?? null;
        if (!is_string($text) || self::blank($text)) {
            throw self::unusable($what, $key, $where);
        }

        return $text;
    }

    private static function blank(string $text): bool
    {
        return preg_match('/\S/u', $text) !== 1;
    }

    private static function unusable(string $what, string $key, string $where): ProgramDataException
    {
        return new ProgramDataException(sprintf('kissj sent a %s without a usable %s for %s', $what, $key, $where));
    }
}
