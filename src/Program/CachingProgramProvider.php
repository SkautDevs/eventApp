<?php

declare(strict_types=1);

namespace App\Program;

use App\Cache\CacheEntry;
use App\Cache\FileCache;
use App\Telemetry\Collector;
use App\Telemetry\Tracer;
use App\Time\SystemClock;
use App\Time\Zone;
use Psr\Clock\ClockInterface;

/**
 * kissj's answers, kept on disk: the `list` entry (sections, programmes, the registration
 * window, the places and the subcamp names, from one list response) and one `session-…`
 * entry per device session (the participant, their role, their subcamp, their registration
 * and their programmes; the registration's codes and links are secrets, so FileCache's
 * owner-only file is the one place on disk that has them). A fresh entry is served without asking; an expired or missing one is fetched and rewritten; an expired one is served —
 * however old — when kissj fails, and the failure goes to Sentry instead of the reader.
 * Only a missing entry lets kissj's trouble through to the modules' notices. An entry of
 * the wrong shape (or a file that is not JSON or has no `fetchedAt`) counts as missing, and
 * a failed write is reported, not thrown.
 *
 * The `occupancy` entry follows two rules of its own: it is fresh for OCCUPANCY_TTL seconds
 * whatever $ttl is, and it is never served past them (read()'s $failedKey): free places
 * from a minute ago mislead, so while kissj fails or the breaker is open the read throws and
 * the screen shows no numbers. It is one entry for the whole event, so no write waits for its
 * lock or stops a fetch under way from being stored: the numbers may predate a write by those
 * seconds. And it is optional, so an error answered by its endpoint alone (an HTTP status, or
 * nonsense) is not kissj being down: only no answer at all opens the breaker. OCCUPANCY_FAILED_KEY
 * then tells the requests waiting for that fetch, which throw rather than ask in turn.
 *
 * Within a request the decorator memoises every resolved read (keyed by
 * `Freshness::generation()`) and remembers the inner provider's first failure, after which
 * an expired entry is served stale and a missing one rethrows that failure without asking
 * kissj again — so an outage costs one timeout per request however many entries a page
 * reads. Every read updates the request-scoped `Program\Freshness` (the oldest fetch time
 * served, and whether anything was stale), which the screen middleware resets per request.
 *
 * Across requests three more rules keep kissj from being asked by every request at once,
 * all kept as files beside the entries:
 * - single-flight per entry: `FileCache::tryLock()` takes a non-blocking `flock` on
 *   `<key>.lock`, and the holder fetches; another request that has an expired entry serves
 *   it as it is (`cache.result` `locked` — being refreshed, not stale, so no "naposledy
 *   načteno" — unless `kissj-down` exists, when the probe holding the lock may well fail
 *   too and the copy is marked stale), and one with nothing to show waits up to $lockWait
 *   seconds (12 s; kissj's own timeout is 10 s) via `waitLock()`, then serves the holder's
 *   fresh entry, rethrows if the holder failed meanwhile (without a timeout of its own), or
 *   fetches itself. A filesystem that cannot lock at all yields a no-op lock rather than
 *   "held", and the empty lock files accumulate, one per entry;
 * - a breaker: a failure writes the `kissj-down` entry, and for BREAKER_SECONDS (60) after
 *   it an expired entry is served stale without asking. A missing entry still asks — the
 *   breaker never turns a slow page into an empty one. A success deletes the marker. One
 *   participant's bad answer opens it for the whole event;
 * - a hidden failure reaches Sentry at most once per REPORT_SECONDS (5 minutes) across all
 *   requests, remembered in `kissj-reported`, which a success leaves alone — a flapping
 *   kissj would otherwise be reported on every flap.
 * Where the cache directory (`var/cache/`) cannot be written all three quietly do nothing,
 * and the provider behaves as it did without them.
 *
 * The pairing calls, the login exchange, the revoke, a programme's participants, the roles, the subcamp groups,
 * the unfinished deals and the enrolments are never cached (the last four and
 * the exchange are not asked for while kissj is known to be down, see getRoles()). A
 * register, unregister or swap that succeeds deletes the session's entry, the `occupancy`
 * entry and this request's memos of them, so the very next read — the redirect after the
 * write — asks kissj again. The session entry's delete first rewrites the entry's write marker (`written-<key>`, a random value,
 * WRITTEN_PREFIX) and then waits for the entry's lock, so a read that was already asking
 * kissj meanwhile does not store its answer from before the write (forgetChanged()).
 * A refusal changed nothing and keeps both, except `alreadyRegistered`/`notRegistered`/`conflict`
 * (STALE_REFUSALS: the cached participant is not what kissj holds, so the session entry
 * goes the same way, and the occupancy with it), `full` (the occupancy goes, the session
 * entry stays) and `notFound`/`closed`/`notPossible`/`started`/`open`/`conflict`
 * (STALE_LIST_REFUSALS: the cached list is out of date, so the `list` entry goes). `conflict`
 * is in both: the sheet offers a swap for every overlap it knows of
 * (Programs\SheetBuilder::swapFrom()), so one it did not foresee is a pick made elsewhere, or
 * a changed time or kind of programme. An outage keeps every entry.
 *
 * Installed by Kernel around KissjProgramProvider only: the stub's fixture files are
 * already a local copy.
 */
