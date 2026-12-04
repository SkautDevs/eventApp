<?php

declare(strict_types=1);

namespace App\Program;

use App\Time\SystemClock;
use Psr\Clock\ClockInterface;

/**
 * The `local` programme source: an event's own fixture files under events/<slug>/fixtures/,
 * answering as kissj would, with no network. Dev and every test read it.
 *
 * - programs.json and sections.json are the programme list; registration.json is the
 *   registration window (`{"start": DATE_ATOM|null, "end": …}`, no file: no window).
 * - places.json is kissj's own `places` list (contract 3.1), like sections.json; no file:
 *   no places.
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
 * - A pairing is approved on the first poll, with a fresh token each time:
 *   `stub-<participant id>-<16 hex>`. The token is all the stub needs to know who asks.
 * - Registrations made in the app and revoked tokens are kept in
 *   `<stateDir>/<slug>.json` (`{"registrations": {"1": [1, 2]}, "revoked": [...]}`), so they
 *   survive the request. Every write locks the file; a file that is not valid JSON, as a
 *   reader may catch it half-written, counts as empty. A state file that cannot be written
 *   is a LocalStateException, which callers treat as an outage. An optional `"full": [1, 2]`
 *   there lists the programmes a register is refused for as kissj refuses a full one
 *   (`full`); nothing in the app writes it, a test or a developer does.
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
     * mapping — and a fixture that would fail against kissj fails here too.
     */
    public function getSections(): array
    {
        return Sections::fromKissj($this->readJson('sections.json'));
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

        $role = null;
        foreach ($this->getRoles() as $group) {
            if (in_array($id, $group->participantIds, true)) {
                $role = $group->role;
                break;
            }
        }
        $subcamp = null;
        foreach ($this->getSubcampGroups() as $group) {
            if (in_array($id, $group->participantIds, true)) {
                $subcamp = $group->subcamp;
                break;
            }
        }

        return new Participant(
            $id,
            is_string($nickname) ? $nickname : null,
            array_values(array_filter(
                $this->getPrograms(),
                static fn(Programme $program): bool => in_array($program->id, $ids, true),
            )),
            $role,
            $subcamp,
        );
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
        if (preg_match('/^[0-9a-f]{32}$/', $deviceCode) !== 1) {
            return new PairingPoll(PairingStatus::Expired);
        }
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
        $this->write($sessionToken, $programmeId, register: true);
    }

    public function unregister(string $sessionToken, int $programmeId): void
    {
        $this->write($sessionToken, $programmeId, register: false);
    }

    public function revokeSession(string $sessionToken): void
    {
        $this->participantId($sessionToken);
        $this->mutate(static function (array $state) use ($sessionToken): array {
            $state['revoked'][] = $sessionToken;

            return $state;
        });
    }

    /** kissj's order of checks: the session, the window, then notFound, notPossible, already/notRegistered, full. */
    private function write(string $sessionToken, int $programmeId, bool $register): void
    {
        $participantId = $this->participantId($sessionToken);
        if (!$this->getRegistrationWindow()->isOpen($this->clock->now())) {
            throw new RegistrationRefusedException('closed');
        }
        $programme = null;
        foreach ($this->getPrograms() as $candidate) {
            if ($candidate->id === $programmeId) {
                $programme = $candidate;
                break;
            }
        }
        if ($programme === null) {
            throw new RegistrationRefusedException('notFound');
        }
        if ($programme->preregistered) {
            throw new RegistrationRefusedException('notPossible');
        }

        // checked under the lock, so of a double tap the second one is refused; a refusal
        // throws out of the change, and mutate() then writes nothing
        $this->mutate(function (array $state) use ($participantId, $programmeId, $register): array {
            $mine = $this->registrations($state)[$participantId] ?? [];
            $has = in_array($programmeId, $mine, true);
            if ($register && $has) {
                throw new RegistrationRefusedException('alreadyRegistered');
            }
            if (!$register && !$has) {
                throw new RegistrationRefusedException('notRegistered');
            }
            if ($register && in_array($programmeId, $state['full'], true)) {
                throw new RegistrationRefusedException('full');
            }
            $state['registrations'][(string) $participantId] = $register
                ? [...$mine, $programmeId]
                : array_values(array_diff($mine, [$programmeId]));

            return $state;
        });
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
