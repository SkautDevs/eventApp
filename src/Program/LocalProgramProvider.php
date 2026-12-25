<?php

declare(strict_types=1);

namespace App\Program;

use App\Time\SystemClock;
use Psr\Clock\ClockInterface;

/**
 * The `local` programme source: an event's own fixture files under events/<slug>/fixtures/,
 * answering as kissj would, with no network. Dev and every test read it.
 *
 * - programs.json and sections.json are the programme list; a section row may carry
 *   `isRequired` as kissj's do (no key: not required), and a programme row `open` (no key:
 *   not open). registration.json is the registration window (`{"start": DATE_ATOM|null, "end": …}`, no file: no window).
 * - places.json is kissj's own `places` list (contract 3.1), like sections.json; no file:
 *   no places.
 * - occupancy.json gives programmes their places (`{"10": {"capacity": 30, "enrolled": 22}}`,
 *   no file: no places are known and nothing is full). `enrolled` counts registered.json's own
 *   registrations already; the ones made in the app are added to it, and the fixture's own that
 *   the reader withdrew are taken off, never below 0. A row without the two counts, and one of
 *   an auto-enrolled, open or unknown programme, is left out.
 * - registered.json maps a participant id to their programme ids (`{"1": [3, 5]}`) and
 *   participants.json an id to a nickname (no file: no nicknames). Every event's fixture
 *   participant is id 1, and an event without registered.json has participant 1 with
 *   nothing registered.
 * - roles.json maps a role code to its participant ids (`{"ist": [1, 2], "tl": [3]}`, no
 *   file: no roles), as kissj's roles endpoint lists them (contract 4.1); a participant's
 *   role is the first role listing them. A row that is not a code with a list of integers
 *   is left out.
 * - subcamps.json lists the event's subcamps in order, each with its Czech name and its
 *   participant ids (`[{"code": "orange", "name": "Oranžový", "participantIds": [2, 3]}]`,
 *   no file: no subcamps); it serves both the names (contract 4.3) and the groups (4.2,
 *   without the subcamps nobody is in), and a participant's subcamp is the first entry
 *   listing them. An entry without a code is left out, one without a name is named by its
 *   code, and one without a list of integer ids lists nobody. programs.json rows may carry
 *   `targetRoles` and `targetSubcamps`.
 * - registrations.json maps a participant id to their registration in kissj's session shape
 *   (`{"1": {"status": "paid", "personalCode": …, "entryCode": …, "group": …, "deals": […]}}`,
 *   contract 6.1); a participant without a row, or with one kissj could not have sent, has no
 *   registration. The unfinished deals are read from it, and the enrolments list its paid
 *   participants (no file: nobody's status is known, and they list everybody).
 * - A pairing is approved on the first poll, with a fresh token each time:
 *   `stub-<participant id>-<16 hex>`. The token is all the stub needs to know who asks. A
 *   login address's token is approved the same way, whatever it is, unless it is 64 zeros,
 *   which have expired.
 * - Registrations made in the app and revoked tokens are kept in
 *   `<stateDir>/<slug>.json` (`{"registrations": {"1": [1, 2]}, "revoked": [...]}`), so they
 *   survive the request. Every write locks the file; a file that is not valid JSON, as a
 *   reader may catch it half-written, counts as empty. A state file that cannot be written
 *   is a LocalStateException, which callers treat as an outage. An optional `"full": [1, 2]`
 *   there lists the programmes a register is refused for as kissj refuses a full one
 *   (`full`); nothing in the app writes it, a test or a developer does.
 * - Writes follow kissj's order of checks (contract 6.0): the session, `closed` (never
 *   for a register or unregister of an open programme), `notFound`, `notPossible`, `started` by
 *   this class's clock, `alreadyRegistered` or `notRegistered`, `conflict` (an overlap of two programmes that take
 *   enrolment, of which one is held), `full`. Its `notPaid`, `wrongRole` and `wrongSubcamp` are not played.
 * - As in kissj, a preregistered programme is in no participant's list: it belongs to a
 *   role, which the app does not know.
 *
 * The state file as state() reads it; each participant's list is checked where it is used.
 *
 * @phpstan-type State array{registrations: array<mixed>, revoked: list<string>, full: list<int>}
 */