final class CachingProgramProvider implements ProgramProviderInterface
{
    /** sections, programmes, the registration window, the places and the subcamp names together, as one list response brings them */
    public const string LIST_KEY = 'list';

    /** every programme's capacity and enrolments, a list of `{id, capacity, enrolled}` in kissj's order */
    public const string OCCUPANCY_KEY = 'occupancy';

    /** when the occupancy read last failed with kissj up: its fetchedAt; a success keeps it */
    public const string OCCUPANCY_FAILED_KEY = 'occupancy-failed';

    /** seconds the occupancy is served without asking, and at all */
    public const int OCCUPANCY_TTL = 15;

    /** how long after a failure an expired entry is served without asking kissj */
    public const int BREAKER_SECONDS = 60;

    /**
     * refusals that prove the cached participant stale: kissj's list differs from ours, or may
     * (`conflict`, which the cached list may be to blame for as well)
     */
    private const array STALE_REFUSALS = ['alreadyRegistered', 'notRegistered', 'conflict'];

    /**
     * refusals that prove the cached list stale: the programme is gone (`notFound`), the
     * window is not what we show (`closed`), the programme became preregistered
     * (`notPossible`) or open (`open`), or its start (`started`), or a time or whether a
     * programme takes enrolment (`conflict`), is not what the sheet was drawn from; the codes
     * are those of contract 6.0, and `open` came with kissj's API 4.0.0
     */
    private const array STALE_LIST_REFUSALS = ['notFound', 'closed', 'notPossible', 'started', 'open', 'conflict'];

    /**
     * The prefix of an entry's write marker: a random value rewritten whenever the entry is
     * forgotten because kissj's answer changed (forgetChanged()). A fetch that saw another value
     * before it asked does not store its answer, which may predate the change.
     */
    public const string WRITTEN_PREFIX = 'written-';

    /** at most one report of a hidden failure per this many seconds */
    public const int REPORT_SECONDS = 300;

    /** the breaker's marker: its fetchedAt is the last failure */
    public const string DOWN_KEY = 'kissj-down';

    /** when a hidden failure was last reported: its fetchedAt; a success keeps it */
    public const string REPORTED_KEY = 'kissj-reported';

    /** @var \Closure(\Throwable): void */
    private readonly \Closure $report;

    /** @var array<string, array{generation: int, data: array<mixed>}> what this request already resolved */
    private array $memo = [];

    /**
     * @var array{generation: int, error: \Throwable, reported: bool}|null the inner provider's
     *      failure in this request: every later expired entry is served stale without asking
     *      again, so an outage costs one timeout per request however many entries a page reads
     */
    private ?array $failure = null;

    /**
     * @param int $ttl seconds an entry is served without asking; 0 asks every time
     * @param ClockInterface $clock the clock; tests pass a fixed one
     * @param (\Closure(\Throwable): void)|null $report where a hidden failure goes; Sentry by default
     * @param float $lockWait seconds a request with no entry waits for another one fetching it
     */
    public function __construct(
        private readonly ProgramProviderInterface $inner,
        private readonly FileCache $cache,
        private readonly Freshness $freshness,
        private readonly int $ttl,
        private readonly ClockInterface $clock = new SystemClock(),
        ?\Closure $report = null,
        private readonly float $lockWait = 12.0,
    ) {
        $this->report = $report ?? Collector::collect(...);
    }

    public function inner(): ProgramProviderInterface
    {
        return $this->inner;
    }

    /** The token is the device's access secret, so no filename carries it. */
    public static function sessionKey(string $sessionToken): string
    {
        return 'session-' . substr(hash('sha256', $sessionToken), 0, 32);
    }

    public function getPrograms(): array
    {
        return self::programmes($this->list()['programmes']);
    }

