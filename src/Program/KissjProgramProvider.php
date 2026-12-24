<?php

declare(strict_types=1);

namespace App\Program;

use App\Telemetry\Tracer;
use App\Time\Zone;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\ResponseException;
use GuzzleHttp\Exception\ResponseTransferException;
use GuzzleHttp\Exception\TransferException;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * Talks to kissj's programme and device API, as kissj's API 4.0.0 describes it: the
 * list (with its places and subcamp names), the device pairing, the login exchange, the
 * participant behind a device session (role, subcamp and registration), the event's roles and
 * subcamps, its unfinished deals and enrolments, the programmes' occupancy, the write
 * endpoints and the revoke. kissj's names stop here: its `enrol` and `withdraw` are
 * register() and unregister(), its `enrolment` window the RegistrationWindow, its
 * `isAutoenrolled` a programme's `preregistered`, its `isOpen` a programme's `open`, a
 * section's `isRequired` its `required`, and its refusals `alreadyEnrolled` and
 * `notEnrolled` are `alreadyRegistered` and `notRegistered` (REFUSALS). Everything that
 * arrives is validated here rather than trusted: the 3.0 fields strict, the 3.1 additions
 * lenient, and a programme's `isOpen`, a section's `isRequired` and the participant's
 * registration (Registration::fromKissj()) required: a kissj before API 4.0.0 is not read. A list without `places`, `placeId` or `images` reads without them. The 4.2
 * additions (`targetRoles`, `targetSubcamps`, the participant's `subcamp`) read as none
 * when missing and are strict when sent: a malformed one fails the answer. The 4.3
 * `subcamps` names are lenient, as `places` are (subcampNames()). A
 * `places` value that is not a list, a `placeId` that is not a positive integer or a
 * malformed image is dropped, never a failed list (a `places` that is no list is logged
 * as `kissj.places-invalid`). A photo is kept only when its `url` and `thumbUrl` are both
 * on the provider's own origin; the others are counted and logged once per read as
 * `kissj.images-dropped`, with the count and the first one's origin, never a URL.
 *
 * Failures: a `401` with an empty body on a call that carries a device session is
 * SessionExpiredException; a `400` with the contract's `{"error": code}` on enrol,
 * withdraw or swap is RegistrationRefusedException; every other non-200, and a kissj that never
 * answers, is a KissjTransferException that names the endpoint in words and chains nothing,
 * so neither a token nor Guzzle's message (which names the URI and quotes the body)
 * reaches logs or Sentry.
 */
final class KissjProgramProvider implements ProgramProviderInterface
{
    /** the contract's header for a device session token, sent beside the API key */
    public const string SESSION_HEADER = 'X-Kissj-Device-Session';

    /** the language every request asks kissj for (contract 6.3), which names deals and subcamps in it: the app's own */
    private const string LANGUAGE = 'cs';

    /** kissj's refusal codes that eventApp knows by its own names; every other code passes as sent */
    private const array REFUSALS = ['alreadyEnrolled' => 'alreadyRegistered', 'notEnrolled' => 'notRegistered'];

    /**
     * @var array{sections: array<int, Section>, programmes: list<Programme>, registration: RegistrationWindow, places: array<int, Place>, subcamps: array<string, string>}|null
     *      the list response, fetched once
     */
    private ?array $list = null;

    /** The only origin a photo may come from, spelled as originOf() spells it. */
    private readonly string $origin;

    /**
     * The key is passed in rather than set as a client default header: it is part of
     * the contract — the event is resolved from it — so the provider owns sending it.
     *
     * @param string $origin the client's base URL as an origin, as Environment::programOrigin()
     *                       gives it (Guzzle's `base_uri` cannot be read back): the only
     *                       origin a photo may come from; a default port is dropped, as
     *                       originOf() drops it
     */
    public function __construct(
        private readonly ClientInterface $http,
        private readonly string $apiKey,
        string $origin,
        private readonly LoggerInterface $logger = new NullLogger(),
    ) {
        $this->origin = self::originOf($origin) ?? $origin;
    }

    public function getPrograms(): array
    {
        return $this->list()['programmes'];
    }

    public function getSections(): array
    {
        return $this->list()['sections'];
    }

    /** From the same list response as the programmes; none when the list has no `places`. */
    public function getPlaces(): array
    {
        return $this->list()['places'];
    }

    public function getRegistrationWindow(): RegistrationWindow
    {
        return $this->list()['registration'];
    }

    /** From the same list response as the programmes (contract 4.3); none when the list has no `subcamps`. */
    public function getSubcampNames(): array
    {
        return $this->list()['subcamps'];
    }

    public function getParticipant(string $sessionToken): Participant
    {
        $where = 'the session endpoint';
        $data = $this->request(
            'GET',
            'v3/programme/participant/session',
            [self::SESSION_HEADER => $sessionToken],
            null,
            'kissj.session',
            'GET v3/programme/participant/session',
            $where,
        );

        $participant = $data['participant'] ?? null;
        if (!is_array($participant) || ($participant !== [] && array_is_list($participant))) {
            throw new ProgramDataException(sprintf('kissj sent no participant for %s', $where));
        }
        $id = $participant['id'] ?? null;
        if (!is_int($id) || $id < 1) {
            throw new ProgramDataException(sprintf('kissj sent a participant without a positive integer id for %s', $where));
        }
        $nickname = $participant['nickname'] ?? null;
        if ($nickname !== null && !is_string($nickname)) {
            throw new ProgramDataException(sprintf('kissj sent a nickname that is not a string for %s', $where));
        }
        // contract 4.1: a 4.0 kissj sends no `role`, which is no role, as null and "" are
        $role = $participant['role'] ?? null;
        if ($role !== null && !is_string($role)) {
            throw new ProgramDataException(sprintf('kissj sent a role that is not a string for %s', $where));
        }
        // contract 4.2: a 4.1 kissj sends no `subcamp`, which is no subcamp, as null and "" are
        $subcamp = $participant['subcamp'] ?? null;
        if ($subcamp !== null && !is_string($subcamp)) {
            throw new ProgramDataException(sprintf('kissj sent a subcamp that is not a string for %s', $where));
        }

        // an empty nickname is no nickname: the generic heading, not a blank one
        return new Participant(
            $id,
            $nickname === '' ? null : $nickname,
            $this->programmes($data, $where),
            $role === '' ? null : $role,
            $subcamp === '' ? null : $subcamp,
            Registration::fromKissj($participant, $where),
        );
    }

    public function getParticipantIdsForProgramme(int $programmeId): array
    {
        $where = 'the programme participants endpoint';
        $ids = $this->request(
            'GET',
            sprintf('v3/programme/%d/participants', $programmeId),
            [],
            null,
            'kissj.programme-participants',
            'GET v3/programme/{id}/participants',
            $where,
        )['participantIds'] ?? null;
        if (!is_array($ids) || !array_is_list($ids)) {
            throw new ProgramDataException(sprintf('kissj sent no list of participantIds for %s', $where));
        }
        foreach ($ids as $id) {
            if (!is_int($id)) {
                throw new ProgramDataException(sprintf('kissj sent a participant id that is not an integer for %s', $where));
            }
        }

        return array_values(array_unique($ids));
    }

    /**
     * Contract 4.1's role list, validated as a whole: one malformed row fails the answer,
     * as getParticipantIdsForProgramme() does for one bad id. A participant listed twice in
     * a role is there once. A 4.0 kissj answers 404, a KissjTransferException.
     */
    public function getRoles(): array
    {
        return array_map(
            static fn(array $group): RoleGroup => new RoleGroup($group[0], $group[1]),
            $this->groups('v3/participant/roles', 'roles', 'role', 'kissj.roles', 'the roles endpoint', unique: false),
        );
    }

    /**
     * Contract 4.2's subcamp list, validated as the roles are; a subcamp listed twice fails
     * the answer too. A 4.1 kissj answers 404, a KissjTransferException.
     */
    public function getSubcampGroups(): array
    {
        return array_map(
            static fn(array $group): SubcampGroup => new SubcampGroup($group[0], $group[1]),
            $this->groups('v3/participant/subcamps', 'subcamps', 'subcamp', 'kissj.subcamps', 'the subcamps endpoint', unique: true),
        );
    }

    /** Contract 6.1's unfinished deals, validated as the subcamps are; `name` is required too. */
    public function getPendingDeals(): array
    {
        $where = 'the deals endpoint';
        $deals = [];
        foreach ($this->rows('v3/participant/deals', 'deals', 'deal', 'kissj.deals', $where) as $row) {
            $slug = self::code($row, 'slug', 'deal', $where);
            if (isset($deals[$slug])) {
                throw new ProgramDataException(sprintf('kissj sent a deal entry twice for %s', $where));
            }
            $name = $row['name'] ?? null;
            if (!is_string($name) || $name === '') {
                throw new ProgramDataException(sprintf('kissj sent a deal entry without a name for %s', $where));
            }
            $deals[$slug] = new DealGroup($slug, $name, self::ids($row, 'participantIds', 'participant', 'deal', $where));
        }

        return array_values($deals);
    }

    /** Contract 6.1's enrolments, validated as a whole: one malformed row, or a participant listed twice, fails the answer. */
    public function getEnrolments(): array
    {
        $where = 'the enrolments endpoint';
        $enrolments = [];
        foreach ($this->rows('v3/programme/enrolments', 'participants', 'participant', 'kissj.enrolments', $where) as $row) {
            $id = $row['id'] ?? null;
            if (!is_int($id) || $id < 1) {
                throw new ProgramDataException(sprintf('kissj sent a participant without a positive integer id for %s', $where));
            }
            if (isset($enrolments[$id])) {
                throw new ProgramDataException(sprintf('kissj sent a participant entry twice for %s', $where));
            }
            $enrolments[$id] = new ParticipantEnrolment(
                $id,
                self::optionalCode($row, 'role', $where),
                self::optionalCode($row, 'subcamp', $where),
                self::ids($row, 'programmeIds', 'programme', 'participant', $where),
            );
        }

        return array_values($enrolments);
    }

    /** Contract 6.0's read of its own, validated as a whole: one malformed row fails the answer. */
    public function getOccupancy(): array
    {
        $where = 'the occupancy endpoint';
        $rows = $this->request(
            'GET',
            'v3/programme/occupancy',
            [],
            null,
            'kissj.occupancy',
            'GET v3/programme/occupancy',
            $where,
        )['programmes'] ?? null;
        if (!is_array($rows) || !array_is_list($rows)) {
            throw new ProgramDataException(sprintf('kissj sent no list of programmes for %s', $where));
        }
        $occupancy = [];
        foreach ($rows as $row) {
            if (!is_array($row)) {
                throw new ProgramDataException(sprintf('kissj sent a programme that is not an object for %s', $where));
            }
            $id = $row['id'] ?? null;
            if (!is_int($id) || $id < 1) {
                throw new ProgramDataException(sprintf('kissj sent a programme without a positive integer id for %s', $where));
            }
            $capacity = $row['capacity'] ?? null;
            $enrolled = $row['enrolled'] ?? null;
            if (!is_int($capacity) || $capacity < 0 || !is_int($enrolled) || $enrolled < 0) {
                throw new ProgramDataException(sprintf('kissj sent a programme without a usable capacity and enrolled for %s', $where));
            }
            $occupancy[$id] = new Occupancy($capacity, $enrolled);
        }

        return $occupancy;
    }

    /**
     * One of the participant reads grouped by a code (`{"<list>": [{"<field>": code,
     * "participantIds": [...]}]}`), validated as a whole. The messages name the endpoint and
     * the kind of entry, never a value kissj sent.
     *
     * @param bool $unique whether a code listed twice fails the answer
     * @return list<array{string, list<int>}> each code with its ids, duplicates dropped, in kissj's order
     */
    private function groups(string $path, string $list, string $field, string $op, string $where, bool $unique): array
    {
        $groups = [];
        $seen = [];
        foreach ($this->rows($path, $list, $field, $op, $where) as $row) {
            $code = self::code($row, $field, $field, $where);
            if ($unique && isset($seen[$code])) {
                throw new ProgramDataException(sprintf('kissj sent a %s entry twice for %s', $field, $where));
            }
            $seen[$code] = true;
            $groups[] = [$code, self::ids($row, 'participantIds', 'participant', $field, $where)];
        }

        return $groups;
    }

    /**
     * The objects of an answer that is `{"<list>": [{...}, ...]}`, read with the API key alone.
     *
     * @param string $entry what a message calls one of them
     * @return list<array<mixed>>
     */
    private function rows(string $path, string $list, string $entry, string $op, string $where): array
    {
        $rows = $this->request('GET', $path, [], null, $op, 'GET ' . $path, $where)[$list] ?? null;
        if (!is_array($rows) || !array_is_list($rows)) {
            throw new ProgramDataException(sprintf('kissj sent no list of %s for %s', $list, $where));
        }
        $objects = [];
        foreach ($rows as $row) {
            if (!is_array($row)) {
                throw new ProgramDataException(sprintf('kissj sent a %s entry that is not an object for %s', $entry, $where));
            }
            $objects[] = $row;
        }

        return $objects;
    }

    /**
     * A row's code, never empty.
     *
     * @param array<mixed> $row
     */
    private static function code(array $row, string $key, string $entry, string $where): string
    {
        $code = $row[$key] ?? null;
        if (!is_string($code) || $code === '') {
            throw new ProgramDataException(sprintf('kissj sent a %s entry without a %s code for %s', $entry, $key, $where));
        }

        return $code;
    }

    /**
     * A participant row's `role` or `subcamp`: the key is required, and "" is none, as in the session read.
     *
     * @param array<mixed> $row
     */
    private static function optionalCode(array $row, string $key, string $where): ?string
    {
        $code = $row[$key] ?? null;
        if (!array_key_exists($key, $row) || ($code !== null && !is_string($code))) {
            throw new ProgramDataException(sprintf('kissj sent a participant entry without a usable %s for %s', $key, $where));
        }

        return $code === '' ? null : $code;
    }

    /**
     * A row's list of integer ids, duplicates dropped.
     *
     * @param array<mixed> $row
     * @param string $what what the ids are of
     * @return list<int>
     */
    private static function ids(array $row, string $key, string $what, string $entry, string $where): array
    {
        $ids = $row[$key] ?? null;
        if (!is_array($ids) || !array_is_list($ids)) {
            throw new ProgramDataException(sprintf('kissj sent a %s entry without a list of %s for %s', $entry, $key, $where));
        }
        foreach ($ids as $id) {
            if (!is_int($id)) {
                throw new ProgramDataException(sprintf('kissj sent a %s id that is not an integer for %s', $what, $where));
            }
        }

        return array_values(array_unique($ids));
    }

    public function startPairing(string $deviceId): Pairing
    {
        $where = 'the pairing start endpoint';
        $data = $this->request(
            'POST',
            'v3/device/pairing/start',
            [],
            ['deviceId' => $deviceId],
            'kissj.pairing-start',
            'POST v3/device/pairing/start',
            $where,
        );

        $url = self::requiredString($data, 'verificationUrl', $where);
        // the page renders it as a link: only an absolute web address may become one
        if (preg_match('#^https?://[^/\s]#i', $url) !== 1) {
            throw new ProgramDataException(sprintf('kissj sent a verificationUrl that is not an absolute http(s) URL for %s', $where));
        }
        $interval = $data['interval'] ?? null;
        if (!is_int($interval) || $interval < 1) {
            throw new ProgramDataException(sprintf('kissj sent no positive integer interval for %s', $where));
        }

        return new Pairing(
            deviceCode: self::requiredString($data, 'deviceCode', $where),
            userCode: self::requiredString($data, 'userCode', $where),
            verificationUrl: $url,
            expiresAt: self::instant($data['expiresAt'] ?? null, 'expiresAt', $where)
                ?? throw new ProgramDataException(sprintf('kissj sent no expiresAt for %s', $where)),
            interval: $interval,
        );
    }

    public function pollPairing(string $deviceCode): PairingPoll
    {
        $where = 'the pairing poll endpoint';
        $data = $this->request(
            'POST',
            'v3/device/pairing/poll',
            [],
            ['deviceCode' => $deviceCode],
            'kissj.pairing-poll',
            'POST v3/device/pairing/poll',
            $where,
        );

        $status = is_string($data['status'] ?? null) ? PairingStatus::tryFrom($data['status']) : null;
        if ($status === null) {
            throw new ProgramDataException(sprintf('kissj sent no known pairing status for %s', $where));
        }

        return $status === PairingStatus::Approved ? self::approval($data, $where) : new PairingPoll($status);
    }

    /** One request, never sent again: the client has no retry, and a used token reads as expired. */
    public function exchangeLogin(#[\SensitiveParameter] string $loginToken): PairingPoll
    {
        $where = 'the login exchange endpoint';
        $data = $this->request(
            'POST',
            'v3/device/login/exchange',
            [],
            ['loginToken' => $loginToken],
            'kissj.login-exchange',
            'POST v3/device/login/exchange',
            $where,
        );

        return match ($data['status'] ?? null) {
            PairingStatus::Approved->value => self::approval($data, $where),
            PairingStatus::Expired->value => new PairingPoll(PairingStatus::Expired),
            default => throw new ProgramDataException(sprintf('kissj sent no known login status for %s', $where)),
        };
    }

    /**
     * An approved pairing's or login's device session.
     *
     * @param array<mixed> $data
     */
    private static function approval(array $data, string $where): PairingPoll
    {
        return new PairingPoll(
            PairingStatus::Approved,
            self::requiredString($data, 'sessionToken', $where),
            self::instant($data['expiresAt'] ?? null, 'expiresAt', $where)
                ?? throw new ProgramDataException(sprintf('kissj sent an approval without expiresAt for %s', $where)),
        );
    }

    public function register(string $sessionToken, int $programmeId): void
    {
        $this->write('enrol', $sessionToken, $programmeId);
    }

    public function unregister(string $sessionToken, int $programmeId): void
    {
        $this->write('withdraw', $sessionToken, $programmeId);
    }

    public function swap(string $sessionToken, int $programmeId, array $withdrawFrom): void
    {
        $this->write('swap', $sessionToken, $programmeId, ['withdrawFrom' => $withdrawFrom]);
    }

    public function revokeSession(string $sessionToken): void
    {
        $where = 'the revoke endpoint';
        $data = $this->request(
            'POST',
            'v3/device/session/revoke',
            [self::SESSION_HEADER => $sessionToken],
            null,
            'kissj.revoke',
            'POST v3/device/session/revoke',
            $where,
        );
        self::requireOk($data, $where);
    }

    /**
     * @param 'enrol'|'withdraw'|'swap' $verb kissj's name of the write
     * @param array<string, mixed>|null $json the JSON body; null sends none
     */
    private function write(string $verb, string $sessionToken, int $programmeId, ?array $json = null): void
    {
        $where = sprintf('the %s endpoint', $verb);
        $data = $this->request(
            'POST',
            sprintf('v3/programme/%d/%s', $programmeId, $verb),
            [self::SESSION_HEADER => $sessionToken],
            $json,
            'kissj.' . $verb,
            sprintf('POST v3/programme/{id}/%s', $verb),
            $where,
            refusable: true,
        );
        self::requireOk($data, $where);
    }

    /**
     * `programmes`, `sections`, `enrolment`, `places` and `subcamps` arrive in one response and a
     * request asks for all of them, so the list is fetched and validated once, as a whole,
     * for the provider's lifetime — which is one request.
     *
     * @return array{sections: array<int, Section>, programmes: list<Programme>, registration: RegistrationWindow, places: array<int, Place>, subcamps: array<string, string>}
     */
    private function list(): array
    {
        if ($this->list === null) {
            $where = 'the list endpoint';
            $data = $this->request('GET', 'v3/programme/list', [], null, 'kissj.list', 'GET v3/programme/list', $where);
            if (!array_key_exists('sections', $data)) {
                throw new ProgramDataException(sprintf('kissj sent no sections for %s', $where));
            }
            $this->list = [
                'sections' => Sections::fromKissj($data['sections']),
                'programmes' => $this->programmes($data, $where),
                'registration' => self::enrolmentWindow($data['enrolment'] ?? null, $where),
                'places' => $this->places($data),
                'subcamps' => $this->subcampNames($data),
            ];
        }

        return $this->list;
    }

    /**
     * The list's `places` (contract 3.1): none when the key is missing; none and a
     * warning when it is not a list. A list's bad records are skipped by Places::fromKissj().
     *
     * @param array<mixed> $data
     * @return array<int, Place>
     */
    private function places(array $data): array
    {
        if (!array_key_exists('places', $data)) {
            return [];
        }
        if (!is_array($data['places']) || !array_is_list($data['places'])) {
            $this->logger->warning('kissj.places-invalid');

            return [];
        }

        return Places::fromKissj($data['places']);
    }

    /**
     * The list's `subcamps` (contract 4.3), lenient as `places` are, since the names only
     * label codes that every reader can show as they are: none when the key is missing; a
     * value that is not a list is none, an item without a non-empty string `code` and a
     * string `name` is skipped, and of a code named twice the first name wins. Anything
     * dropped is logged once per read as `kissj.subcamps-invalid`, never with a value. An
     * empty name is the code itself, as kissj sends a label without a Czech translation.
     *
     * @param array<mixed> $data
     * @return array<string, string> code => name, in kissj's order
     */
    private function subcampNames(array $data): array
    {
        if (!array_key_exists('subcamps', $data)) {
            return [];
        }
        $rows = $data['subcamps'];
        if (!is_array($rows) || !array_is_list($rows)) {
            $this->logger->warning('kissj.subcamps-invalid');

            return [];
        }
        $names = [];
        $dropped = 0;
        foreach ($rows as $row) {
            $code = is_array($row) ? ($row['code'] ?? null) : null;
            $name = is_array($row) ? ($row['name'] ?? null) : null;
            if (!is_string($code) || $code === '' || !is_string($name) || array_key_exists($code, $names)) {
                $dropped++;
                continue;
            }
            $names[$code] = $name === '' ? $code : $name;
        }
        if ($dropped > 0) {
            $this->logger->warning('kissj.subcamps-invalid', ['dropped' => $dropped]);
        }

        return $names;
    }

    /** @param mixed $raw the list's `enrolment`, trusted for nothing */
    private static function enrolmentWindow(mixed $raw, string $where): RegistrationWindow
    {
        if (!is_array($raw) || !array_key_exists('start', $raw) || !array_key_exists('end', $raw)) {
            throw new ProgramDataException(sprintf('kissj sent no enrolment window for %s', $where));
        }

        return new RegistrationWindow(
            self::instant($raw['start'], 'enrolment start', $where),
            self::instant($raw['end'], 'enrolment end', $where),
        );
    }

    /**
     * The photos dropped for their origin are logged once per call: how many, and the
     * origin of the first one (`invalid` when it had none), never a URL.
     *
     * @param array<mixed> $data
     * @param string $where what the error message names: the endpoint, never a path or a token
     *
     * @return list<Programme>
     */
    private function programmes(array $data, string $where): array
    {
        $programmes = $data['programmes'] ?? null;
        if (!is_array($programmes) || !array_is_list($programmes)) {
            throw new ProgramDataException(sprintf('kissj sent no list of programmes for %s', $where));
        }

        $dropped = 0;
        $droppedOrigin = null;
        $normalized = [];
        foreach ($programmes as $programme) {
            $normalized[] = $this->normalize($programme, $dropped, $droppedOrigin);
        }
        if ($dropped > 0) {
            $this->logger->warning('kissj.images-dropped', ['dropped' => $dropped, 'origin' => $droppedOrigin ?? 'invalid']);
        }

        return $normalized;
    }

    /**
     * One call to kissj, with the API key and the caller's headers. Every 200 the contract
     * allows is a JSON object; a body that is not JSON, or is a bare array, is a provider
     * error rather than a 500 on a screen.
     *
     * The span covers the HTTP exchange only, so its status comes from kissj's answer (a
     * 401 is `unauthenticated`, a 400 `invalid_argument`); the answer is turned into this
     * class's exceptions outside it.
     *
     * @param array<string, string>     $headers     beside the API key, e.g. the device session
     * @param array<string, mixed>|null $json        the JSON body; null sends none
     * @param string                    $op          the span op
     * @param string                    $description the span description: the endpoint's shape
     * @param string                    $where       what an error message names: the endpoint, in words
     * @param bool                      $refusable   whether a `400 {"error": code}` is the contract's refusal
     *
     * @return array<mixed> the decoded object: its keys are its names, a numeric name an integer key
     */
    private function request(
        string $method,
        string $path,
        array $headers,
        #[\SensitiveParameter]
        ?array $json,
        string $op,
        string $description,
        string $where,
        bool $refusable = false,
    ): array {
        $options = [
            'headers' => [
                'Authorization' => 'Bearer ' . $this->apiKey,
                'Accept' => 'application/json',
                'Accept-Language' => self::LANGUAGE,
            ] + $headers,
        ];
        if ($json !== null) {
            $options['json'] = $json;
        }

        try {
            $body = Tracer::span($op, $description, fn(): string => (string) $this->http->request($method, $path, $options)->getBody());
        } catch (TransferException $e) {
            // headers whose body stalled or was cut short are no answer: Guzzle hands over the partial
            // response, whose empty body would pass for "session gone" and its 200 for a kissj that is up
            $response = $e instanceof ResponseException && !$e instanceof ResponseTransferException ? $e->getResponse() : null;
            $status = $response?->getStatusCode();
            $answer = $response !== null ? (string) $response->getBody() : '';
            // the contract's "session gone" is an empty 401; a rejected API key is a 401 with
            // kissj's plain text, and taking that for a session would log every reader out
            if ($status === 401 && array_key_exists(self::SESSION_HEADER, $headers) && trim($answer) === '') {
                throw new SessionExpiredException();
            }
            if ($status === 400 && $refusable) {
                $refusal = json_decode($answer, true);
                if (is_array($refusal) && is_string($refusal['error'] ?? null) && $refusal['error'] !== '') {
                    throw new RegistrationRefusedException(self::REFUSALS[$refusal['error']] ?? $refusal['error']);
                }
            }
            throw KissjTransferException::on($where, $status, $e);
        }

        $decoded = json_decode($body, true);
        if (!is_array($decoded) || ($decoded !== [] && array_is_list($decoded))) {
            throw new ProgramDataException(sprintf('kissj sent something other than a JSON object for %s', $where));
        }

        return $decoded;
    }

    /**
     * A write and the revoke answer `{"ok": true}`; anything else is not the contract.
     *
     * @param array<mixed> $data
     */
    private static function requireOk(array $data, string $where): void
    {
        if (($data['ok'] ?? null) !== true) {
            throw new ProgramDataException(sprintf('kissj sent no {"ok": true} for %s', $where));
        }
    }

    /** @param array<mixed> $data */
    private static function requiredString(array $data, string $key, string $where): string
    {
        $value = $data[$key] ?? null;
        if (!is_string($value) || $value === '') {
            throw new ProgramDataException(sprintf('kissj sent no %s for %s', $key, $where));
        }

        return $value;
    }

    /**
     * A contract datetime, in Europe/Prague; null stays null. The message names the field,
     * never the value: the value could be anything kissj sent.
     */
    private static function instant(mixed $iso, string $field, string $where): ?\DateTimeImmutable
    {
        if ($iso === null) {
            return null;
        }
        if (!is_string($iso)) {
            throw new ProgramDataException(sprintf('kissj sent a %s that is not a datetime string for %s', $field, $where));
        }
        $prague = Zone::prague();
        try {
            return (new \DateTimeImmutable($iso, $prague))->setTimezone($prague);
        } catch (\Exception) {
            throw new ProgramDataException(sprintf('kissj sent an unparseable %s for %s', $field, $where));
        }
    }

    /**
     * Maps one kissj programme onto a Programme: see kissj's API 4.0.0. The 3.0
     * fields and `isOpen` are strict; `placeId` (a positive integer, else none) and `images` (malformed
     * elements and photos off the provider's origin left out) are lenient; `targetRoles` and
     * `targetSubcamps` are none when missing and strict when sent.
     * Fields the contract does not map (whatever comes later) are ignored.
     *
     * @param mixed $kissj one element of whatever kissj sent, trusted for nothing
     * @param int $dropped counts the photos left out for their origin
     * @param string|null $droppedOrigin the first such photo's origin, `invalid` for none; null until one
     */
    private function normalize(mixed $kissj, int &$dropped, ?string &$droppedOrigin): Programme
    {
        if (!is_array($kissj)) {
            throw new ProgramDataException('kissj program record is not an object');
        }
        foreach (['id', 'name'] as $required) {
            if (!isset($kissj[$required]) || !is_scalar($kissj[$required])) {
                throw new ProgramDataException(sprintf('kissj program record has no usable %s', $required));
            }
        }
        // strict: the id has to match a section's integer id, and a coerced one could
        // quietly match the wrong section
        if (!isset($kissj['sectionId']) || !is_int($kissj['sectionId'])) {
            throw new ProgramDataException('kissj program record has no integer sectionId');
        }
        $preregistered = $kissj['isAutoenrolled'] ?? false;
        if (!is_bool($preregistered)) {
            throw new ProgramDataException('kissj program record has an isAutoenrolled that is not a boolean');
        }
        $open = $kissj['isOpen'] ?? null;
        if (!is_bool($open)) {
            throw new ProgramDataException('kissj program record has an isOpen that is not a boolean');
        }

        return new Programme(
            id: (int) $kissj['id'],
            name: (string) $kissj['name'],
            sectionId: $kissj['sectionId'],
            start: $this->toLocal($kissj['start'] ?? null),
            end: $this->toLocal($kissj['end'] ?? null),
            lector: null,
            location: $this->optionalText($kissj['place'] ?? null),
            perex: $this->optionalText($kissj['description'] ?? null),
            tools: null,
            preregistered: $preregistered,
            placeId: is_int($kissj['placeId'] ?? null) && $kissj['placeId'] >= 1 ? $kissj['placeId'] : null,
            images: $this->images($kissj['images'] ?? null, $dropped, $droppedOrigin),
            targetRoles: self::targets($kissj, 'targetRoles'),
            targetSubcamps: self::targets($kissj, 'targetSubcamps'),
            open: $open,
        );
    }

    /**
     * A programme's list of codes (`targetRoles`, `targetSubcamps`): none when the key is
     * missing (a kissj before 4.2 sends no `targetSubcamps`), a data error when it is not a
     * list of non-empty strings.
     *
     * @param array<mixed> $kissj
     * @return list<string>
     */
    private static function targets(array $kissj, string $key): array
    {
        $codes = $kissj[$key] ?? [];
        if (!is_array($codes) || !array_is_list($codes)) {
            throw new ProgramDataException(sprintf('kissj program record has a %s that is not a list', $key));
        }
        foreach ($codes as $code) {
            if (!is_string($code) || $code === '') {
                throw new ProgramDataException(sprintf('kissj program record has a %s entry that is not a code', $key));
            }
        }

        return $codes;
    }

    /**
     * A programme's `images`: anything but a list is none, a malformed element is skipped,
     * and a photo is kept only when its `url` and `thumbUrl` are both on the provider's
     * origin (an http provider, a dev kissj, keeps its own http photos). The rest are counted.
     *
     * @return list<ProgrammeImage>
     */
    private function images(mixed $raw, int &$dropped, ?string &$droppedOrigin): array
    {
        if (!is_array($raw) || !array_is_list($raw)) {
            return [];
        }
        $images = [];
        foreach ($raw as $element) {
            $image = ProgrammeImage::fromArray($element);
            if ($image === null) {
                continue;
            }
            $urlOrigin = self::originOf($image->url);
            $thumbOrigin = self::originOf($image->thumbUrl);
            if ($urlOrigin === $this->origin && $thumbOrigin === $this->origin) {
                $images[] = $image;
                continue;
            }
            $dropped++;
            $droppedOrigin ??= ($urlOrigin !== $this->origin ? $urlOrigin : $thumbOrigin) ?? 'invalid';
        }

        return $images;
    }

    /**
     * An absolute http(s) URL's origin, scheme and host lower-cased and the port only when
     * the URL names one other than the scheme's default (443 for https, 80 for http), as
     * Environment::programOrigin() and a browser's `URL.origin` write it; null for anything else.
     * A URL with credentials, a backslash, whitespace or a control character is none either:
     * there PHP's parser and a browser can disagree on the host.
     */
    private static function originOf(string $url): ?string
    {
        if (preg_match('/[\\\\\s\x00-\x1f\x7f]/', $url) === 1) {
            return null;
        }
        $parts = parse_url($url);
        if (!is_array($parts) || isset($parts['user']) || isset($parts['pass'])) {
            return null;
        }
        $scheme = strtolower($parts['scheme'] ?? '');
        $host = $parts['host'] ?? '';
        if (!in_array($scheme, ['http', 'https'], true) || $host === '') {
            return null;
        }

        $port = isset($parts['port']) && $parts['port'] !== ($scheme === 'https' ? 443 : 80) ? ':' . $parts['port'] : '';

        return $scheme . '://' . strtolower($host) . $port;
    }

    /** kissj sends an empty string for "none"; the screen tests for null. */
    private function optionalText(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }
        if (!is_scalar($value)) {
            throw new ProgramDataException('kissj sent a text field that is not a string');
        }

        return (string) $value;
    }

    /** A programme's time in Europe/Prague, to the second; a missing or empty one is null. */
    private function toLocal(mixed $iso): ?\DateTimeImmutable
    {
        if ($iso === null || $iso === '') {
            return null;
        }
        if (!is_string($iso)) {
            throw new ProgramDataException('kissj sent a datetime that is not a string');
        }

        $prague = Zone::prague();
        try {
            // the zone is the fallback for a naive datetime, which is what a PHP app most
            // likely emits — a no-op when the string carries an offset of its own
            $parsed = new \DateTimeImmutable($iso, $prague);
        } catch (\Exception $e) {
            throw new ProgramDataException(sprintf('kissj sent an unparseable datetime: %s', $iso), previous: $e);
        }

        // whole seconds, as the stored row (Programme::toArray()) keeps it
        return (new \DateTimeImmutable('@' . $parsed->getTimestamp()))->setTimezone($prague);
    }
}