final class LocalProgramProvider implements ProgramProviderInterface
{
    private const string USER_CODE = '483291';

    private const string VERIFICATION_URL = 'https://kissj.example/pairing';

    private const string TOKEN_PATTERN = '/^stub-(\d+)-[0-9a-f]{16}$/';

    /** @var array<string, array<mixed>> decoded fixtures, kept for the life of the request */
    private array $decoded = [];

    /** @var list<Programme>|null */
    private ?array $programs = null;

    public function __construct(
        private readonly string $fixturesDir,
        private readonly string $stateDir,
        private readonly ClockInterface $clock = new SystemClock(),
    ) {}

    /** Every row of programs.json that is a programme; one without an integer id is left out. */
    public function getPrograms(): array
    {
        if ($this->programs === null) {
            $this->programs = [];
            foreach ($this->readJson('programs.json') as $row) {
                $programme = is_array($row) ? Programme::fromArray($row) : null;
                if ($programme !== null) {
                    $this->programs[] = $programme;
                }
            }
        }

        return $this->programs;
    }

    /**
     * fixtures/sections.json is kissj's own `sections` list, so it goes through the same
     * mapping — and a fixture that would fail against kissj fails here too, but for a missing
     * `isRequired`, which is false.
     */
    public function getSections(): array
    {
        return Sections::fromKissj(array_map(
            static fn(mixed $row): mixed => is_array($row) ? $row + ['isRequired' => false] : $row,
            $this->readJson('sections.json'),
        ));
    }

    /** fixtures/places.json is kissj's own `places` list, read by the same lenient mapping. */
    public function getPlaces(): array
    {
        return Places::fromKissj($this->readJson('places.json'));
    }

    public function getRegistrationWindow(): RegistrationWindow
    {
        $window = $this->readJson('registration.json');

        return new RegistrationWindow(self::instant($window['start'] ?? null), self::instant($window['end'] ?? null));
    }

    public function getParticipant(string $sessionToken): Participant
    {
        $id = $this->participantId($sessionToken);
        $nickname = $this->readJson('participants.json')[(string) $id] ?? null;
        $ids = $this->registrations($this->readState())[$id] ?? [];

        return new Participant(
            $id,
            is_string($nickname) ? $nickname : null,
            array_values(array_filter(
                $this->getPrograms(),
                static fn(Programme $program): bool => in_array($program->id, $ids, true),
            )),
            $this->roleOf($id),
            $this->subcampOf($id),
            $this->registrationRows()[$id] ?? null,
        );
    }

    /** The first role of roles.json listing the participant. */
    private function roleOf(int $id): ?string
    {
        return array_find($this->getRoles(), static fn(RoleGroup $group): bool => in_array($id, $group->participantIds, true))?->role;
    }

    /** The first subcamp of subcamps.json listing the participant. */
    private function subcampOf(int $id): ?string
    {
        return array_find($this->getSubcampGroups(), static fn(SubcampGroup $group): bool => in_array($id, $group->participantIds, true))?->subcamp;
    }

    /** @return array<int, Registration> registrations.json's usable rows, keyed by participant id, in its order */
    private function registrationRows(): array
    {
        $registrations = [];
        foreach ($this->readJson('registrations.json') as $id => $row) {
            $registration = Registration::fromArray($row);
            if (is_int($id) && $registration !== null) {
                $registrations[$id] = $registration;
            }
        }

        return $registrations;
    }

    public function getParticipantIdsForProgramme(int $programmeId): array
    {
        $ids = [];
        foreach ($this->registrations($this->readState()) as $participantId => $programmeIds) {
            if (in_array($programmeId, $programmeIds, true)) {
                $ids[] = $participantId;
            }
        }

        return $ids;
    }