    public function getSections(): array
    {
        $sections = [];
        foreach ($this->list()['sections'] as $id => $row) {
            // the usable check in list(), or the fetch that built the rows from Sections
            \assert(is_array($row), 'the entry was checked as usable');
            // An entry this class wrote is keyed by the sections' ids. Every reader looks a
            // section up by a programme's integer sectionId, so a name could never be found.
            if (is_int($id)) {
                $sections[$id] = Section::fromArray($row);
            }
        }

        return $sections;
    }

    /** From the `list` entry; an entry written before places were cached has none. */
    public function getPlaces(): array
    {
        return Places::fromKissj($this->list()['places']);
    }

    public function getRegistrationWindow(): RegistrationWindow
    {
        $window = $this->list()['registration'];

        return new RegistrationWindow(self::instant($window['start']), self::instant($window['end']));
    }

    public function getParticipant(string $sessionToken): Participant
    {
        $key = self::sessionKey($sessionToken);
        try {
            $data = $this->read(
                $key,
                function () use ($sessionToken): array {
                    $participant = $this->inner->getParticipant($sessionToken);

                    return [
                        'id' => $participant->id,
                        'nickname' => $participant->nickname,
                        'programmes' => self::rows($participant->programmes),
                        'role' => $participant->role,
                        'subcamp' => $participant->subcamp,
                        'registration' => $participant->registration?->toArray(),
                    ];
                },
                // `role` came with contract 4.1: an entry without it has no role. `subcamp`
                // came with 4.2, and an entry written before it, without the key, is a miss:
                // read as "no subcamp" it would hide the reader's own subcamp's programmes
                // until it expired, so the participant is read again (`"subcamp": null` is a
                // participant without one, and a hit). `registration` came with 6.1 and an
                // entry without a whole one, its group's `leaderPhone` included, is a miss the
                // same way: kissj always sends it
                static fn(mixed $data): bool => is_array($data)
                    && is_int($data['id'] ?? null)
                    && array_key_exists('nickname', $data) && ($data['nickname'] === null || is_string($data['nickname']))
                    && is_array($data['programmes'] ?? null) && array_is_list($data['programmes'])
                    && self::programmeRows($data['programmes'])
                    && (!array_key_exists('role', $data) || $data['role'] === null || is_string($data['role']))
                    && array_key_exists('subcamp', $data) && ($data['subcamp'] === null || is_string($data['subcamp']))
                    && Registration::fromArray($data['registration'] ?? null) !== null,
            );
        } catch (SessionExpiredException $e) {
            // An answer, not an outage: a stale entry here would keep a device kissj no
            // longer knows logged in and marked.
            $this->forget($key);
            throw $e;
        }

        $id = $data['id'];
        $nickname = $data['nickname'];
        $role = $data['role'] ?? null;
        $subcamp = $data['subcamp'];
        // the usable check above, or the fetch that built the entry from a Participant
        \assert(
            is_int($id) && ($nickname === null || is_string($nickname)) && ($role === null || is_string($role)) && ($subcamp === null || is_string($subcamp)),
            'the entry was checked as usable',
        );

        return new Participant(
            $id,
            $nickname,
            self::programmes($data['programmes']),
            $role,
            $subcamp,
            Registration::fromArray($data['registration'] ?? null),
        );
    }

    /**
     * Never cached: an organiser sending to one programme wants who is registered now, and
     * a few calls a day from one browser cost nothing.
     */
    public function getParticipantIdsForProgramme(int $programmeId): array
    {
        return Tracer::span(
            'program.cache',
            'programme-participants',
            fn(): array => $this->inner->getParticipantIdsForProgramme($programmeId),
            ['cache.result' => 'bypass'],
        );
    }

    /**
     * Never cached, like a programme's participants: an organiser sending to a role wants
     * who holds it now, and a successful answer is not stored. It does not ask a kissj known
     * to be down, though: when this request already failed (its `failure`) or the breaker is
     * open (`kissj-down` younger than BREAKER_SECONDS) it throws ProgramUnavailableException
     * at once, so the admin page does not wait for one more timeout. Its own failure marks
     * neither: a kissj before contract 4.1 answers the roles with a 404, which must not make
     * the readers' pages stale.
     */
    public function getRoles(): array
    {
        return $this->uncachedRead('roles', fn(): array => $this->inner->getRoles());
    }

    /**
     * From the `list` entry (contract 4.3): code => name, in kissj's order. An entry written
     * before the names were cached has none.
     */
    public function getSubcampNames(): array
    {
        $names = [];
        foreach ($this->list()['subcamps'] as $row) {
            // the usable check in list(), or the fetch that built the rows
            \assert(is_array($row) && is_string($row['code'] ?? null) && is_string($row['name'] ?? null), 'the entry was checked as usable');
            $names[$row['code']] = $row['name'];
        }

        return $names;
    }

    /**
     * Never cached and guarded exactly as getRoles(): not asked while kissj is known to be
     * down, and its own failure (a kissj before contract 4.2 answers a 404) marks nothing.
     */
    public function getSubcampGroups(): array
    {
        return $this->uncachedRead('subcamps', fn(): array => $this->inner->getSubcampGroups());
    }

    /** Never cached and guarded exactly as getRoles(): a reminder goes to who has not finished the deal now. */
    public function getPendingDeals(): array
    {
        return $this->uncachedRead('deals', fn(): array => $this->inner->getPendingDeals());
    }

    /** Never cached and guarded exactly as getRoles(): a reminder goes to who has programmes to pick now. */
    public function getEnrolments(): array
    {
        return $this->uncachedRead('enrolments', fn(): array => $this->inner->getEnrolments());
    }

    /**
     * A read that is never cached (getRoles(), getSubcampGroups(), getPendingDeals(),
     * getEnrolments()), passed through unless kissj is known to be down.
     *
     * @template T
     * @param string $what the span description, and what the outage's message says was not asked for
     * @param \Closure(): T $call
     * @return T
     */
    private function uncachedRead(string $what, \Closure $call): mixed
    {
        if ($this->knownDown()) {
            throw new ProgramUnavailableException(sprintf('kissj is marked down: the %s were not asked for', $what));
        }

        return Tracer::span('program.cache', $what, $call, ['cache.result' => 'bypass']);
    }

    /** An entry of its own, fresh for OCCUPANCY_TTL seconds and never served past them. */
    public function getOccupancy(): array
    {
        $rows = $this->read(
            self::OCCUPANCY_KEY,
            function (): array {
                $rows = [];
                foreach ($this->inner->getOccupancy() as $id => $occupancy) {
                    $rows[] = ['id' => $id, 'capacity' => $occupancy->capacity, 'enrolled' => $occupancy->enrolled];
                }

                return $rows;
            },
            static fn(mixed $data): bool => is_array($data) && array_is_list($data)
                && array_all($data, static fn(mixed $row): bool => is_array($row)
                    && is_int($row['id'] ?? null) && is_int($row['capacity'] ?? null) && is_int($row['enrolled'] ?? null)),
            self::OCCUPANCY_TTL,
            self::OCCUPANCY_FAILED_KEY,
        );
        $occupancy = [];
        foreach ($rows as $row) {
            // the usable check above, or the fetch that built the rows
            \assert(
                is_array($row) && is_int($row['id'] ?? null) && is_int($row['capacity'] ?? null) && is_int($row['enrolled'] ?? null),
                'the entry was checked as usable',
            );
            $occupancy[$row['id']] = new Occupancy($row['capacity'], $row['enrolled']);
        }

        return $occupancy;
    }

    /** A pairing is a conversation with kissj: every start reaches it. */
    public function startPairing(string $deviceId): Pairing
    {
        return $this->inner->startPairing($deviceId);
    }

    /** Every poll reaches kissj: an approval is collected once and never again. */
    public function pollPairing(string $deviceCode): PairingPoll
    {
        return $this->inner->pollPairing($deviceCode);
    }