    /** roles.json in its order; a participant listed twice in a role is there once. */
    public function getRoles(): array
    {
        $file = $this->readJson('roles.json');
        // a JSON array instead of an object names no role codes at all
        if (array_is_list($file)) {
            return [];
        }
        $groups = [];
        foreach ($file as $role => $ids) {
            // a code that looks like a number is an integer key once decoded: still a code
            $role = (string) $role;
            if ($role === '' || !is_array($ids) || !array_is_list($ids) || !array_all($ids, static fn(mixed $id): bool => is_int($id))) {
                continue;
            }
            /** @var list<int> $ids */
            $groups[] = new RoleGroup($role, array_values(array_unique($ids)));
        }

        return $groups;
    }

    /** subcamps.json in its order; a code listed twice keeps its first name. */
    public function getSubcampNames(): array
    {
        $names = [];
        foreach ($this->subcamps() as [$code, $name]) {
            $names[$code] ??= $name;
        }

        return $names;
    }

    /**
     * subcamps.json in its order; a participant listed twice in a subcamp is there once, and
     * a subcamp nobody is in is left out, as kissj leaves it out.
     */
    public function getSubcampGroups(): array
    {
        $groups = [];
        foreach ($this->subcamps() as [$code, , $ids]) {
            if ($ids !== []) {
                $groups[] = new SubcampGroup($code, $ids);
            }
        }

        return $groups;
    }

    /** The deals of registrations.json in the order they first appear there, ids ascending as kissj's. */
    public function getPendingDeals(): array
    {
        $names = [];
        $pending = [];
        foreach ($this->registrationRows() as $id => $registration) {
            foreach ($registration->deals as $deal) {
                $names[$deal->slug] ??= $deal->name;
                $pending[$deal->slug] ??= [];
                if (!$deal->done) {
                    $pending[$deal->slug][] = $id;
                }
            }
        }
        $groups = [];
        foreach ($pending as $slug => $ids) {
            $ids = array_values(array_unique($ids));
            sort($ids);
            // a slug that looks like a number is an integer key here: still a slug
            $groups[] = new DealGroup((string) $slug, $names[$slug], $ids);
        }

        return $groups;
    }

    /** The participants registrations.json says have paid, or everybody without that file, ids ascending as kissj's. */
    public function getEnrolments(): array
    {
        $statuses = $this->readJson('registrations.json') === []
            ? null
            : array_map(static fn(Registration $registration): string => $registration->status, $this->registrationRows());
        $registrations = $this->registrations($this->readState());
        // participant 1 exists in every event, as participantId() has it
        $registrations[1] ??= [];
        // a paid participant with no programme is listed too, as kissj lists one
        $registrations += array_fill_keys(array_keys($statuses ?? []), []);
        ksort($registrations);
        $programmes = array_column($this->getPrograms(), 'id');

        $enrolments = [];
        foreach ($registrations as $id => $programmeIds) {
            if ($statuses !== null && ($statuses[$id] ?? null) !== 'paid') {
                continue;
            }
            $held = array_values(array_unique(array_intersect($programmeIds, $programmes)));
            sort($held);
            $enrolments[] = new ParticipantEnrolment($id, $this->roleOf($id), $this->subcampOf($id), $held);
        }

        return $enrolments;
    }

    public function getOccupancy(): array
    {
        return $this->occupancy($this->readState());
    }

    /**
     * occupancy.json, moved by what the app changed against registered.json.
     *
     * @param State $state
     * @return array<int, Occupancy> keyed by programme id, in programs.json's order
     */
    private function occupancy(array $state): array
    {
        $file = $this->readJson('occupancy.json');
        if ($file === []) {
            return [];
        }
        $before = array_count_values(array_merge(...$this->registrations(self::state(''))));
        $now = array_count_values(array_merge(...$this->registrations($state)));

        $occupancy = [];
        foreach ($this->getPrograms() as $programme) {
            $row = $file[$programme->id] ?? null;
            $capacity = is_array($row) ? ($row['capacity'] ?? null) : null;
            $enrolled = is_array($row) ? ($row['enrolled'] ?? null) : null;
            if (!$programme->takesEnrolment() || !is_int($capacity) || $capacity < 0 || !is_int($enrolled) || $enrolled < 0) {
                continue;
            }
            $moved = ($now[$programme->id] ?? 0) - ($before[$programme->id] ?? 0);
            $occupancy[$programme->id] = new Occupancy($capacity, max(0, $enrolled + $moved));
        }

        return $occupancy;
    }