    /**
     * Never cached, and never sent while kissj is known to be down (knownDown()): the token
     * works once, so it is kept for a later tap rather than spent on a call that may time
     * out. Its own failure marks nothing, as a pairing's does not.
     */
    public function exchangeLogin(#[\SensitiveParameter] string $loginToken): PairingPoll
    {
        if ($this->knownDown()) {
            throw new ProgramUnavailableException('kissj is marked down: the login exchange was not sent');
        }

        return $this->inner->exchangeLogin($loginToken);
    }

    /** Whether this request already failed to reach kissj, or the breaker is open. */
    private function knownDown(): bool
    {
        return ($this->failure !== null && $this->failure['generation'] === $this->freshness->generation())
            || $this->breakerOpen($this->clock->now());
    }

    public function register(string $sessionToken, int $programmeId): void
    {
        $this->write($sessionToken, fn() => $this->inner->register($sessionToken, $programmeId));
    }

    public function unregister(string $sessionToken, int $programmeId): void
    {
        $this->write($sessionToken, fn() => $this->inner->unregister($sessionToken, $programmeId));
    }

    public function swap(string $sessionToken, int $programmeId, array $withdrawFrom): void
    {
        $this->write($sessionToken, fn() => $this->inner->swap($sessionToken, $programmeId, $withdrawFrom));
    }

    /** The session ends whatever kissj answers, so its entry and memo go either way. */
    public function revokeSession(string $sessionToken): void
    {
        try {
            $this->inner->revokeSession($sessionToken);
        } finally {
            $this->forget(self::sessionKey($sessionToken));
        }
    }

    /**
     * A write passes through. Its success changes the participant's programmes and the free
     * places, so both entries and this request's memos go and the next read asks kissj; a refusal changed
     * nothing and keeps both — except STALE_REFUSALS, which say the cached participant is not
     * what kissj holds, so both go too, STALE_LIST_REFUSALS, which say the same of the
     * programme list, so the list goes, and full, which says it of the occupancy alone; a session kissj no longer knows
     * goes as on a read. An outage keeps the entry: whether the write landed is unknown,
     * and the entry expires anyway.
     *
     * @param \Closure(): void $call
     */
    private function write(string $sessionToken, \Closure $call): void
    {
        $key = self::sessionKey($sessionToken);
        try {
            $call();
        } catch (SessionExpiredException $e) {
            $this->forget($key);
            throw $e;
        } catch (RegistrationRefusedException $e) {
            if (in_array($e->refusal, self::STALE_REFUSALS, true)) {
                $this->forgetChanged($key);
                $this->forget(self::OCCUPANCY_KEY);
            }
            if ($e->refusal === 'full') {
                $this->forget(self::OCCUPANCY_KEY);
            }
            if (in_array($e->refusal, self::STALE_LIST_REFUSALS, true)) {
                $this->forgetChanged(self::LIST_KEY);
            }
            throw $e;
        }
        $this->forgetChanged($key);
        // everybody's entry: not forgetChanged(), which would wait for a reader's fetch
        $this->forget(self::OCCUPANCY_KEY);
    }

    /** Drops an entry and this request's memo of it. */
    private function forget(string $key): void
    {
        $this->cache->delete($key);
        unset($this->memo[$key]);
    }

    /**
     * forget(), for an entry whose answer kissj has just changed, so that no read stores an
     * answer from before the change. Another request may be reading the same entry right
     * now, with kissj's answer from before the write in hand: the write marker, rewritten
     * first, stops it from storing that answer if it has not checked the marker yet
     * (resolve()), and the entry's lock — which that read holds while it checks and stores
     * — makes the delete wait for one that already has. A session that ended (a revoke, an
     * expiry) needs none of it: nobody reads its entry again.
     */
    private function forgetChanged(string $key): void
    {
        try {
            $this->cache->set(self::WRITTEN_PREFIX . $key, bin2hex(random_bytes(8)));
        } catch (\RuntimeException) {
            // an unwritable cache stores nothing either
        }
        $release = $this->cache->waitLock($key, $this->lockWait);
        try {
            $this->forget($key);
        } finally {
            $release();
        }
    }

    /** The entry's write marker (forgetChanged()), or null while it has never been forgotten. */
    private function writeMark(string $key): ?string
    {
        $data = $this->cache->get(self::WRITTEN_PREFIX . $key)?->data;

        return is_string($data) ? $data : null;
    }

    /** A stored window end, written by this class as DATE_ATOM or null, in Europe/Prague. */
    private static function instant(?string $atom): ?\DateTimeImmutable
    {
        if ($atom === null) {
            return null;
        }
        $parsed = \DateTimeImmutable::createFromFormat(\DATE_ATOM, $atom);
        \assert($parsed !== false, 'the list entry was checked as usable');

        return $parsed->setTimezone(Zone::prague());
    }

    /** Whether a stored window end is null or a DATE_ATOM instant. */
    private static function storedInstant(mixed $value): bool
    {
        return $value === null || (is_string($value) && \DateTimeImmutable::createFromFormat(\DATE_ATOM, $value) !== false);
    }

    /**
     * A stored entry keeps the programmes as their rows (Programme::toArray()) and the
     * sections as theirs (Section::toArray()), keyed by id: the JSON the release before
     * the objects wrote.
     *
     * @param list<Programme> $programmes
     * @return list<array<string, mixed>>
     */
    private static function rows(array $programmes): array
    {
        return array_map(static fn(Programme $programme): array => $programme->toArray(), $programmes);
    }

    /**
     * The stored rows as programmes; the entry's shape check made sure every one is one.
     *
     * @return list<Programme>
     */
    private static function programmes(mixed $rows): array
    {
        \assert(is_array($rows), 'the entry was checked as usable');
        $programmes = [];
        foreach ($rows as $row) {
            $programme = is_array($row) ? Programme::fromArray($row) : null;
            \assert($programme !== null, 'the entry was checked as usable');
            $programmes[] = $programme;
        }

        return $programmes;
    }

    /**
     * Whether every stored row is a programme: an entry in which one is not has the wrong
     * shape, which counts as missing.
     *
     * @param array<mixed> $rows
     */
    private static function programmeRows(array $rows): bool
    {
        return array_all($rows, static fn(mixed $row): bool => is_array($row) && Programme::fromArray($row) !== null);
    }

    /**
     * The `places` key came with contract 3.1 and `subcamps` with 4.3: an entry written
     * before either, without the key, stays usable and has none, so a stale copy served
     * during an outage still shows the programme. A `places` that is there must be a list of
     * rows (Place::toArray()), a `subcamps` a list of `{code, name}` strings, kissj's order.
     * A section row must have its `required`: an entry without it is missing.
     *
     * @return array{sections: array<mixed>, programmes: mixed, registration: array{start: ?string, end: ?string}, places: array<mixed>, subcamps: array<mixed>}
     */
    private function list(): array
    {
        $list = $this->read(
            self::LIST_KEY,
            // the inner provider memoises its list response: one HTTP request for all five
            function (): array {
                $sections = $this->inner->getSections();
                $programmes = $this->inner->getPrograms();
                $window = $this->inner->getRegistrationWindow();
                $places = $this->inner->getPlaces();
                $subcamps = $this->inner->getSubcampNames();

                return [
                    'sections' => array_map(static fn(Section $section): array => $section->toArray(), $sections),
                    'programmes' => self::rows($programmes),
                    'registration' => ['start' => $window->start?->format(\DATE_ATOM), 'end' => $window->end?->format(\DATE_ATOM)],
                    'places' => array_values(array_map(static fn(Place $place): array => $place->toArray(), $places)),
                    // a list, not an object: a code that looks like a number stays a string
                    'subcamps' => array_map(
                        static fn(string|int $code, string $name): array => ['code' => (string) $code, 'name' => $name],
                        array_keys($subcamps),
                        array_values($subcamps),
                    ),
                ];
            },
            static fn(mixed $data): bool => is_array($data)
                && is_array($data['sections'] ?? null)
                && array_all($data['sections'], static fn(mixed $row): bool => is_array($row) && is_bool($row['required'] ?? null))
                && is_array($data['programmes'] ?? null) && self::programmeRows($data['programmes'])
                && is_array($data['registration'] ?? null)
                && array_key_exists('start', $data['registration']) && self::storedInstant($data['registration']['start'])
                && array_key_exists('end', $data['registration']) && self::storedInstant($data['registration']['end'])
                && (!array_key_exists('places', $data) || (
                    is_array($data['places']) && array_is_list($data['places'])
                    && array_all($data['places'], static fn(mixed $row): bool => is_array($row))
                ))
                && (!array_key_exists('subcamps', $data) || (
                    is_array($data['subcamps']) && array_is_list($data['subcamps'])
                    && array_all($data['subcamps'], static fn(mixed $row): bool => is_array($row)
                        && is_string($row['code'] ?? null) && is_string($row['name'] ?? null))
                )),
        );
        $sections = $list['sections'];
        $registration = $list['registration'];
        // the usable check above, or the fetch that built exactly this shape
        \assert(is_array($sections) && is_array($registration), 'the entry was checked as usable');
        $start = $registration['start'];
        $end = $registration['end'];
        // the usable check above (storedInstant()), or the fetch's DATE_ATOM or null
        \assert(($start === null || is_string($start)) && ($end === null || is_string($end)), 'the entry was checked as usable');

        return [
            'sections' => $sections,
            'programmes' => $list['programmes'],
            'registration' => ['start' => $start, 'end' => $end],
            // the usable check above lets an entry without places through
            'places' => is_array($list['places'] ?? null) ? $list['places'] : [],
            // and one without subcamp names
            'subcamps' => is_array($list['subcamps'] ?? null) ? $list['subcamps'] : [],
        ];
    }

    /**
     * @param \Closure(): array<mixed> $fetch the inner call
     * @param \Closure(mixed): bool $usable whether a stored entry has the shape this key promises
     * @param int|null $ttl seconds the entry is fresh; null: the provider's $ttl
     * @param string|null $failedKey given for an optional read, one the screen does without: an
     *        expired entry then counts as missing, an open breaker throws, and a failure kissj
     *        answered with is marked under this key instead of as an outage
     *
     * @return array<mixed>
     */
    private function read(string $key, \Closure $fetch, \Closure $usable, ?int $ttl = null, ?string $failedKey = null): array
    {
        $memo = $this->memo[$key] ?? null;
        if ($memo !== null && $memo['generation'] === $this->freshness->generation()) {
            return $memo['data'];
        }

        $outcome = Tracer::span('program.cache', $key, fn(): array => $this->resolve($key, $fetch, $usable, $ttl ?? $this->ttl, $failedKey), [
            Tracer::FROM_RESULT => static fn(array $outcome): array => array_filter(
                ['cache.result' => $outcome['result'], 'cache.age' => $outcome['age']],
                static fn(mixed $value): bool => $value !== null,
            ),
        ]);
        $this->freshness->note($outcome['fetchedAt'], $outcome['stale']);
        $this->memo[$key] = ['generation' => $this->freshness->generation(), 'data' => $outcome['data']];

        return $outcome['data'];
    }

    /**
     * @param \Closure(): array<mixed> $fetch
     * @param \Closure(mixed): bool $usable
     *
     * @return array{data: array<mixed>, result: 'hit'|'miss'|'stale'|'locked', age: ?int, fetchedAt: \DateTimeImmutable, stale: bool}
     */
    private function resolve(string $key, \Closure $fetch, \Closure $usable, int $ttl, ?string $failedKey): array
    {
        $now = $this->clock->now();
        $freshFor = $failedKey === null ? null : $ttl;
        $entry = $this->usableEntry($key, $usable, $freshFor);
        if ($entry !== null && $entry->isFresh($ttl, $now)) {
            return self::served($entry, 'hit', $now);
        }

        $generation = $this->freshness->generation();
        if ($this->failure !== null && $this->failure['generation'] === $generation) {
            return $this->fallBack($entry, $now);
        }

        // kissj failed moments ago, in this request or another: an entry that exists is
        // served as it is rather than costing this request a timeout too. A missing one asks.
        if ($entry !== null && $this->breakerOpen($now)) {
            return self::served($entry, 'stale', $now);
        }
        // unless the read is optional: it is not worth the timeout
        if ($failedKey !== null && $this->breakerOpen($now)) {
            throw new ProgramUnavailableException(sprintf('kissj is marked down: the %s was not asked for', $key));
        }

        $release = $this->cache->tryLock($key);
        $waitedSince = null;
        if ($release === null) {
            // Another request is fetching this very entry right now. While kissj is marked
            // down that probe may well fail too, so the copy is as old as any stale one.
            if ($entry !== null) {
                return self::served($entry, 'locked', $now, stale: $this->cache->get(self::DOWN_KEY) !== null);
            }
            $waitedSince = $this->clock->now();
            $release = $this->cache->waitLock($key, $this->lockWait);
        }

        try {
            $current = $this->usableEntry($key, $usable, $freshFor);
            // the request we waited for, or one that finished between our read and our lock
            // (only a request with no entry waits, so after a wait any entry is the holder's)
            if ($current !== null && ($waitedSince !== null || $current->isFresh($ttl, $now))) {
                return self::served($current, 'hit', $now);
            }
            // the request we waited for failed: one timeout per cold entry, not one per waiter
            if ($waitedSince !== null && $failedKey !== null && $this->failedSince($waitedSince, $failedKey)) {
                throw new ProgramUnavailableException(sprintf('The %s failed for the request this one waited for', $key));
            }
            if ($waitedSince !== null && $this->failedSince($waitedSince, self::DOWN_KEY)) {
                $this->failure = [
                    'generation' => $generation,
                    'error' => new ProgramUnavailableException('kissj failed for the request this one waited for'),
                    'reported' => false,
                ];

                return $this->fallBack($current, $now);
            }

            // taken before kissj is asked: a forgetChanged() after this point means kissj may have
            // answered from before the change, and the answer is then served but not stored
            $mark = $this->writeMark($key);
            try {
                $data = $fetch();
            } catch (ProgramUnavailableException|ProgramDataException $e) {
                // SessionExpiredException is an answer and passes by without tripping this
                if ($failedKey !== null && self::answered($e)) {
                    $this->mark($failedKey);
                    throw $e;
                }
                $this->failure = ['generation' => $generation, 'error' => $e, 'reported' => false];
                $this->mark(self::DOWN_KEY);

                return $this->fallBack($current ?? $entry, $now);
            }

            $this->cache->delete(self::DOWN_KEY);
            if ($this->writeMark($key) === $mark) {
                try {
                    $this->cache->set($key, $data);
                } catch (\RuntimeException $e) {
                    // the reader has the fresh answer; only the next request pays for the lost write
                    ($this->report)($e);
                }
            }

            return ['data' => $data, 'result' => 'miss', 'age' => null, 'fetchedAt' => $now, 'stale' => false];
        } finally {
            $release();
        }
    }

    /**
     * The stored entry, or null for a missing one and one of the wrong shape.
     *
     * @param \Closure(mixed): bool $usable
     * @param int|null $freshFor when given, an entry older than this many seconds is null too,
     *                           by the clock of this moment: a wait for the lock takes time
     */
    private function usableEntry(string $key, \Closure $usable, ?int $freshFor): ?CacheEntry
    {
        $entry = $this->cache->get($key);
        if ($entry === null || !$usable($entry->data)) {
            return null;
        }

        return $freshFor === null || $entry->isFresh($freshFor, $this->clock->now()) ? $entry : null;
    }

    private function breakerOpen(\DateTimeImmutable $now): bool
    {
        return self::within($this->cache->get(self::DOWN_KEY), $now, self::BREAKER_SECONDS);
    }

    /** Whether a failure was marked at or after $since (whole seconds, as the marker keeps them). */
    private function failedSince(\DateTimeImmutable $since, string $marker): bool
    {
        $down = $this->cache->get($marker);

        return $down !== null && $down->fetchedAt->getTimestamp() >= $since->getTimestamp();
    }

    /** Whether kissj did answer, only with an error or nonsense: its endpoint fails, not kissj. */
    private static function answered(ProgramUnavailableException|ProgramDataException $e): bool
    {
        return $e instanceof ProgramDataException || ($e instanceof KissjTransferException && $e->status !== null);
    }

    /** Writes a failure's marker: DOWN_KEY or an optional read's own. */
    private function mark(string $key): void
    {
        try {
            $this->cache->set($key, null);
        } catch (\RuntimeException) {
            // an unwritable cache directory: the breaker simply stays shut
        }
    }

    /** At most one report of a hidden kissj failure per REPORT_SECONDS across all requests. */
    private function mayReport(\DateTimeImmutable $now): bool
    {
        if (self::within($this->cache->get(self::REPORTED_KEY), $now, self::REPORT_SECONDS)) {
            return false;
        }
        try {
            $this->cache->set(self::REPORTED_KEY, null);
        } catch (\RuntimeException) {
            // unwritable: every request reports, as before the throttle
        }

        return true;
    }

    /** Whether a marker entry was written less than $seconds before $now (a future one counts as not). */
    private static function within(?CacheEntry $marker, \DateTimeImmutable $now, int $seconds): bool
    {
        $age = $marker?->ageAt($now);

        return $age !== null && $age >= 0 && $age < $seconds;
    }

    /**
     * After this request's failure: the expired entry, however old, or the failure itself.
     * It reaches Sentry at most once per request and once per REPORT_SECONDS overall, and only when an entry hid it — a rethrown one is the module's
     * notice.
     *
     * @return array{data: array<mixed>, result: 'stale', age: int, fetchedAt: \DateTimeImmutable, stale: bool}
     */
    private function fallBack(?CacheEntry $entry, \DateTimeImmutable $now): array
    {
        \assert($this->failure !== null);
        if ($entry === null) {
            throw $this->failure['error'];
        }
        if (!$this->failure['reported']) {
            $this->failure['reported'] = true;
            if ($this->mayReport($now)) {
                ($this->report)($this->failure['error']);
            }
        }

        return self::served($entry, 'stale', $now);
    }

    /**
     * @template R of 'hit'|'stale'|'locked'
     *
     * @param R $result
     * @param bool|null $stale whether the reader is told it is an old copy; by default exactly when the result is `stale`
     *
     * @return array{data: array<mixed>, result: R, age: int, fetchedAt: \DateTimeImmutable, stale: bool}
     */
    private static function served(CacheEntry $entry, string $result, \DateTimeImmutable $now, ?bool $stale = null): array
    {
        $data = $entry->data;
        // every entry served came through usableEntry(), and every usable check asks for an array
        \assert(is_array($data));

        return [
            'data' => $data,
            'result' => $result,
            'age' => $entry->ageAt($now),
            'fetchedAt' => $entry->fetchedAt,
            'stale' => $stale ?? $result === 'stale',
        ];
    }
}