    /**
     * The entries of subcamps.json that have a code: each with its name (the code when it has
     * none) and its ids (none unless a list of integers).
     *
     * @return list<array{string, string, list<int>}>
     */
    private function subcamps(): array
    {
        $file = $this->readJson('subcamps.json');
        if (!array_is_list($file)) {
            return [];
        }
        $subcamps = [];
        foreach ($file as $row) {
            $code = is_array($row) ? ($row['code'] ?? null) : null;
            if (!is_array($row) || !is_string($code) || $code === '') {
                continue;
            }
            $name = $row['name'] ?? null;
            $ids = $row['participantIds'] ?? null;
            $ids = is_array($ids) && array_is_list($ids) && array_all($ids, static fn(mixed $id): bool => is_int($id)) ? $ids : [];
            /** @var list<int> $ids */
            $subcamps[] = [$code, is_string($name) && $name !== '' ? $name : $code, array_values(array_unique($ids))];
        }

        return $subcamps;
    }

    public function startPairing(string $deviceId): Pairing
    {
        return new Pairing(
            substr(hash('sha256', 'pairing:' . $deviceId), 0, 32),
            self::USER_CODE,
            self::VERIFICATION_URL,
            $this->clock->now()->modify('+1 hour'),
            5,
        );
    }

    /**
     * Approved at once, as the fixture participant. A fresh token on every approval, so a
     * token revoked by a logout never stands in the way of the next pairing.
     */
    public function pollPairing(string $deviceCode): PairingPoll
    {
        return preg_match('/^[0-9a-f]{32}$/', $deviceCode) === 1 ? $this->approval() : new PairingPoll(PairingStatus::Expired);
    }

    /** Any well-formed token is approved, as the fixture participant; 64 zeros have expired. */
    public function exchangeLogin(#[\SensitiveParameter] string $loginToken): PairingPoll
    {
        return preg_match('/^(?!0{64}\z)[0-9a-f]{64}\z/', $loginToken) === 1 ? $this->approval() : new PairingPoll(PairingStatus::Expired);
    }

    /** A fresh session of the fixture participant, the first of registered.json. */
    private function approval(): PairingPoll
    {
        $registered = $this->readJson('registered.json');
        $id = $registered === [] ? 1 : (int) array_key_first($registered);

        return new PairingPoll(
            PairingStatus::Approved,
            sprintf('stub-%d-%s', $id, bin2hex(random_bytes(8))),
            $this->clock->now()->modify('+6 months'),
        );
    }

    public function register(string $sessionToken, int $programmeId): void
    {
        $this->write($sessionToken, $programmeId, []);
    }

    public function unregister(string $sessionToken, int $programmeId): void
    {
        $this->write($sessionToken, null, [$programmeId]);
    }

    public function swap(string $sessionToken, int $programmeId, array $withdrawFrom): void
    {
        $this->participantId($sessionToken);
        // kissj's plain-text 400 `Invalid withdrawFrom`, which is an outage and no refusal
        if ($withdrawFrom === [] || count($withdrawFrom) > self::SWAP_LIMIT || min($withdrawFrom) < 1 || array_unique($withdrawFrom) !== $withdrawFrom) {
            throw new ProgramUnavailableException('A swap withdraws from one to ten distinct programmes');
        }
        $this->write($sessionToken, $programmeId, $withdrawFrom);
    }

    public function revokeSession(string $sessionToken): void
    {
        $this->participantId($sessionToken);
        $this->mutate(static function (array $state) use ($sessionToken): array {
            $state['revoked'][] = $sessionToken;

            return $state;
        });
    }

    /**
     * One write in kissj's order of checks: the session, the window, the target's own codes,
     * each withdrawn programme's in the order given, then `conflict` and `full` against what
     * the participant would hold after the withdrawals.
     *
     * @param int|null $target the programme to register for; null only withdraws
     * @param list<int> $withdrawFrom what to withdraw from; none only registers
     */
    private function write(string $sessionToken, ?int $target, array $withdrawFrom): void
    {
        $participantId = $this->participantId($sessionToken);
        $now = $this->clock->now();
        // an open programme has no window, but a swap always needs one
        $only = $target === null ? $withdrawFrom[0] ?? null : ($withdrawFrom === [] ? $target : null);
        $open = array_any($this->getPrograms(), static fn(Programme $programme): bool => $programme->id === $only && $programme->open);
        if (!$open && !$this->getRegistrationWindow()->isOpen($now)) {
            throw new RegistrationRefusedException('closed');
        }

        // checked under the lock, so of a double tap the second one is refused; a refusal
        // throws out of the change, and mutate() then writes nothing
        $this->mutate(function (array $state) use ($participantId, $target, $withdrawFrom, $now): array {
            $mine = $this->registrations($state)[$participantId] ?? [];
            $programme = null;
            if ($target !== null) {
                $programme = $this->changeable($target, $now);
                if (in_array($target, $mine, true)) {
                    throw new RegistrationRefusedException('alreadyRegistered');
                }
            }
            foreach ($withdrawFrom as $id) {
                $this->changeable($id, $now);
                if (!in_array($id, $mine, true)) {
                    throw new RegistrationRefusedException('notRegistered');
                }
            }
            $held = array_values(array_diff($mine, $withdrawFrom));
            if ($programme !== null) {
                if ($this->conflicts($programme, $held)) {
                    throw new RegistrationRefusedException('conflict');
                }
                $places = $this->occupancy($state)[$programme->id] ?? null;
                if (in_array($programme->id, $state['full'], true) || $places?->isFull() === true) {
                    throw new RegistrationRefusedException('full');
                }
                $held[] = $programme->id;
            }
            $state['registrations'][(string) $participantId] = $held;

            return $state;
        });
    }

    /**
     * The programme, or kissj's refusal of any change to it: `notFound`, `notPossible` or `started`.
     */
    private function changeable(int $id, \DateTimeImmutable $now): Programme
    {
        $programme = array_find($this->getPrograms(), static fn(Programme $candidate): bool => $candidate->id === $id)
            ?? throw new RegistrationRefusedException('notFound');
        if ($programme->preregistered) {
            throw new RegistrationRefusedException('notPossible');
        }
        if ($programme->start !== null && $programme->start <= $now) {
            throw new RegistrationRefusedException('started');
        }

        return $programme;
    }

    /**
     * Whether the programme overlaps one of the held ones and both take enrolment, whatever
     * their sections. One that ends as the other starts does not overlap it.
     *
     * @param list<int> $held programme ids
     */
    private function conflicts(Programme $programme, array $held): bool
    {
        return $programme->takesEnrolment() && array_any(
            $this->getPrograms(),
            static fn(Programme $other): bool => in_array($other->id, $held, true)
                && $other->takesEnrolment()
                && $programme->start !== null && $programme->end !== null && $other->start !== null && $other->end !== null
                && $programme->start < $other->end && $other->start < $programme->end,
        );
    }

    /**
     * The participant a token stands for. A token not minted by this stub, a participant
     * the fixtures do not know, or a revoked token is an expired session.
     */
    private function participantId(string $sessionToken): int
    {
        if (preg_match(self::TOKEN_PATTERN, $sessionToken, $match) !== 1) {
            throw new SessionExpiredException();
        }
        $id = (int) $match[1];
        if ($id !== 1 && !array_key_exists((string) $id, $this->readJson('registered.json'))) {
            throw new SessionExpiredException();
        }
        if (in_array($sessionToken, $this->readState()['revoked'], true)) {
            throw new SessionExpiredException();
        }

        return $id;
    }

    /**
     * registered.json, each participant's list replaced by the one in the state file when
     * the app has written one.
     *
     * @param State $state
     * @return array<int, list<int>>
     */
    private function registrations(array $state): array
    {
        // as kissj: a preregistered programme belongs to a role and holds no registrations,
        // so it is in nobody's list whatever a hand-edited fixture says
        $preregistered = [];
        foreach ($this->getPrograms() as $program) {
            if ($program->preregistered) {
                $preregistered[$program->id] = true;
            }
        }
        $registrations = [];
        foreach ([$this->readJson('registered.json'), $state['registrations']] as $source) {
            foreach ($source as $participantId => $programmeIds) {
                if (is_array($programmeIds)) {
                    $registrations[(int) $participantId] = array_values(array_filter(
                        $programmeIds,
                        static fn(mixed $id): bool => is_int($id) && !isset($preregistered[$id]),
                    ));
                }
            }
        }

        return $registrations;
    }

    /** @return State */
    private function readState(): array
    {
        $json = @file_get_contents($this->statePath());

        return self::state($json === false ? '' : $json);
    }

    /**
     * Read, change and write the state file under one exclusive lock, so two workers
     * writing at once (a double tap) each see the other's write.
     *
     * @param \Closure(State): State $change
     */
    private function mutate(\Closure $change): void
    {
        if (!is_dir($this->stateDir) && !@mkdir($this->stateDir, 0o777, true) && !is_dir($this->stateDir)) {
            throw new LocalStateException('Cannot create the local programme state directory');
        }
        $handle = @fopen($this->statePath(), 'c+');
        if ($handle === false) {
            throw new LocalStateException('Cannot open the local programme state file');
        }
        try {
            if (!flock($handle, LOCK_EX)) {
                throw new LocalStateException('Cannot lock the local programme state file');
            }
            $state = $change(self::state((string) stream_get_contents($handle)));
            $kept = ['registrations' => (object) $state['registrations'], 'revoked' => $state['revoked']];
            $json = json_encode(
                $state['full'] === [] ? $kept : $kept + ['full' => $state['full']],
                JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR,
            );
            if (!ftruncate($handle, 0) || !rewind($handle) || @fwrite($handle, $json . "\n") === false || !fflush($handle)) {
                throw new LocalStateException('Cannot write the local programme state file');
            }
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }

    /** @return State */
    private static function state(string $json): array
    {
        $state = json_decode($json, true);
        if (!is_array($state)) {
            $state = [];
        }

        return [
            'registrations' => is_array($state['registrations'] ?? null) ? $state['registrations'] : [],
            'revoked' => is_array($state['revoked'] ?? null) ? array_values(array_filter($state['revoked'], 'is_string')) : [],
            'full' => is_array($state['full'] ?? null) ? array_values(array_filter($state['full'], 'is_int')) : [],
        ];
    }

    /** events/<slug>/fixtures → <stateDir>/<slug>.json */
    private function statePath(): string
    {
        return $this->stateDir . '/' . basename(dirname($this->fixturesDir)) . '.json';
    }

    private static function instant(mixed $value): ?\DateTimeImmutable
    {
        if ($value === null) {
            return null;
        }
        $instant = is_string($value) ? \DateTimeImmutable::createFromFormat(DATE_ATOM, $value) : false;
        if ($instant === false) {
            throw new ProgramDataException('registration.json holds a time that is not DATE_ATOM');
        }

        return $instant;
    }

    /**
     * Memoised: a logged-in request reads programs.json for the screen and again for the
     * participant, and the provider lives for exactly one request, so there is no
     * staleness to weigh against the saved read and decode.
     *
     * @return array<mixed>
     */
    private function readJson(string $file): array
    {
        if (!isset($this->decoded[$file])) {
            $path = $this->fixturesDir . '/' . $file;
            $this->decoded[$file] = is_file($path)
                ? (array) json_decode((string) file_get_contents($path), true)
                : [];
        }

        return $this->decoded[$file];
    }
}
