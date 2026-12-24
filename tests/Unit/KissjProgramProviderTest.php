<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Program\Deal;
use App\Program\DealGroup;
use App\Program\Group;
use App\Program\KissjProgramProvider;
use App\Program\KissjTransferException;
use App\Program\Occupancy;
use App\Program\PairingStatus;
use App\Program\ParticipantEnrolment;
use App\Program\ProgramDataException;
use App\Program\Registration;
use App\Program\RegistrationRefusedException;
use App\Program\RoleGroup;
use App\Program\Section;
use App\Program\SubcampGroup;
use App\Program\SessionExpiredException;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\ResponseTimeoutException;
use GuzzleHttp\Exception\ResponseTransferException;
use App\Program\ProgramUnavailableException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use Monolog\Handler\TestHandler;
use Monolog\Logger;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestInterface;

final class KissjProgramProviderTest extends TestCase
{
    private const array SECTIONS = [
        ['id' => 10, 'name' => 'Putování', 'isRequired' => false],
        ['id' => 1, 'name' => 'Hlavní program', 'isRequired' => false],
    ];

    private const array ENROLMENT = ['start' => '2027-03-15T18:00:00+01:00', 'end' => '2027-05-19T00:00:00+02:00'];

    /** a device session token as kissj mints them: 64 hex */
    private const string TOKEN = '0123456789abcdef0123456789abcdef0123456789abcdef0123456789abcdef';

    private const string SESSION_HEADER = 'X-Kissj-Device-Session';

    private const string ENTRY_CODE = '0b1c7a52-6f0e-4c58-9d3e-2a4b8c1d9e77';

    private const string DEAL_URL = 'https://deal.example/sfh#token=t1&api=x';

    /** contract 6.1's five keys of a participant with nothing in them */
    private const array NO_REGISTRATION = ['status' => 'open', 'personalCode' => null, 'entryCode' => null, 'group' => null, 'deals' => []];

    /** @var list<array{request: RequestInterface}> */
    private array $history = [];

    /** what the provider logged */
    private TestHandler $log;

    private function provider(MockHandler $mock, string $origin = 'https://kissj.example'): KissjProgramProvider
    {
        $this->history = [];
        $stack = HandlerStack::create($mock);
        $stack->push(Middleware::history($this->history));

        return new KissjProgramProvider(
            http: new Client(['handler' => $stack, 'base_uri' => $origin . '/']),
            apiKey: 'secret-key',
            origin: $origin,
            logger: new Logger('test', [$this->log = new TestHandler()]),
        );
    }

    /** A provider whose one call is answered with $answer. */
    private function answering(Response|\Throwable $answer): KissjProgramProvider
    {
        return $this->provider(new MockHandler([$answer]));
    }

    private static function json(array $body, int $status = 200): Response
    {
        return new Response($status, ['Content-Type' => 'application/json'], (string) json_encode($body));
    }

    /** A list response; every part can be replaced, and a null enrolment window leaves the key out. */
    private static function listBody(array $programmes = [], array $sections = self::SECTIONS, ?array $enrolment = self::ENROLMENT): string
    {
        $body = ['sections' => $sections, 'programmes' => $programmes];
        if ($enrolment !== null) {
            $body = ['enrolment' => $enrolment] + $body;
        }

        return (string) json_encode($body);
    }

    private static function programme(array $overrides = []): array
    {
        return $overrides + [
            'id' => 5,
            'name' => 'Ukázková vycházka',
            'sectionId' => 10,
            'description' => 'Perex programu.',
            'place' => 'Sraz u brány',
            'start' => '2027-06-03T08:00:00+02:00',
            'end' => '2027-06-03T12:00:00+02:00',
            'isAutoenrolled' => false,
            'isOpen' => false,
            'targetRoles' => ['ist', 'guest'],
        ];
    }

    /** A session answer; the 6.1 keys the test does not give are those of an empty registration. */
    private static function session(array $participant = ['id' => 4711, 'nickname' => 'Jana'], array $programmes = []): Response
    {
        return self::json(['participant' => $participant + self::NO_REGISTRATION, 'programmes' => $programmes]);
    }

    /** The contract document's session participant, with invented codes. */
    private static function registered(): array
    {
        return [
            'id' => 4711, 'nickname' => 'Jana', 'role' => 'tp', 'subcamp' => 'orange', 'status' => 'paid',
            'personalCode' => 'QWERTZ', 'entryCode' => self::ENTRY_CODE,
            'group' => ['kind' => 'troop', 'name' => 'Stopaři', 'leaderName' => 'Petr Novák - Bobr', 'leaderPhone' => '+420 777 123 456'],
            'deals' => [['slug' => 'sfh', 'name' => 'Bezpečný skauting', 'isDone' => false, 'url' => self::DEAL_URL]],
        ];
    }

    private function lastRequest(): RequestInterface
    {
        self::assertNotEmpty($this->history, 'no request was sent');

        return $this->history[array_key_last($this->history)]['request'];
    }

    /** @return mixed the request's JSON body, decoded */
    private function lastJsonBody(): mixed
    {
        return json_decode((string) $this->lastRequest()->getBody(), true);
    }

    /**
     * @param array<int, Section> $sections
     * @return array<int, array<string, mixed>> their rows, keys kept
     */
    private static function sectionRows(array $sections): array
    {
        return array_map(static fn(Section $section): array => $section->toArray(), $sections);
    }

    public function testGetProgramsNormalizesShape(): void
    {
        $programs = $this->answering(new Response(200, [], self::listBody([self::programme()])))->getPrograms();

        self::assertSame([
            'id' => 5,
            'name' => 'Ukázková vycházka',
            'section' => ['id' => 10],
            'start' => ['date' => '2027-06-03 08:00:00'],
            'end' => ['date' => '2027-06-03 12:00:00'],
            'lector' => null,
            'location' => 'Sraz u brány',
            'perex' => 'Perex programu.',
            'tools' => null,
            'preregistered' => false,
            'targetRoles' => ['ist', 'guest'],
        ], $programs[0]->toArray());
    }

    /** kissj's `isAutoenrolled` is eventApp's `preregistered`; the 3.x key `isPreregistered` is read no more. */
    public function testAnAutoenrolledProgrammeIsPreregistered(): void
    {
        $programs = $this->answering(new Response(200, [], self::listBody([
            self::programme(['isAutoenrolled' => true]),
            self::programme(['id' => 6, 'isAutoenrolled' => false]),
            array_diff_key(self::programme(['id' => 7]), ['isAutoenrolled' => true]),
            array_diff_key(self::programme(['id' => 8, 'isPreregistered' => true]), ['isAutoenrolled' => true]),
        ])))->getPrograms();

        self::assertSame([true, false, false, false], array_column($programs, 'preregistered'));
    }

    /** kissj's `isOpen`: a programme without a capacity, which nobody enrols in. */
    public function testAProgrammeWithoutCapacityIsOpen(): void
    {
        $programmes = $this->answering(new Response(200, [], self::listBody([
            self::programme(['isOpen' => true]),
            self::programme(['id' => 6]),
        ])))->getPrograms();

        self::assertTrue($programmes[0]->open);
        self::assertFalse($programmes[0]->takesEnrolment());
        self::assertFalse($programmes[1]->open);
        self::assertTrue($programmes[1]->takesEnrolment());
    }

    /** A kissj before API 4.0.0 is not read, and nothing but a boolean is a flag; no value it sent is quoted. */
    public function testAProgrammeWithoutTheOpenFlagIsADataError(): void
    {
        $without = array_diff_key(self::programme(), ['isOpen' => true]);
        foreach ([
            'missing' => $without,
            'null' => ['isOpen' => null] + $without,
            'a number' => ['isOpen' => 98765] + $without,
            'a string' => ['isOpen' => 'sentinelflag'] + $without,
        ] as $label => $programme) {
            try {
                $this->answering(new Response(200, [], self::listBody([$programme])))->getPrograms();
                self::fail(sprintf('no provider error for %s', $label));
            } catch (ProgramDataException $e) {
                self::assertSame('kissj program record has an isOpen that is not a boolean', $e->getMessage(), $label);
            }
        }
    }

    public function testGetProgramsCallsTheListEndpointWithTheApiKey(): void
    {
        self::assertSame([], $this->answering(new Response(200, [], self::listBody()))->getPrograms());

        $request = $this->lastRequest();
        self::assertSame('GET', $request->getMethod());
        self::assertSame('/v3/programme/list', $request->getUri()->getPath());
        self::assertSame('Bearer secret-key', $request->getHeaderLine('Authorization'));
        self::assertSame('cs', $request->getHeaderLine('Accept-Language'), 'kissj names subcamps and deals in it');
        self::assertFalse($request->hasHeader(self::SESSION_HEADER), 'the list is nobody\'s in particular');
    }

    public function testSectionsKeepKissjsOrderAndAreKeyedById(): void
    {
        self::assertSame([
            10 => ['id' => 10, 'title' => 'Putování', 'description' => null, 'required' => false],
            1 => ['id' => 1, 'title' => 'Hlavní program', 'description' => null, 'required' => false],
        ], self::sectionRows($this->answering(new Response(200, [], self::listBody()))->getSections()));
    }

    /**
     * The optional presentation fields map onto the names the Program screen already
     * reads. They are nullable and may be absent, and an empty string is no value either.
     */
    public function testSectionPresentationFieldsMapOntoTheScreensShape(): void
    {
        $sections = $this->answering(new Response(200, [], self::listBody(sections: [
            ['id' => 17, 'name' => 'Vapro', 'description' => 'Na celé dopoledne', 'isRequired' => false],
            ['id' => 18, 'name' => 'Mše', 'description' => '', 'isRequired' => false],
            ['id' => 19, 'name' => 'Hry', 'description' => null, 'isRequired' => false],
            ['id' => 20, 'name' => 'Sporty', 'isRequired' => false],
            ['id' => 21, 'name' => 'Dříve', 'subtitle' => '1. blok', 'isRequired' => false],
        ])))->getSections();
        $sections = self::sectionRows($sections);

        self::assertSame(['id' => 17, 'title' => 'Vapro', 'description' => 'Na celé dopoledne', 'required' => false], $sections[17]);
        self::assertSame(['id' => 18, 'title' => 'Mše', 'description' => null, 'required' => false], $sections[18]);
        self::assertSame(['id' => 19, 'title' => 'Hry', 'description' => null, 'required' => false], $sections[19]);
        self::assertSame(['id' => 20, 'title' => 'Sporty', 'description' => null, 'required' => false], $sections[20]);
        self::assertSame(['id' => 21, 'title' => 'Dříve', 'description' => null, 'required' => false], $sections[21]);
    }

    /** A required section is one a participant has to pick in. */
    public function testSectionsCarryTheirRequiredFlag(): void
    {
        $sections = $this->answering(new Response(200, [], self::listBody(sections: [
            ['id' => 2, 'name' => 'Dílny', 'description' => null, 'isRequired' => true, 'isExclusive' => false],
            ['id' => 1, 'name' => 'Společný program', 'description' => null, 'isRequired' => false, 'isExclusive' => true],
        ])))->getSections();

        self::assertTrue($sections[2]->required, 'the deprecated isExclusive is not read');
        self::assertFalse($sections[1]->required);
        self::assertSame(['id' => 2, 'title' => 'Dílny', 'description' => null, 'required' => true], $sections[2]->toArray());
    }

    /** A kissj before API 4.0.0 is not read, and nothing but a boolean is a flag; no value it sent is quoted. */
    public function testASectionWithoutTheRequiredFlagIsADataError(): void
    {
        foreach ([
            'missing' => [],
            'only the deprecated flag' => ['isExclusive' => true],
            'null' => ['isRequired' => null],
            'a number' => ['isRequired' => 98765],
            'a string' => ['isRequired' => 'sentinelflag'],
        ] as $label => $flag) {
            try {
                $this->answering(new Response(200, [], self::listBody(sections: [['id' => 10, 'name' => 'Putování'] + $flag])))->getSections();
                self::fail(sprintf('no provider error for %s', $label));
            } catch (ProgramDataException $e) {
                self::assertSame('kissj section record has no boolean isRequired', $e->getMessage(), $label);
            }
        }
    }

    public function testOccupancyIsReadFromItsEndpoint(): void
    {
        $occupancy = $this->answering(new Response(200, [], '{"programmes":[{"id":123,"capacity":30,"enrolled":22},{"id":124,"capacity":2,"enrolled":5}]}'))->getOccupancy();

        $request = $this->lastRequest();
        self::assertSame('GET', $request->getMethod());
        self::assertSame('/v3/programme/occupancy', $request->getUri()->getPath());
        self::assertSame('Bearer secret-key', $request->getHeaderLine('Authorization'));
        self::assertFalse($request->hasHeader(self::SESSION_HEADER), 'the numbers are nobody\'s in particular');
        self::assertSame([123, 124], array_keys($occupancy));
        self::assertEquals(new Occupancy(30, 22), $occupancy[123]);
        self::assertSame([8, false], [$occupancy[123]->free(), $occupancy[123]->isFull()]);
        // an admin's assignment ignores the capacity: over it is full, never a negative number
        self::assertSame([0, true], [$occupancy[124]->free(), $occupancy[124]->isFull()]);
    }

    /** @return iterable<string, array{array<mixed>}> */
    public static function malformedOccupancy(): iterable
    {
        $row = ['id' => 98765, 'capacity' => 30, 'enrolled' => 22];
        yield 'no programmes key' => [['occupancy' => [$row]]];
        yield 'programmes not a list' => [['programmes' => ['a' => $row]]];
        yield 'programmes a string' => [['programmes' => 'sentinelvalue']];
        yield 'a row that is not an object' => [['programmes' => ['sentinelvalue']]];
        yield 'a row without an id' => [['programmes' => [['capacity' => 30, 'enrolled' => 22]]]];
        yield 'an id of zero' => [['programmes' => [['id' => 0] + $row]]];
        yield 'an id that is a string' => [['programmes' => [['id' => '98765'] + $row]]];
        yield 'no capacity' => [['programmes' => [['id' => 98765, 'enrolled' => 22]]]];
        yield 'a negative capacity' => [['programmes' => [['capacity' => -98765] + $row]]];
        yield 'an enrolled that is no integer' => [['programmes' => [['enrolled' => '98765'] + $row]]];
        yield 'a negative enrolled' => [['programmes' => [['enrolled' => -98765] + $row]]];
    }

    /** @param array<mixed> $body */
    #[DataProvider('malformedOccupancy')]
    public function testMalformedOccupancyIsADataError(array $body): void
    {
        try {
            $this->answering(self::json($body))->getOccupancy();
            self::fail('no provider error');
        } catch (ProgramDataException $e) {
            self::assertStringContainsString('the occupancy endpoint', $e->getMessage());
            self::assertStringNotContainsString('98765', $e->getMessage());
            self::assertStringNotContainsString('sentinelvalue', $e->getMessage());
        }
    }

    /** The screen asks for all three in one request, and kissj serves them in one response. */
    public function testProgrammesSectionsAndTheWindowShareOneListRequest(): void
    {
        $provider = $this->answering(new Response(200, [], self::listBody([self::programme()])));

        $provider->getPrograms();
        $provider->getSections();
        $provider->getRegistrationWindow();
        $provider->getPrograms();

        self::assertCount(1, $this->history);
    }

    public function testTheRegistrationWindowComesFromTheList(): void
    {
        $window = $this->answering(new Response(200, [], self::listBody()))->getRegistrationWindow();

        self::assertSame('2027-03-15T18:00:00+01:00', $window->start?->format(\DATE_ATOM));
        self::assertSame('2027-05-19T00:00:00+02:00', $window->end?->format(\DATE_ATOM));
        self::assertSame('Europe/Prague', $window->start?->getTimezone()->getName());
    }

    /** Either end null means "not set"; the window is still a valid answer. */
    public function testAWindowWithAMissingEndIsNotSet(): void
    {
        foreach ([['start' => null, 'end' => null], ['start' => '2027-03-15T18:00:00+01:00', 'end' => null]] as $enrolment) {
            $window = $this->answering(new Response(200, [], self::listBody(enrolment: $enrolment)))->getRegistrationWindow();

            self::assertSame('none', $window->state(new \DateTimeImmutable('2027-04-01T12:00:00+02:00')));
        }
    }

    public function testAListWithoutAUsableWindowIsAProviderError(): void
    {
        $bodies = [
            'no enrolment key' => self::listBody(enrolment: null),
            'enrolment not an object' => self::listBody(enrolment: ['2027-03-15T18:00:00+01:00']),
            'enrolment a string' => (string) json_encode(['enrolment' => 'open', 'sections' => self::SECTIONS, 'programmes' => []]),
            'only the 3.x registration key' => (string) json_encode(['registration' => self::ENROLMENT, 'sections' => self::SECTIONS, 'programmes' => []]),
            'no start key' => self::listBody(enrolment: ['end' => null]),
            'a number for a datetime' => self::listBody(enrolment: ['start' => 20270315, 'end' => null]),
            'an unparseable datetime' => self::listBody(enrolment: ['start' => 'soon', 'end' => null]),
        ];

        foreach ($bodies as $label => $body) {
            try {
                $this->answering(new Response(200, [], $body))->getRegistrationWindow();
                self::fail(sprintf('no provider error for %s', $label));
            } catch (ProgramDataException) {
                self::assertTrue(true);
            }
        }
    }

    public function testEmptyPlaceAndDescriptionBecomeNull(): void
    {
        $programs = $this->answering(new Response(200, [], self::listBody([self::programme(['place' => '', 'description' => ''])])))->getPrograms();

        self::assertNull($programs[0]->location);
        self::assertNull($programs[0]->perex);
    }

    /**
     * A rejected key answers 401 with a plain-text body. On a call without a device session
     * that is the provider failing, worded without the URI and with nothing chained.
     */
    public function testUnauthorizedIsAProviderFailure(): void
    {
        try {
            $this->answering(new Response(401, ['Content-Type' => 'text/plain'], 'Unauthorized - unknown key'))->getPrograms();
            self::fail('a 401 did not fail');
        } catch (KissjTransferException $e) {
            self::assertSame('kissj answered HTTP 401 on the list endpoint', $e->getMessage());
            self::assertNull($e->getPrevious());
        }
    }

    /**
     * The times the screen shows are the event's own wall clock, so a datetime that
     * carries no offset — the most likely thing a PHP app on the other end emits — is
     * read as Prague and not as whatever zone the server happens to run in. Inheriting
     * the process default moved every programme two hours in summer, and nothing in the
     * suite could see it: both the reading and the formatting were shifted alike.
     */
    public function testDatetimesAreAnchoredToTheEventsZoneAndNotTheServers(): void
    {
        foreach (['UTC', 'America/New_York'] as $serverZone) {
            $previous = date_default_timezone_get();
            date_default_timezone_set($serverZone);

            try {
                $programs = $this->answering(new Response(200, [], self::listBody([
                    self::programme(['id' => 1, 'start' => '2027-06-03 08:00:00', 'end' => '2027-06-03 09:00:00']),
                    self::programme(['id' => 2, 'start' => '2027-06-03T08:00:00+00:00', 'end' => '2027-06-03T09:00:00+00:00']),
                ])))->getPrograms();

                // no offset: taken at face value, as the event's own clock
                self::assertSame('2027-06-03 08:00:00', $programs[0]->toArray()['start']['date'], $serverZone);
                // an offset it does carry is converted to that same clock
                self::assertSame('2027-06-03 10:00:00', $programs[1]->toArray()['start']['date'], $serverZone);
            } finally {
                date_default_timezone_set($previous);
            }
        }
    }

    /**
     * kissj is the one untrusted boundary in the app, so a 200 carrying the wrong shape has
     * to be a provider error the module can catch — not a TypeError five frames in, which
     * is a 500 on /programy.
     */
    public function testAMalformedPayloadIsAProviderErrorAndNotACrash(): void
    {
        $list = static fn(array $programmes): string => self::listBody($programmes);
        $withSections = static fn(mixed $sections): string => (string) json_encode([
            'enrolment' => self::ENROLMENT, 'sections' => $sections, 'programmes' => [],
        ]);
        $bodies = [
            'bare list of scalars' => json_encode([1, 2, 3]),
            'bare list of programmes' => json_encode([self::programme()]),
            'not JSON' => '<html>maintenance</html>',
            'empty body' => '',
            'no programmes key' => json_encode(['enrolment' => self::ENROLMENT, 'sections' => self::SECTIONS, 'programs' => [self::programme()]]),
            'programmes not a list' => json_encode(['enrolment' => self::ENROLMENT, 'sections' => self::SECTIONS, 'programmes' => 'none']),
            'programmes a map' => json_encode(['enrolment' => self::ENROLMENT, 'sections' => self::SECTIONS, 'programmes' => ['a' => self::programme()]]),
            'record without id' => $list([['name' => 'Bez id', 'sectionId' => 1]]),
            'record without name' => $list([['id' => 1, 'sectionId' => 1]]),
            'record without sectionId' => $list([array_diff_key(self::programme(), ['sectionId' => true])]),
            'non-int sectionId' => $list([self::programme(['sectionId' => '10'])]),
            'null sectionId' => $list([self::programme(['sectionId' => null])]),
            'non-bool isAutoenrolled' => $list([self::programme(['isAutoenrolled' => 'yes'])]),
            'non-bool isOpen' => $list([self::programme(['isOpen' => 'yes'])]),
            'no sections key' => json_encode(['enrolment' => self::ENROLMENT, 'programmes' => [self::programme()]]),
            'no enrolment key' => self::listBody([self::programme()], enrolment: null),
            'sections not a list' => $withSections('none'),
            'sections a map' => $withSections(['a' => self::SECTIONS[0]]),
            'section not an object' => $withSections([10]),
            'section without id' => $withSections([['name' => 'Bez id', 'isRequired' => false]]),
            'section with a non-int id' => $withSections([['id' => '10', 'name' => 'Putování', 'isRequired' => false]]),
            'section without name' => $withSections([['id' => 10, 'isRequired' => false]]),
            'section with a non-string name' => $withSections([['id' => 10, 'name' => 7, 'isRequired' => false]]),
            'section with a non-string description' => $withSections([['id' => 10, 'name' => 'P', 'description' => 3, 'isRequired' => false]]),
        ];

        foreach ($bodies as $label => $body) {
            foreach (['getPrograms', 'getSections', 'getRegistrationWindow'] as $method) {
                try {
                    $this->answering(new Response(200, [], (string) $body))->$method();
                    self::fail(sprintf('%s: no provider error for %s', $method, $label));
                } catch (ProgramDataException) {
                    self::assertTrue(true);
                }
            }
        }
    }

    public function testTheSessionReadSendsTheDeviceSessionAndMapsTheParticipant(): void
    {
        $participant = $this->answering(self::session(['id' => 4711, 'nickname' => 'Jana'], [self::programme([
            'id' => 7,
            'sectionId' => 1,
            'start' => '2027-06-03T15:00:00+02:00',
            'end' => '2027-06-03T16:00:00+02:00',
            'isAutoenrolled' => true,
        ])]))->getParticipant(self::TOKEN);

        $request = $this->lastRequest();
        self::assertSame('GET', $request->getMethod());
        self::assertSame('/v3/programme/participant/session', $request->getUri()->getPath());
        self::assertSame('Bearer secret-key', $request->getHeaderLine('Authorization'));
        self::assertSame(self::TOKEN, $request->getHeaderLine(self::SESSION_HEADER));
        self::assertStringNotContainsString(self::TOKEN, (string) $request->getUri(), 'the token travels in the header only');

        self::assertSame(4711, $participant->id);
        self::assertSame('Jana', $participant->nickname);
        self::assertSame([7], array_column($participant->programmes, 'id'));
        self::assertSame('2027-06-03 15:00:00', $participant->programmes[0]->toArray()['start']['date']);
        self::assertSame(['id' => 1], $participant->programmes[0]->toArray()['section']);
        self::assertTrue($participant->programmes[0]->preregistered);
    }

    public function testANullNicknameStaysNull(): void
    {
        foreach ([['id' => 1, 'nickname' => null], ['id' => 1], ['id' => 1, 'nickname' => '']] as $record) {
            self::assertNull($this->answering(self::session($record))->getParticipant(self::TOKEN)->nickname);
        }
    }

    public function testAParticipantWithoutAUsableIdIsAProviderError(): void
    {
        $bodies = [
            'no id' => ['participant' => ['nickname' => 'Jana'], 'programmes' => []],
            'a string id' => ['participant' => ['id' => '4711', 'nickname' => 'Jana'], 'programmes' => []],
            'a float id' => ['participant' => ['id' => 4711.5], 'programmes' => []],
            'id 0' => ['participant' => ['id' => 0], 'programmes' => []],
            'a negative id' => ['participant' => ['id' => -3], 'programmes' => []],
            'no participant' => ['programmes' => []],
            'participant not an object' => ['participant' => 4711, 'programmes' => []],
            'a nickname that is a number' => ['participant' => ['id' => 4711, 'nickname' => 7], 'programmes' => []],
            'no programmes key' => ['participant' => ['id' => 4711] + self::NO_REGISTRATION],
            'programmes not a list' => ['participant' => ['id' => 4711] + self::NO_REGISTRATION, 'programmes' => 7],
            'bare list' => [self::programme()],
        ];

        foreach ($bodies as $label => $body) {
            try {
                $this->answering(self::json($body))->getParticipant(self::TOKEN);
                self::fail(sprintf('no provider error for %s', $label));
            } catch (ProgramDataException $e) {
                self::assertStringNotContainsString(self::TOKEN, $e->getMessage(), $label);
            }
        }
    }

    /** The contract's "session gone": a 401 with an empty body, and the token in no message. */
    public function testA401OnASessionCallIsAnExpiredSession(): void
    {
        $calls = [
            'getParticipant' => static fn(KissjProgramProvider $p) => $p->getParticipant(self::TOKEN),
            'register' => static fn(KissjProgramProvider $p) => $p->register(self::TOKEN, 5),
            'unregister' => static fn(KissjProgramProvider $p) => $p->unregister(self::TOKEN, 5),
            'revokeSession' => static fn(KissjProgramProvider $p) => $p->revokeSession(self::TOKEN),
        ];

        foreach ($calls as $label => $call) {
            try {
                $call($this->answering(new Response(401)));
                self::fail(sprintf('%s: a 401 did not expire the session', $label));
            } catch (SessionExpiredException $e) {
                self::assertSame('Device session is no longer valid', $e->getMessage(), $label);
                self::assertStringNotContainsString(self::TOKEN, $e->getMessage(), $label);
                self::assertNull($e->getPrevious(), $label);
            }
        }
    }

    /**
     * A rejected API key is a 401 too, but with kissj's plain-text body. That is the
     * provider failing, not the reader's session: taking it for one would log out every
     * reader of the event at once.
     */
    public function testA401WithABodyOnASessionCallIsAnOutage(): void
    {
        try {
            $this->answering(new Response(401, ['Content-Type' => 'text/plain'], 'Unauthorized - unknown key'))->getParticipant(self::TOKEN);
            self::fail('a 401 with a body did not fail');
        } catch (KissjTransferException $e) {
            self::assertSame('kissj answered HTTP 401 on the session endpoint', $e->getMessage());
        }
    }

    /** @return iterable<string, array{\Throwable|Response, int|null, string}> kissj's failure, the status and the message the provider gives it */
    public static function transferFailures(): iterable
    {
        $request = new Request('GET', 'https://kissj.example/v3/programme/occupancy');
        $partial = new Response(200, ['Content-Length' => '500'], '{"programmes":[');
        yield 'an HTTP error' => [new Response(500), 500, 'kissj answered HTTP 500 on the occupancy endpoint'];
        yield 'no connection' => [new ConnectException('refused', $request), null, 'kissj could not be reached on the occupancy endpoint (ConnectException)'];
        yield 'a timeout after the headers' => [new ResponseTimeoutException('timed out', $request, $partial), null, 'kissj could not be reached on the occupancy endpoint (ResponseTimeoutException)'];
        yield 'a transfer cut short' => [new ResponseTransferException('cut', $request, $partial), null, 'kissj could not be reached on the occupancy endpoint (ResponseTransferException)'];
    }

    /** Headers alone are no answer: the cache opens its breaker on a null status, so a stalled kissj costs one timeout, not one per request. */
    #[DataProvider('transferFailures')]
    public function testATransferFailureHasAStatusOnlyWhenKissjAnswered(\Throwable|Response $failure, ?int $status, string $message): void
    {
        try {
            $this->answering($failure)->getOccupancy();
            self::fail('no failure');
        } catch (KissjTransferException $e) {
            self::assertSame($status, $e->status);
            self::assertSame($message, $e->getMessage());
        }
    }

    /** A body that never arrived is not the empty one that says the session is gone, nor half a refusal one. */
    public function testATransferCutShortIsNeitherAnExpiredSessionNorARefusal(): void
    {
        $request = new Request('POST', 'https://kissj.example/v3/programme/5/enrol');
        foreach ([new Response(401), new Response(400, [], '{"error":"full"}')] as $partial) {
            try {
                $this->answering(new ResponseTimeoutException('timed out', $request, $partial))->register(self::TOKEN, 5);
                self::fail('no failure');
            } catch (KissjTransferException $e) {
                self::assertNull($e->status);
            }
        }
    }

    /** Every message — and every chained one — reaches logs and Sentry. */
    public function testAFailedSessionCallCarriesTheTokenInNoMessage(): void
    {
        $uri = 'https://kissj.example/v3/programme/participant/session';
        $expected = [
            'HTTP 500' => 'kissj answered HTTP 500 on the session endpoint',
            'HTTP 404' => 'kissj answered HTTP 404 on the session endpoint',
            'timeout' => 'kissj could not be reached on the session endpoint (ConnectException)',
            'not JSON' => 'kissj sent something other than a JSON object for the session endpoint',
        ];
        foreach ([
            'HTTP 500' => new Response(500, [], 'boom ' . self::TOKEN),
            'HTTP 404' => new Response(404, [], ''),
            'timeout' => new ConnectException('cURL error 28: Operation timed out for ' . $uri, new Request('GET', $uri, [self::SESSION_HEADER => self::TOKEN])),
            'not JSON' => new Response(200, [], 'not json'),
        ] as $case => $answer) {
            try {
                $this->answering($answer)->getParticipant(self::TOKEN);
                self::fail($case . ' did not fail');
            } catch (ProgramUnavailableException|ProgramDataException $e) {
                self::assertSame($expected[$case], $e->getMessage(), $case);
                self::assertNull($e->getPrevious(), $case);
                self::assertStringNotContainsString(self::TOKEN, $e->getMessage(), $case);
            }
        }
    }

    public function testParticipantIdsForAProgrammeComeFromTheParticipantsEndpoint(): void
    {
        $ids = $this->answering(self::json(['participantIds' => [4711, 4712, 4711]]))->getParticipantIdsForProgramme(42);

        $request = $this->lastRequest();
        self::assertSame('GET', $request->getMethod());
        self::assertSame('/v3/programme/42/participants', $request->getUri()->getPath());
        self::assertSame('Bearer secret-key', $request->getHeaderLine('Authorization'));
        self::assertSame([4711, 4712], $ids);
    }

    public function testAnEmptyListOfParticipantsIsAnAnswer(): void
    {
        self::assertSame([], $this->answering(self::json(['participantIds' => []]))->getParticipantIdsForProgramme(42));
    }

    public function testParticipantsThatAreNotAListOfIdsAreAProviderError(): void
    {
        $bodies = [
            'the 1.0 answer' => ['tieCodes' => ['KORBO1']],
            'a number' => ['participantIds' => 4711],
            'a string in the list' => ['participantIds' => ['4711']],
            'a float in the list' => ['participantIds' => [4711.5]],
            'a map' => ['participantIds' => ['a' => 4711]],
            'no key' => [],
        ];

        foreach ($bodies as $label => $body) {
            try {
                $this->answering(self::json($body))->getParticipantIdsForProgramme(42);
                self::fail(sprintf('no provider error for %s', $label));
            } catch (ProgramDataException) {
                self::assertTrue(true);
            }
        }
    }

    public function testAFailedParticipantsCallSurfacesAsAnOutage(): void
    {
        foreach ([new Response(500), new Response(404)] as $answer) {
            try {
                $this->answering($answer)->getParticipantIdsForProgramme(42);
                self::fail('the failure was swallowed');
            } catch (KissjTransferException $e) {
                self::assertStringContainsString('on the programme participants endpoint', $e->getMessage());
            }
        }
    }

    public function testRolesAreReadFromTheRolesEndpoint(): void
    {
        $roles = $this->answering(self::json(['roles' => [
            ['role' => 'tl', 'participantIds' => [5, 12]],
            ['role' => 'ist', 'participantIds' => [3, 9, 9]],
        ]]))->getRoles();

        $request = $this->lastRequest();
        self::assertSame('GET', $request->getMethod());
        self::assertSame('/v3/participant/roles', $request->getUri()->getPath());
        self::assertSame('Bearer secret-key', $request->getHeaderLine('Authorization'));
        self::assertEquals([new RoleGroup('tl', [5, 12]), new RoleGroup('ist', [3, 9])], $roles);
        self::assertSame([3, 9], $roles[1]->participantIds, 'duplicates dropped, a list again');
    }

    public function testAnEmptyRoleListIsNoRoles(): void
    {
        self::assertSame([], $this->answering(self::json(['roles' => []]))->getRoles());
    }

    /** @return iterable<string, array{array<mixed>}> */
    public static function malformedRoles(): iterable
    {
        yield 'no roles key' => [['groups' => [['role' => 'sentinelrole', 'participantIds' => [98765]]]]];
        yield 'roles an object' => [['roles' => ['sentinelrole' => [98765]]]];
        yield 'a row that is not an object' => [['roles' => ['sentinelrole']]];
        yield 'a row without a role' => [['roles' => [['participantIds' => [98765]]]]];
        yield 'an empty role' => [['roles' => [['role' => '', 'participantIds' => [98765]]]]];
        yield 'a role that is a number' => [['roles' => [['role' => 98765, 'participantIds' => [1]]]]];
        yield 'participantIds missing' => [['roles' => [['role' => 'sentinelrole']]]];
        yield 'participantIds not a list' => [['roles' => [['role' => 'sentinelrole', 'participantIds' => ['a' => 98765]]]]];
        yield 'participantIds a number' => [['roles' => [['role' => 'sentinelrole', 'participantIds' => 98765]]]];
        yield 'an id that is a string' => [['roles' => [['role' => 'sentinelrole', 'participantIds' => ['98765']]]]];
        yield 'an id that is a float' => [['roles' => [['role' => 'sentinelrole', 'participantIds' => [98765.5]]]]];
    }

    /** @param array<mixed> $body */
    #[DataProvider('malformedRoles')]
    public function testMalformedRolesAreADataError(array $body): void
    {
        try {
            $this->answering(self::json($body))->getRoles();
            self::fail('no provider error');
        } catch (ProgramDataException $e) {
            self::assertStringContainsString('the roles endpoint', $e->getMessage());
            self::assertStringNotContainsString('sentinelrole', $e->getMessage());
            self::assertStringNotContainsString('98765', $e->getMessage());
        }
    }

    /** A kissj without contract 4.1 has no roles endpoint: that is an outage like any other. */
    public function testA404OnTheRolesEndpointIsUnavailable(): void
    {
        try {
            $this->answering(new Response(404))->getRoles();
            self::fail('a 404 did not fail');
        } catch (ProgramUnavailableException $e) {
            self::assertInstanceOf(KissjTransferException::class, $e);
            self::assertSame('kissj answered HTTP 404 on the roles endpoint', $e->getMessage());
        }
    }

    public function testTheParticipantCarriesItsRole(): void
    {
        $participant = $this->answering(self::session(['id' => 7, 'nickname' => 'Vlk', 'role' => 'ist']))->getParticipant(self::TOKEN);

        self::assertSame('ist', $participant->role);
    }

    /** A 4.0 kissj sends no `role`: no role, as `null` and `""` are. */
    public function testAParticipantWithoutARoleKeyHasNoRole(): void
    {
        foreach ([['id' => 7], ['id' => 7, 'role' => null], ['id' => 7, 'role' => '']] as $record) {
            self::assertNull($this->answering(self::session($record))->getParticipant(self::TOKEN)->role);
        }

        try {
            $this->answering(self::session(['id' => 7, 'role' => 98765]))->getParticipant(self::TOKEN);
            self::fail('a role that is a number was accepted');
        } catch (ProgramDataException $e) {
            self::assertStringNotContainsString('98765', $e->getMessage());
        }
    }

    public function testSubcampGroupsAreReadFromTheSubcampsEndpoint(): void
    {
        $groups = $this->answering(self::json(['subcamps' => [
            ['subcamp' => 'orange', 'participantIds' => [5, 12]],
            ['subcamp' => 'green', 'participantIds' => [3, 9, 9]],
        ]]))->getSubcampGroups();

        $request = $this->lastRequest();
        self::assertSame('GET', $request->getMethod());
        self::assertSame('/v3/participant/subcamps', $request->getUri()->getPath());
        self::assertSame('Bearer secret-key', $request->getHeaderLine('Authorization'));
        self::assertEquals([new SubcampGroup('orange', [5, 12]), new SubcampGroup('green', [3, 9])], $groups);
        self::assertSame([3, 9], $groups[1]->participantIds, 'duplicates dropped, a list again');
    }

    public function testAnEmptySubcampListIsNoSubcamps(): void
    {
        self::assertSame([], $this->answering(self::json(['subcamps' => []]))->getSubcampGroups());
    }

    /** @return iterable<string, array{array<mixed>}> */
    public static function malformedSubcampGroups(): iterable
    {
        yield 'no subcamps key' => [['groups' => [['subcamp' => 'sentinelcamp', 'participantIds' => [98765]]]]];
        yield 'subcamps an object' => [['subcamps' => ['sentinelcamp' => [98765]]]];
        yield 'a row that is not an object' => [['subcamps' => ['sentinelcamp']]];
        yield 'a row without a subcamp' => [['subcamps' => [['participantIds' => [98765]]]]];
        yield 'an empty subcamp' => [['subcamps' => [['subcamp' => '', 'participantIds' => [98765]]]]];
        yield 'a subcamp that is a number' => [['subcamps' => [['subcamp' => 98765, 'participantIds' => [1]]]]];
        yield 'participantIds missing' => [['subcamps' => [['subcamp' => 'sentinelcamp']]]];
        yield 'participantIds not a list' => [['subcamps' => [['subcamp' => 'sentinelcamp', 'participantIds' => ['a' => 98765]]]]];
        yield 'an id that is a string' => [['subcamps' => [['subcamp' => 'sentinelcamp', 'participantIds' => ['98765']]]]];
        yield 'a subcamp listed twice' => [['subcamps' => [
            ['subcamp' => 'sentinelcamp', 'participantIds' => [98765]],
            ['subcamp' => 'sentinelcamp', 'participantIds' => [1]],
        ]]];
    }

    /** @param array<mixed> $body */
    #[DataProvider('malformedSubcampGroups')]
    public function testMalformedSubcampGroupsAreADataError(array $body): void
    {
        try {
            $this->answering(self::json($body))->getSubcampGroups();
            self::fail('no provider error');
        } catch (ProgramDataException $e) {
            self::assertStringContainsString('the subcamps endpoint', $e->getMessage());
            self::assertStringNotContainsString('sentinelcamp', $e->getMessage());
            self::assertStringNotContainsString('98765', $e->getMessage());
        }
    }

    /** A kissj without contract 4.2 has no subcamps endpoint: that is an outage like any other. */
    public function testA404OnTheSubcampsEndpointIsUnavailable(): void
    {
        try {
            $this->answering(new Response(404))->getSubcampGroups();
            self::fail('a 404 did not fail');
        } catch (ProgramUnavailableException $e) {
            self::assertInstanceOf(KissjTransferException::class, $e);
            self::assertSame('kissj answered HTTP 404 on the subcamps endpoint', $e->getMessage());
        }
    }

    public function testTheParticipantCarriesItsSubcamp(): void
    {
        $participant = $this->answering(self::session(['id' => 7, 'nickname' => 'Vlk', 'role' => 'tl', 'subcamp' => 'orange']))->getParticipant(self::TOKEN);

        self::assertSame('orange', $participant->subcamp);
        self::assertSame('tl', $participant->role);
    }

    /** A 4.1 kissj sends no `subcamp`: no subcamp, as `null` and `""` are. */
    public function testAParticipantWithoutASubcampKeyHasNoSubcamp(): void
    {
        foreach ([['id' => 7], ['id' => 7, 'subcamp' => null], ['id' => 7, 'subcamp' => '']] as $record) {
            self::assertNull($this->answering(self::session($record))->getParticipant(self::TOKEN)->subcamp);
        }

        try {
            $this->answering(self::session(['id' => 7, 'subcamp' => 98765]))->getParticipant(self::TOKEN);
            self::fail('a subcamp that is a number was accepted');
        } catch (ProgramDataException $e) {
            self::assertStringNotContainsString('98765', $e->getMessage());
        }
    }

    /**
     * The registration tests compare with assertTrue() and get closures from their data
     * providers: a failure must not print a code, though the ones here are invented.
     */
    public function testTheParticipantCarriesItsRegistration(): void
    {
        $registration = $this->answering(self::session(self::registered()))->getParticipant(self::TOKEN)->registration;

        self::assertNotNull($registration);
        self::assertSame('paid', $registration->status);
        self::assertTrue($registration->personalCode === 'QWERTZ', 'the personal code');
        self::assertTrue($registration->entryCode === self::ENTRY_CODE, 'the entry code');
        self::assertEquals(new Group('troop', 'Stopaři', 'Petr Novák - Bobr', '+420 777 123 456'), $registration->group);
        self::assertCount(1, $registration->deals);
        self::assertFalse($registration->deals[0]->done);
        self::assertTrue($registration->deals[0] == new Deal('sfh', 'Bezpečný skauting', false, self::DEAL_URL), 'the deal');
    }

    public function testAnEmptyRegistrationIsARegistration(): void
    {
        foreach (['open', 'closed', 'approved', 'paid'] as $status) {
            self::assertEquals(
                new Registration($status, null, null, null, []),
                $this->answering(self::session(['id' => 7, 'status' => $status]))->getParticipant(self::TOKEN)->registration,
            );
        }
        $done = ['slug' => 'sfh', 'name' => 'Bezpečný skauting', 'isDone' => true, 'url' => null];
        // a slug sent twice would be two items under one key: the first stays, and the read holds
        self::assertEquals(
            [new Deal('sfh', 'Bezpečný skauting', true, null), new Deal('7', 'Dotazník', false, null)],
            $this->answering(self::session(['id' => 7, 'deals' => [$done, ['slug' => '7', 'name' => 'Dotazník', 'isDone' => false, 'url' => null], ['name' => 'Podruhé', 'isDone' => false] + $done]]))->getParticipant(self::TOKEN)->registration?->deals,
        );
        self::assertEquals(
            [new Deal('sfh', 'Bezpečný skauting', true, null)],
            $this->answering(self::session(['id' => 7, 'deals' => [$done]]))->getParticipant(self::TOKEN)->registration?->deals,
        );
    }

    /** @return iterable<string, array{string}> */
    public static function blankNames(): iterable
    {
        yield 'empty' => [''];
        yield 'plain blanks' => ["  \t"];
        yield 'a non-breaking space' => ["\u{a0}"];
        yield 'an ideographic space' => ["\u{3000}"];
    }

    /**
     * A leader types the name, and kissj's trim() keeps the Unicode spaces: such a group is
     * none, and the reader keeps everything else instead of losing the whole read.
     */
    #[DataProvider('blankNames')]
    public function testAGroupWithABlankNameIsNoGroup(string $name): void
    {
        $record = ['group' => ['kind' => 'troop', 'name' => $name, 'leaderName' => 'Petr Novák', 'leaderPhone' => null]] + self::registered();
        $registration = $this->answering(self::session($record))->getParticipant(self::TOKEN)->registration;

        self::assertNotNull($registration);
        self::assertNull($registration->group);
        self::assertSame('paid', $registration->status);
        self::assertTrue($registration->entryCode === self::ENTRY_CODE, 'the entry code');
        self::assertCount(1, $registration->deals);
        // and the cache entry's row reads back the same
        self::assertNull($registration->toArray()['group']);
        self::assertTrue(Registration::fromArray($registration->toArray()) == $registration, 'the round trip');
    }

    /** What a person types may be blank anywhere in the three reads without failing one. */
    #[DataProvider('blankNames')]
    public function testNoOtherTypedValueFailsAReadForBeingBlank(string $blank): void
    {
        $participant = $this->answering(self::session(
            ['id' => 7, 'nickname' => $blank, 'subcamp' => $blank, 'group' => ['kind' => 'patrol', 'name' => 'Vlci', 'leaderName' => $blank, 'leaderPhone' => $blank]],
            [self::programme(['name' => $blank, 'description' => $blank, 'place' => $blank])],
        ))->getParticipant(self::TOKEN);
        self::assertEquals(new Group('patrol', 'Vlci', null, null), $participant->registration?->group);
        self::assertCount(1, $participant->programmes);

        self::assertCount(1, $this->answering(self::json(['participants' => [
            ['id' => 7, 'role' => 'tl', 'subcamp' => $blank, 'programmeIds' => []],
        ]]))->getEnrolments());
    }

    /** kissj sends null for a leader without a name; a blank one names nobody either. */
    public function testALeaderWithoutANameIsNull(): void
    {
        foreach ([null, '', '  ', "\t\n", "\u{a0}"] as $name) {
            $group = $this->answering(self::session(['id' => 7, 'group' => ['kind' => 'patrol', 'name' => 'Vlci', 'leaderName' => $name, 'leaderPhone' => null]]))
                ->getParticipant(self::TOKEN)->registration?->group;
            self::assertEquals(new Group('patrol', 'Vlci', null, null), $group);
        }
    }

    public function testTheGroupCarriesItsLeadersPhone(): void
    {
        $registration = $this->answering(self::json((array) json_decode(
            '{"participant": {"id": 7, "nickname": "Vlk", "status": "paid", "personalCode": null, "entryCode": null, "deals": [],
              "group": {"kind": "patrol", "name": "Vlci", "leaderName": "Petr Novák", "leaderPhone": "+420 777 123 456"}}, "programmes": []}',
            true,
        )))->getParticipant(self::TOKEN)->registration;

        self::assertSame('+420 777 123 456', $registration?->group?->leaderPhone);
        self::assertEquals($registration, Registration::fromArray($registration->toArray()), 'the round trip');
    }

    /** kissj sends null for the leader itself and for one without a phone; a blank one is no phone either. */
    public function testABlankLeaderPhoneIsNull(): void
    {
        foreach ([null, '', '  ', "\t\n", "\u{a0}"] as $phone) {
            $group = $this->answering(self::session(['id' => 7, 'group' => ['kind' => 'patrol', 'name' => 'Vlci', 'leaderName' => 'Petr Novák', 'leaderPhone' => $phone]]))
                ->getParticipant(self::TOKEN)->registration?->group;
            self::assertEquals(new Group('patrol', 'Vlci', 'Petr Novák', null), $group);
        }
    }

    /** @return iterable<string, array{\Closure(array<string, mixed>): array<string, mixed>, string}> what breaks registered(), and the key the message names */
    public static function malformedRegistrations(): iterable
    {
        foreach (['status', 'personalCode', 'entryCode', 'group', 'deals'] as $key) {
            yield 'no ' . $key => [static fn(array $p): array => array_diff_key($p, [$key => true]), $key];
        }
        $with = static fn(string $key, mixed $value): \Closure => static fn(array $p): array => [$key => $value] + $p;
        $group = static fn(array $change): \Closure => static fn(array $p): array => ['group' => $change + $p['group']] + $p;
        $deal = static fn(array $change): \Closure => static fn(array $p): array => ['deals' => [$change + $p['deals'][0]]] + $p;
        $without = static fn(string $key): \Closure => static fn(array $p): array => ['deals' => [array_diff_key($p['deals'][0], [$key => true])]] + $p;

        yield 'a cancelled status' => [$with('status', 'sentinelvalue'), 'status'];
        yield 'a null status' => [$with('status', null), 'status'];
        yield 'an empty personalCode' => [$with('personalCode', ''), 'personalCode'];
        yield 'a personalCode that is a number' => [$with('personalCode', 98765), 'personalCode'];
        yield 'an empty entryCode' => [$with('entryCode', ''), 'entryCode'];
        yield 'an entryCode that is a list' => [$with('entryCode', [self::ENTRY_CODE]), 'entryCode'];
        yield 'a group that is a string' => [$with('group', 'sentinelvalue'), 'group'];
        yield 'a group without a name' => [static fn(array $p): array => ['group' => ['kind' => 'troop', 'leaderName' => null]] + $p, 'name'];
        yield 'a group with a null name' => [$group(['name' => null]), 'name'];
        yield 'a group with a name that is a number' => [$group(['name' => 98765]), 'name'];
        yield 'a group of another kind with a blank name' => [$group(['kind' => 'sentinelvalue', 'name' => ' ']), 'kind'];
        yield 'a group with a blank name and no usable leaderName' => [$group(['name' => ' ', 'leaderName' => 98765]), 'leaderName'];
        yield 'a group of another kind' => [$group(['kind' => 'sentinelvalue']), 'kind'];
        yield 'a group without a leaderName' => [static fn(array $p): array => ['group' => ['kind' => 'troop', 'name' => 'Stopaři']] + $p, 'leaderName'];
        yield 'a leaderName that is a number' => [$group(['leaderName' => 98765]), 'leaderName'];
        yield 'a group without a leaderPhone' => [static fn(array $p): array => ['group' => array_diff_key($p['group'], ['leaderPhone' => true])] + $p, 'leaderPhone'];
        yield 'a leaderPhone that is a number' => [$group(['leaderPhone' => 98765]), 'leaderPhone'];
        yield 'a group with a blank name and no usable leaderPhone' => [$group(['name' => ' ', 'leaderPhone' => 98765]), 'leaderPhone'];
        yield 'deals null' => [$with('deals', null), 'deals'];
        yield 'deals an object' => [static fn(array $p): array => ['deals' => $p['deals'][0]] + $p, 'deals'];
        yield 'a deal that is a string' => [$with('deals', ['sentinelvalue']), 'deal'];
        yield 'a deal without a slug' => [$without('slug'), 'slug'];
        yield 'a deal with an empty slug' => [$deal(['slug' => '']), 'slug'];
        yield 'a deal without a name' => [$without('name'), 'name'];
        yield 'an isDone that is a number' => [$deal(['isDone' => 1]), 'isDone'];
        yield 'a deal without isDone' => [$without('isDone'), 'isDone'];
        yield 'a deal without a url' => [$without('url'), 'url'];
        yield 'an empty url' => [$deal(['url' => '']), 'url'];
        yield 'a javascript url' => [$deal(['url' => 'javascript:sentinelvalue']), 'url'];
        yield 'a relative url' => [$deal(['url' => '/sentinelvalue']), 'url'];
        yield 'a url with a space' => [$deal(['url' => 'https://deal.example/ sentinelvalue']), 'url'];
        yield 'a url that is a number' => [$deal(['url' => 98765]), 'url'];
    }

    /** The message of the data error registered() broken by $break ends in; fails without one. */
    private function registrationError(\Closure $break): ProgramDataException
    {
        try {
            $this->answering(self::json(['participant' => $break(self::registered()), 'programmes' => []]))->getParticipant(self::TOKEN);
        } catch (ProgramDataException $e) {
            return $e;
        }
        self::fail('no provider error');
    }

    #[DataProvider('malformedRegistrations')]
    public function testARegistrationKeyOfTheWrongShapeIsADataError(\Closure $break, string $key): void
    {
        $message = $this->registrationError($break)->getMessage();

        self::assertMatchesRegularExpression('/\b' . $key . '\b/', $message);
        self::assertStringEndsWith('for the session endpoint', $message);
        self::assertStringNotContainsString('sentinelvalue', $message);
        self::assertStringNotContainsString('98765', $message);
    }

    /** Sentry sends messages unscrubbed: whatever key is wrong, the secrets beside it stay out. */
    #[DataProvider('malformedRegistrations')]
    public function testNoExceptionMessageCarriesTheEntryCode(\Closure $break, string $key): void
    {
        $e = $this->registrationError($break);

        self::assertNull($e->getPrevious());
        foreach (['entry code' => self::ENTRY_CODE, 'deal link' => self::DEAL_URL, 'deal token' => 'token=t1', 'personal code' => 'QWERTZ', 'leader phone' => '777 123 456', 'session token' => self::TOKEN] as $what => $secret) {
            self::assertFalse(str_contains($e->getMessage(), $secret), 'the message on ' . $key . ' carries the ' . $what);
        }
        self::assertSame([], $this->log->getRecords(), 'nothing is logged');
    }

    public function testPendingDealsAreReadFromTheirEndpoint(): void
    {
        $deals = $this->answering(self::json(['deals' => [
            ['slug' => 'sfh', 'name' => 'Bezpečný skauting', 'participantIds' => [3, 9, 9, 41]],
            ['slug' => 'form', 'name' => 'Dotazník', 'participantIds' => []],
        ]]))->getPendingDeals();

        $request = $this->lastRequest();
        self::assertSame('GET', $request->getMethod());
        self::assertSame('/v3/participant/deals', $request->getUri()->getPath());
        self::assertSame('Bearer secret-key', $request->getHeaderLine('Authorization'));
        self::assertFalse($request->hasHeader(self::SESSION_HEADER));
        self::assertEquals([new DealGroup('sfh', 'Bezpečný skauting', [3, 9, 41]), new DealGroup('form', 'Dotazník', [])], $deals);
        self::assertSame([3, 9, 41], $deals[0]->participantIds, 'duplicates dropped, a list again');
        self::assertSame([], $this->answering(self::json(['deals' => []]))->getPendingDeals());
    }

    /** @return iterable<string, array{array<mixed>}> */
    public static function malformedPendingDeals(): iterable
    {
        $row = ['slug' => 'sentinelvalue', 'name' => 'sentinelvalue', 'participantIds' => [98765]];
        yield 'no deals key' => [['groups' => [$row]]];
        yield 'deals an object' => [['deals' => ['a' => $row]]];
        yield 'a row that is not an object' => [['deals' => ['sentinelvalue']]];
        yield 'a row without a slug' => [['deals' => [array_diff_key($row, ['slug' => 0])]]];
        yield 'an empty slug' => [['deals' => [['slug' => ''] + $row]]];
        yield 'a row without a name' => [['deals' => [array_diff_key($row, ['name' => 0])]]];
        yield 'a name that is a number' => [['deals' => [['name' => 98765] + $row]]];
        yield 'participantIds missing' => [['deals' => [array_diff_key($row, ['participantIds' => 0])]]];
        yield 'participantIds not a list' => [['deals' => [['participantIds' => ['a' => 98765]] + $row]]];
        yield 'an id that is a string' => [['deals' => [['participantIds' => ['98765']] + $row]]];
        yield 'a deal listed twice' => [['deals' => [$row, $row]]];
    }

    /** @param array<mixed> $body */
    #[DataProvider('malformedPendingDeals')]
    public function testMalformedPendingDealsAreADataError(array $body): void
    {
        try {
            $this->answering(self::json($body))->getPendingDeals();
            self::fail('no provider error');
        } catch (ProgramDataException $e) {
            self::assertStringContainsString('the deals endpoint', $e->getMessage());
            self::assertStringNotContainsString('sentinelvalue', $e->getMessage());
            self::assertStringNotContainsString('98765', $e->getMessage());
        }
    }

    public function testEnrolmentsAreReadFromTheirEndpoint(): void
    {
        $enrolments = $this->answering(self::json(['participants' => [
            ['id' => 4711, 'role' => 'tp', 'subcamp' => 'orange', 'programmeIds' => [12, 40, 40, 41]],
            ['id' => 4712, 'role' => null, 'subcamp' => null, 'programmeIds' => []],
        ]]))->getEnrolments();

        $request = $this->lastRequest();
        self::assertSame('GET', $request->getMethod());
        self::assertSame('/v3/programme/enrolments', $request->getUri()->getPath());
        self::assertSame('Bearer secret-key', $request->getHeaderLine('Authorization'));
        self::assertFalse($request->hasHeader(self::SESSION_HEADER));
        self::assertEquals([new ParticipantEnrolment(4711, 'tp', 'orange', [12, 40, 41]), new ParticipantEnrolment(4712, null, null, [])], $enrolments);
        self::assertSame([12, 40, 41], $enrolments[0]->programmeIds, 'duplicates dropped, a list again');
        self::assertSame([], $this->answering(self::json(['participants' => []]))->getEnrolments());
    }

    /** @return iterable<string, array{array<mixed>}> */
    public static function malformedEnrolments(): iterable
    {
        $row = ['id' => 98765, 'role' => 'sentinelvalue', 'subcamp' => 'sentinelvalue', 'programmeIds' => [98765]];
        yield 'no participants key' => [['enrolments' => [$row]]];
        yield 'participants an object' => [['participants' => ['a' => $row]]];
        yield 'a row that is not an object' => [['participants' => ['sentinelvalue']]];
        yield 'a row without an id' => [['participants' => [array_diff_key($row, ['id' => 0])]]];
        yield 'an id that is a string' => [['participants' => [['id' => '98765'] + $row]]];
        yield 'an id of zero' => [['participants' => [['id' => 0] + $row]]];
        yield 'no role key' => [['participants' => [array_diff_key($row, ['role' => 0])]]];
        yield 'a role that is a number' => [['participants' => [['role' => 98765] + $row]]];
        yield 'no subcamp key' => [['participants' => [array_diff_key($row, ['subcamp' => 0])]]];
        yield 'a subcamp that is a number' => [['participants' => [['subcamp' => 98765] + $row]]];
        yield 'programmeIds missing' => [['participants' => [array_diff_key($row, ['programmeIds' => 0])]]];
        yield 'programmeIds not a list' => [['participants' => [['programmeIds' => ['a' => 98765]] + $row]]];
        yield 'a programme id that is a string' => [['participants' => [['programmeIds' => ['98765']] + $row]]];
        yield 'a participant listed twice' => [['participants' => [$row, $row]]];
    }

    /** @param array<mixed> $body */
    #[DataProvider('malformedEnrolments')]
    public function testMalformedEnrolmentsAreADataError(array $body): void
    {
        try {
            $this->answering(self::json($body))->getEnrolments();
            self::fail('no provider error');
        } catch (ProgramDataException $e) {
            self::assertStringContainsString('the enrolments endpoint', $e->getMessage());
            self::assertStringNotContainsString('sentinelvalue', $e->getMessage());
            self::assertStringNotContainsString('98765', $e->getMessage());
        }
    }

    public function testTheListsTargetsAreMapped(): void
    {
        $programmes = $this->answering(new Response(200, [], self::listBody([
            self::programme(['targetRoles' => ['pl', 'tl'], 'targetSubcamps' => ['orange', 'green']]),
            array_diff_key(self::programme(['id' => 6]), ['targetRoles' => true]),
            self::programme(['id' => 7, 'targetRoles' => [], 'targetSubcamps' => []]),
        ])))->getPrograms();

        self::assertSame(['pl', 'tl'], $programmes[0]->targetRoles);
        self::assertSame(['orange', 'green'], $programmes[0]->targetSubcamps);
        // a 4.1 kissj sends no targetSubcamps, a programme for everyone none at all
        self::assertSame([[], []], [$programmes[1]->targetRoles, $programmes[1]->targetSubcamps]);
        self::assertSame([[], []], [$programmes[2]->targetRoles, $programmes[2]->targetSubcamps]);
    }

    public function testMalformedTargetsAreADataError(): void
    {
        foreach (['targetRoles', 'targetSubcamps'] as $key) {
            foreach (['orange', ['a' => 'orange'], [5], [''], [['orange']]] as $value) {
                try {
                    $this->answering(new Response(200, [], self::listBody([self::programme([$key => $value])])))->getPrograms();
                    self::fail(sprintf('%s %s was accepted', $key, var_export($value, true)));
                } catch (ProgramDataException $e) {
                    self::assertStringContainsString($key, $e->getMessage());
                }
            }
        }
    }

    public function testSubcampNamesComeFromTheList(): void
    {
        $body = json_decode(self::listBody([self::programme()]), true) + ['subcamps' => [
            ['code' => 'orange', 'name' => 'Oranžový'],
            ['code' => 'green', 'name' => 'Zelený'],
            ['code' => '7', 'name' => ''],
        ]];
        $provider = $this->answering(self::json($body));

        self::assertSame(['orange' => 'Oranžový', 'green' => 'Zelený', '7' => '7'], $provider->getSubcampNames());
        self::assertCount(1, $provider->getPrograms(), 'the same response: no second request');
    }

    /** A 4.2 kissj sends no `subcamps`: no names. */
    public function testAListWithoutSubcampsNamesNone(): void
    {
        self::assertSame([], $this->answering(new Response(200, [], self::listBody([self::programme()])))->getSubcampNames());
    }

    /**
     * The names only label codes, so a bad `subcamps` never fails the list: the valid items
     * are kept, the rest dropped with one warning that quotes nothing kissj sent.
     *
     * @return iterable<string, array{mixed, array<string, string>}> the value and the names it gives
     */
    public static function malformedSubcampNames(): iterable
    {
        yield 'not a list' => [['orange' => 'Sentinel'], []];
        yield 'null' => [null, []];
        yield 'a string' => ['Sentinel', []];
        yield 'an item that is not an object' => [['Sentinel', ['code' => 'green', 'name' => 'Zelený']], ['green' => 'Zelený']];
        yield 'no code' => [[['name' => 'Sentinel']], []];
        yield 'an empty code' => [[['code' => '', 'name' => 'Sentinel']], []];
        yield 'a code that is a number' => [[['code' => 98765, 'name' => 'Sentinel'], ['code' => 'green', 'name' => 'Zelený']], ['green' => 'Zelený']];
        yield 'no name' => [[['code' => 'orange']], []];
        yield 'a name that is a number' => [[['code' => 'orange', 'name' => 98765]], []];
        yield 'a code named twice keeps the first' => [[['code' => 'orange', 'name' => 'Oranžový'], ['code' => 'orange', 'name' => 'Sentinel']], ['orange' => 'Oranžový']];
    }

    /** @param array<string, string> $names */
    #[DataProvider('malformedSubcampNames')]
    public function testMalformedSubcampNamesAreDroppedAndTheListStillReads(mixed $subcamps, array $names): void
    {
        $body = json_decode(self::listBody([self::programme(), self::programme(['id' => 6])]), true) + ['subcamps' => $subcamps];
        $provider = $this->answering(self::json($body));

        self::assertSame($names, $provider->getSubcampNames());
        self::assertSame([5, 6], array_column($provider->getPrograms(), 'id'), 'the programmes still read');
        $records = $this->log->getRecords();
        self::assertCount(1, $records);
        self::assertSame('kissj.subcamps-invalid', $records[0]->message);
        self::assertStringNotContainsString('Sentinel', json_encode($records[0]->context) ?: '');
        self::assertStringNotContainsString('98765', json_encode($records[0]->context) ?: '');
    }

    public function testWellFormedSubcampNamesLogNothing(): void
    {
        $body = json_decode(self::listBody([self::programme()]), true) + ['subcamps' => [['code' => 'orange', 'name' => 'Oranžový']]];
        $this->answering(self::json($body))->getSubcampNames();

        self::assertSame([], $this->log->getRecords());
    }

    public function testStartingAPairingSendsTheDeviceIdAndMapsTheAnswer(): void
    {
        $deviceId = str_repeat('ab', 32);
        $pairing = $this->answering(self::json([
            'deviceCode' => '0123456789abcdef0123456789abcdef',
            'userCode' => '483291',
            'verificationUrl' => 'https://kissj.example/v2/event/obrok27/participant/dashboard#devicePairing',
            'expiresAt' => '2027-05-20T09:00:00+02:00',
            'interval' => 5,
        ]))->startPairing($deviceId);

        $request = $this->lastRequest();
        self::assertSame('POST', $request->getMethod());
        self::assertSame('/v3/device/pairing/start', $request->getUri()->getPath());
        self::assertSame('Bearer secret-key', $request->getHeaderLine('Authorization'));
        self::assertSame(['deviceId' => $deviceId], $this->lastJsonBody());
        self::assertStringContainsString('application/json', $request->getHeaderLine('Content-Type'));
        self::assertFalse($request->hasHeader(self::SESSION_HEADER));

        self::assertSame('0123456789abcdef0123456789abcdef', $pairing->deviceCode);
        self::assertSame('483291', $pairing->userCode);
        self::assertSame('483 291', $pairing->formattedUserCode());
        self::assertSame(
            'https://kissj.example/v2/event/obrok27/participant/dashboard#devicePairing',
            $pairing->verificationUrl,
        );
        self::assertSame('2027-05-20T09:00:00+02:00', $pairing->expiresAt->format(\DATE_ATOM));
        self::assertSame(5, $pairing->interval);
    }

    public function testAMalformedPairingStartIsAProviderError(): void
    {
        $valid = [
            'deviceCode' => '0123456789abcdef0123456789abcdef',
            'userCode' => '483291',
            'verificationUrl' => 'https://kissj.example/pairing',
            'expiresAt' => '2027-05-20T09:00:00+02:00',
            'interval' => 5,
        ];
        $bodies = [
            'no deviceCode' => array_diff_key($valid, ['deviceCode' => true]),
            'an empty deviceCode' => ['deviceCode' => ''] + $valid,
            'a numeric userCode' => ['userCode' => 483291] + $valid,
            'no verificationUrl' => array_diff_key($valid, ['verificationUrl' => true]),
            // the page renders it as a link: only an absolute web address may become one
            'a script URL' => ['verificationUrl' => 'javascript:alert(1)'] + $valid,
            'a relative URL' => ['verificationUrl' => '/pairing'] + $valid,
            'an unparseable expiry' => ['expiresAt' => 'in an hour'] + $valid,
            'a string interval' => ['interval' => '5'] + $valid,
        ];

        foreach ($bodies as $label => $body) {
            try {
                $this->answering(self::json($body))->startPairing(str_repeat('ab', 32));
                self::fail(sprintf('no provider error for %s', $label));
            } catch (ProgramDataException) {
                self::assertTrue(true);
            }
        }
    }

    /** kissj's cap of pending pairings is plain text: an outage like any other. */
    public function testATooManyPairingsAnswerIsATransferFailure(): void
    {
        try {
            $this->answering(new Response(429, ['Content-Type' => 'text/plain'], 'Too many pending pairings'))->startPairing(str_repeat('ab', 32));
            self::fail('a 429 did not fail');
        } catch (KissjTransferException $e) {
            self::assertSame('kissj answered HTTP 429 on the pairing start endpoint', $e->getMessage());
        }
    }

    public function testPollingSendsTheDeviceCodeAndMapsEveryStatus(): void
    {
        foreach (['pending' => PairingStatus::Pending, 'slowDown' => PairingStatus::SlowDown, 'expired' => PairingStatus::Expired] as $wire => $status) {
            $poll = $this->answering(self::json(['status' => $wire]))->pollPairing('0123456789abcdef0123456789abcdef');

            self::assertSame($status, $poll->status, $wire);
            self::assertNull($poll->sessionToken, $wire);
            self::assertNull($poll->sessionExpiresAt, $wire);
        }

        $request = $this->lastRequest();
        self::assertSame('POST', $request->getMethod());
        self::assertSame('/v3/device/pairing/poll', $request->getUri()->getPath());
        self::assertSame('Bearer secret-key', $request->getHeaderLine('Authorization'));
        self::assertSame(['deviceCode' => '0123456789abcdef0123456789abcdef'], $this->lastJsonBody());
    }

    public function testAnApprovalCarriesTheTokenAndItsExpiry(): void
    {
        $poll = $this->answering(self::json([
            'status' => 'approved',
            'sessionToken' => self::TOKEN,
            'expiresAt' => '2027-11-20T08:00:00+01:00',
        ]))->pollPairing('0123456789abcdef0123456789abcdef');

        self::assertSame(PairingStatus::Approved, $poll->status);
        self::assertSame(self::TOKEN, $poll->sessionToken);
        self::assertSame('2027-11-20T08:00:00+01:00', $poll->sessionExpiresAt?->format(\DATE_ATOM));
    }

    public function testAMalformedPollIsAProviderErrorThatNamesNoToken(): void
    {
        $bodies = [
            'no status' => [],
            'an unknown status' => ['status' => 'authorization_pending'],
            'the removed denied status' => ['status' => 'denied'],
            'approved without a token' => ['status' => 'approved', 'expiresAt' => '2027-11-20T08:00:00+01:00'],
            'approved with an empty token' => ['status' => 'approved', 'sessionToken' => '', 'expiresAt' => '2027-11-20T08:00:00+01:00'],
            'approved without an expiry' => ['status' => 'approved', 'sessionToken' => self::TOKEN],
            'approved with a broken expiry' => ['status' => 'approved', 'sessionToken' => self::TOKEN, 'expiresAt' => 'never'],
        ];

        foreach ($bodies as $label => $body) {
            try {
                $this->answering(self::json($body))->pollPairing('0123456789abcdef0123456789abcdef');
                self::fail(sprintf('no provider error for %s', $label));
            } catch (ProgramDataException $e) {
                self::assertStringNotContainsString(self::TOKEN, $e->getMessage(), $label);
            }
        }
    }

    /** An invented login token. */
    private const string LOGIN_TOKEN = 'ab12ab12ab12ab12ab12ab12ab12ab12ab12ab12ab12ab12ab12ab12ab12ab12';

    public function testExchangeLoginPostsTheToken(): void
    {
        $approved = $this->answering(self::json([
            'status' => 'approved',
            'sessionToken' => self::TOKEN,
            'expiresAt' => '2027-11-20T08:00:00+01:00',
        ]))->exchangeLogin(self::LOGIN_TOKEN);

        $request = $this->lastRequest();
        self::assertSame('POST', $request->getMethod());
        self::assertSame('/v3/device/login/exchange', $request->getUri()->getPath());
        self::assertSame('', $request->getUri()->getQuery());
        self::assertSame('Bearer secret-key', $request->getHeaderLine('Authorization'));
        self::assertFalse($request->hasHeader(self::SESSION_HEADER));
        self::assertTrue((string) $request->getBody() === '{"loginToken":"' . self::LOGIN_TOKEN . '"}');
        self::assertSame(PairingStatus::Approved, $approved->status);
        self::assertSame(self::TOKEN, $approved->sessionToken);
        self::assertSame('2027-11-20T08:00:00+01:00', $approved->sessionExpiresAt?->format(\DATE_ATOM));

        $expired = $this->answering(self::json(['status' => 'expired']))->exchangeLogin(self::LOGIN_TOKEN);
        self::assertSame(PairingStatus::Expired, $expired->status);
        self::assertNull($expired->sessionToken);
    }

    public function testAMalformedExchangeAnswerIsADataErrorWithoutTheToken(): void
    {
        $bodies = [
            'no status' => [],
            'an unknown status' => ['status' => self::LOGIN_TOKEN],
            'a status of the pairing alone' => ['status' => 'pending'],
            'approved without a token' => ['status' => 'approved', 'expiresAt' => '2027-11-20T08:00:00+01:00'],
            'approved without an expiry' => ['status' => 'approved', 'sessionToken' => self::TOKEN],
            'approved with a broken expiry' => ['status' => 'approved', 'sessionToken' => self::TOKEN, 'expiresAt' => 'never'],
        ];

        foreach ($bodies as $label => $body) {
            try {
                $this->answering(self::json($body))->exchangeLogin(self::LOGIN_TOKEN);
                self::fail(sprintf('no provider error for %s', $label));
            } catch (ProgramDataException $e) {
                self::assertFalse(str_contains($e->getMessage(), self::LOGIN_TOKEN), $label);
                self::assertFalse(str_contains($e->getMessage(), self::TOKEN), $label);
            }
        }
    }

    /** A refused token, and a kissj that never answers: once asked, and nothing of the token in what is thrown. */
    public function testA400OnTheExchangeIsNotAnOutageOfTheWholeSource(): void
    {
        $answers = [
            'kissj answered HTTP 400 on the login exchange endpoint' => new Response(400, ['Content-Type' => 'text/plain'], 'Invalid loginToken'),
            'kissj could not be reached on the login exchange endpoint (ConnectException)' => new ConnectException('timed out', new Request('POST', 'v3/device/login/exchange')),
        ];
        foreach ($answers as $message => $answer) {
            // a second answer is there for a retry to find
            $provider = $this->provider(new MockHandler([$answer, self::json(['status' => 'expired'])]));
            try {
                $provider->exchangeLogin(self::LOGIN_TOKEN);
                self::fail('no provider error');
            } catch (KissjTransferException $e) {
                self::assertSame($message, $e->getMessage());
                self::assertNull($e->getPrevious());
                self::assertFalse(str_contains((string) $e, substr(self::LOGIN_TOKEN, 0, 12)));
            }
            self::assertCount(1, $this->history, 'the token works once: no retry');
        }
    }

    /** eventApp's register is kissj's enrol, its unregister kissj's withdraw. */
    public function testRegisterAndUnregisterPostNoBodyUnderBothHeaders(): void
    {
        foreach (['register' => 'enrol', 'unregister' => 'withdraw'] as $verb => $wire) {
            $result = $this->answering(self::json(['ok' => true]))->$verb(self::TOKEN, 42);

            self::assertNull($result, $verb);
            $request = $this->lastRequest();
            self::assertSame('POST', $request->getMethod(), $verb);
            self::assertSame('/v3/programme/42/' . $wire, $request->getUri()->getPath(), $verb);
            self::assertSame('Bearer secret-key', $request->getHeaderLine('Authorization'), $verb);
            self::assertSame(self::TOKEN, $request->getHeaderLine(self::SESSION_HEADER), $verb);
            self::assertSame('', (string) $request->getBody(), $verb);
        }
    }

    /**
     * kissj's `alreadyEnrolled` and `notEnrolled` arrive under eventApp's own names
     * `alreadyRegistered` and `notRegistered`; every other code, whatever it is, as kissj sent it.
     */
    public function testARefusalCarriesKissjsCodeInEventAppsWords(): void
    {
        foreach ([
            ['register', 'alreadyEnrolled', 'alreadyRegistered'],
            ['unregister', 'notEnrolled', 'notRegistered'],
            ['register', 'full', 'full'],
            ['unregister', 'closed', 'closed'],
            ['register', 'alreadyRegistered', 'alreadyRegistered'],
            ['register', 'somethingNew', 'somethingNew'],
        ] as [$verb, $sent, $surfaced]) {
            $label = $verb . ' ' . $sent;
            try {
                $this->answering(self::json(['error' => $sent], 400))->$verb(self::TOKEN, 42);
                self::fail(sprintf('%s: a refusal did not throw', $label));
            } catch (RegistrationRefusedException $e) {
                self::assertSame($surfaced, $e->refusal, $label);
                self::assertSame('kissj refused the registration: ' . $surfaced, $e->getMessage(), $label);
            }
        }
    }

    public function testSwapPostsTheListedProgrammes(): void
    {
        $this->answering(self::json(['ok' => true]))->swap('t', 7, [3, 5]);

        $request = $this->lastRequest();
        self::assertSame('POST', $request->getMethod());
        self::assertSame('/v3/programme/7/swap', $request->getUri()->getPath());
        self::assertSame('Bearer secret-key', $request->getHeaderLine('Authorization'));
        self::assertSame('t', $request->getHeaderLine(self::SESSION_HEADER));
        self::assertSame('{"withdrawFrom":[3,5]}', (string) $request->getBody());
    }

    public function testARefusedSwapThrowsItsCode(): void
    {
        foreach (['started' => 'started', 'alreadyEnrolled' => 'alreadyRegistered', 'notEnrolled' => 'notRegistered'] as $sent => $surfaced) {
            try {
                $this->answering(self::json(['error' => $sent], 400))->swap(self::TOKEN, 7, [3]);
                self::fail(sprintf('%s: a refusal did not throw', $sent));
            } catch (RegistrationRefusedException $e) {
                self::assertSame($surfaced, $e->refusal);
            }
        }
    }

    public function testA401OnASwapIsAnExpiredSession(): void
    {
        $this->expectException(SessionExpiredException::class);

        $this->answering(new Response(401))->swap(self::TOKEN, 7, [3]);
    }

    /** Only the contract's JSON shape is a refusal; any other 400 is the provider failing. */
    public function testA400WithoutTheErrorShapeIsAnOutage(): void
    {
        foreach ([
            'plain text' => new Response(400, ['Content-Type' => 'text/plain'], 'Bad Request'),
            'no error key' => self::json(['message' => 'full'], 400),
            'an empty code' => self::json(['error' => ''], 400),
            'a numeric code' => self::json(['error' => 7], 400),
        ] as $label => $answer) {
            try {
                $this->answering($answer)->register(self::TOKEN, 42);
                self::fail(sprintf('no failure for %s', $label));
            } catch (KissjTransferException $e) {
                self::assertSame('kissj answered HTTP 400 on the enrol endpoint', $e->getMessage(), $label);
            }
        }
    }

    public function testAWriteWithoutOkIsAProviderError(): void
    {
        foreach ([['ok' => false], [], ['ok' => 'true']] as $body) {
            try {
                $this->answering(self::json($body))->register(self::TOKEN, 42);
                self::fail('no provider error for ' . json_encode($body));
            } catch (ProgramDataException) {
                self::assertTrue(true);
            }
        }
    }

    public function testRevokingPostsUnderTheSessionHeader(): void
    {
        $this->answering(self::json(['ok' => true]))->revokeSession(self::TOKEN);

        $request = $this->lastRequest();
        self::assertSame('POST', $request->getMethod());
        self::assertSame('/v3/device/session/revoke', $request->getUri()->getPath());
        self::assertSame('Bearer secret-key', $request->getHeaderLine('Authorization'));
        self::assertSame(self::TOKEN, $request->getHeaderLine(self::SESSION_HEADER));
        self::assertSame('', (string) $request->getBody());
    }

    /** Swallowing is the caller's choice (logout is best effort): the provider reports every failure. */
    public function testRevokingSwallowsNothingButA200(): void
    {
        foreach ([
            'HTTP 500' => [new Response(500), KissjTransferException::class],
            'timeout' => [new ConnectException('down', new Request('POST', 'v3/device/session/revoke')), KissjTransferException::class],
            'not JSON' => [new Response(200, [], 'ok'), ProgramDataException::class],
        ] as $label => [$answer, $expected]) {
            try {
                $this->answering($answer)->revokeSession(self::TOKEN);
                self::fail(sprintf('%s was swallowed', $label));
            } catch (\Throwable $e) {
                self::assertInstanceOf($expected, $e, $label);
                self::assertStringNotContainsString(self::TOKEN, $e->getMessage(), $label);
            }
        }
    }

    /** an image id as kissj mints them: 32 hex */
    private const string IMAGE = '0123456789abcdef0123456789abcdef';

    /** A 3.1 list response: listBody() plus `places`, which is sent as given. */
    private static function listWithPlaces(array $programmes, mixed $places): string
    {
        return (string) json_encode(json_decode(self::listBody($programmes), true) + ['places' => $places]);
    }

    /** One image element on $origin, as kissj sends them. */
    private static function image(string $origin = 'https://kissj.example', string $alt = ''): array
    {
        $url = $origin . '/v3/programme/image/' . self::IMAGE;

        return ['url' => $url, 'thumbUrl' => $url . '/thumb', 'alt' => $alt];
    }

    /** Review Focus 1: a list without the 3.1 additions (`places`, `placeId`, `images`) shows the programme as before. */
    public function testAListWithoutTheThreeOneAdditionsHasNoPlacesAndNoImages(): void
    {
        $provider = $this->answering(new Response(200, [], self::listBody([self::programme(), self::programme(['id' => 6])])));

        self::assertSame([], $provider->getPlaces());
        $programmes = $provider->getPrograms();
        self::assertCount(2, $programmes);
        foreach ($programmes as $programme) {
            self::assertNull($programme->placeId);
            self::assertSame([], $programme->images);
        }
        self::assertSame([], $this->log->getRecords());
        self::assertCount(1, $this->history, 'the places come from the one list request');
    }

    public function testAThreeOneListMapsPlacesPlaceIdsAndImages(): void
    {
        $provider = $this->answering(new Response(200, [], self::listWithPlaces(
            [self::programme(['id' => 123, 'place' => 'Žlutý les', 'placeId' => 7, 'images' => [self::image()]])],
            [
                ['id' => 8, 'name' => 'Celý tábor', 'lat' => null, 'lng' => null],
                ['id' => 7, 'name' => 'Žlutý les', 'lat' => 50.340847, 'lng' => 15.935361],
            ],
        )));

        $places = $provider->getPlaces();
        self::assertSame([8, 7], array_keys($places));
        self::assertTrue($places[7]->hasGps());
        self::assertFalse($places[8]->hasGps());
        $programme = $provider->getPrograms()[0];
        self::assertSame(7, $programme->placeId);
        self::assertSame('Žlutý les', $programme->location);
        self::assertCount(1, $programme->images);
        self::assertSame('https://kissj.example/v3/programme/image/' . self::IMAGE, $programme->images[0]->url);
        self::assertStringEndsWith('/thumb', $programme->images[0]->thumbUrl);
        self::assertSame('', $programme->images[0]->alt);
        self::assertSame([], $this->log->getRecords());
    }

    /** Plan call 1: only the provider's own origin, so an insecure or foreign photo never reaches a page. */
    public function testAForeignOrInsecureImageIsDroppedAndLogged(): void
    {
        $good = self::image(alt: 'Táborák');
        $provider = $this->answering(new Response(200, [], self::listWithPlaces(
            [self::programme(['images' => [self::image('https://evil.example'), self::image('http://kissj.example'), $good]])],
            [],
        )));

        $images = $provider->getPrograms()[0]->images;
        self::assertCount(1, $images);
        self::assertSame($good, $images[0]->toArray());

        self::assertTrue($this->log->hasWarningThatContains('kissj.images-dropped'));
        $records = $this->log->getRecords();
        self::assertCount(1, $records, 'one line per list, however many were dropped');
        self::assertSame(['dropped' => 2, 'origin' => 'https://evil.example'], $records[0]->context);
        self::assertStringNotContainsString(self::IMAGE, json_encode($records[0]->toArray()), 'no full URL in the log');
    }

    /** One URL off the origin is enough: a foreign thumbnail drops the image, and so do look-alike or unparseable addresses. */
    public function testAnImageIsKeptOnlyWhenBothUrlsAreOnTheOrigin(): void
    {
        $url = 'https://kissj.example/v3/programme/image/' . self::IMAGE;
        $provider = $this->answering(new Response(200, [], self::listWithPlaces([self::programme(['images' => [
            ['url' => $url, 'thumbUrl' => 'https://cdn.example/thumb', 'alt' => ''],
            ['url' => 'https://kissj.example.evil.example/x', 'thumbUrl' => $url . '/thumb', 'alt' => ''],
            ['url' => 'https://kissj.example@evil.example/x', 'thumbUrl' => $url . '/thumb', 'alt' => ''],
            // a browser reads the backslash as a slash, so the host is evil.example, not the one after the @
            ['url' => 'https://evil.example\\@kissj.example/x', 'thumbUrl' => $url . '/thumb', 'alt' => ''],
            ['url' => 'https://kissj.example:8443/x', 'thumbUrl' => $url . '/thumb', 'alt' => ''],
            ['url' => '/v3/programme/image/' . self::IMAGE, 'thumbUrl' => $url . '/thumb', 'alt' => ''],
            ['url' => 'https://KISSJ.example/v3/programme/image/' . self::IMAGE, 'thumbUrl' => $url . '/thumb', 'alt' => ''],
        ]])], [])));

        $images = $provider->getPrograms()[0]->images;
        self::assertCount(1, $images, 'only the last one: the host is case-insensitive');
        self::assertSame(6, $this->log->getRecords()[0]->context['dropped']);
        self::assertSame('https://cdn.example', $this->log->getRecords()[0]->context['origin']);
    }

    public function testAnUnparseableFirstDropIsLoggedAsInvalid(): void
    {
        $this->answering(new Response(200, [], self::listWithPlaces(
            [self::programme(['images' => [['url' => 'javascript:alert(1)', 'thumbUrl' => 'javascript:alert(1)', 'alt' => '']]])],
            [],
        )))->getPrograms();

        self::assertSame(['dropped' => 1, 'origin' => 'invalid'], $this->log->getRecords()[0]->context);
    }

    /** Plan call 1: a dev kissj on http keeps its own http photos. */
    public function testAnHttpProviderKeepsItsOwnHttpImages(): void
    {
        $provider = $this->provider(new MockHandler([new Response(200, [], self::listWithPlaces(
            [self::programme(['images' => [self::image('http://localhost:8080')]])],
            [],
        ))]), origin: 'http://localhost:8080');

        self::assertCount(1, $provider->getPrograms()[0]->images);
        self::assertSame([], $this->log->getRecords());
    }

    /**
     * Final review F2: the scheme's default port is no port, on either side, so a photo
     * spelled with `:443` is on `https://kissj.example`, and one without it is on an origin
     * configured as `https://kissj.example:443`. Any other port is another origin.
     */
    public function testTheDefaultPortIsNoPort(): void
    {
        $plain = self::image();
        $spelled = self::image('https://kissj.example:443');
        $list = self::listWithPlaces([self::programme(['images' => [$plain, $spelled, self::image('https://kissj.example:8443')]])], []);

        foreach (['https://kissj.example', 'https://kissj.example:443'] as $origin) {
            $provider = $this->provider(new MockHandler([new Response(200, [], $list)]), origin: $origin);
            self::assertSame([$plain, $spelled], array_map(static fn($image) => $image->toArray(), $provider->getPrograms()[0]->images), $origin);
            self::assertSame(['dropped' => 1, 'origin' => 'https://kissj.example:8443'], $this->log->getRecords()[0]->context, $origin);
        }

        $http = $this->provider(new MockHandler([new Response(200, [], self::listWithPlaces(
            [self::programme(['images' => [self::image('http://kissj.example:80')]])],
            [],
        ))]), origin: 'http://kissj.example');
        self::assertCount(1, $http->getPrograms()[0]->images);
    }

    /** Plan call 2: the 3.1 additions never take the list down. */
    public function testMalformedPlacesNeverFailTheList(): void
    {
        $provider = $this->answering(new Response(200, [], self::listWithPlaces(
            [self::programme(['placeId' => '7', 'images' => 'x']), self::programme(['id' => 6, 'placeId' => 0, 'images' => ['x', ['url' => 1]]])],
            'x',
        )));

        self::assertSame([], $provider->getPlaces());
        $programmes = $provider->getPrograms();
        self::assertCount(2, $programmes);
        self::assertSame([null, null], array_column($programmes, 'placeId'));
        self::assertSame([[], []], array_column($programmes, 'images'));
        $records = $this->log->getRecords();
        self::assertCount(1, $records);
        self::assertTrue($this->log->hasWarningThatContains('kissj.places-invalid'));
    }

    public function testAPlacesObjectIsNoListEither(): void
    {
        $provider = $this->answering(new Response(200, [], self::listWithPlaces([], ['7' => ['id' => 7, 'name' => 'A']])));

        self::assertSame([], $provider->getPlaces());
        self::assertTrue($this->log->hasWarningThatContains('kissj.places-invalid'));
    }

    public function testBadCoordinatesGiveAPlaceWithoutGps(): void
    {
        $places = $this->answering(new Response(200, [], self::listWithPlaces([], [
            ['id' => 1, 'name' => 'A', 'lat' => 95, 'lng' => 15],
            ['id' => 2, 'name' => 'B', 'lat' => 50.1, 'lng' => null],
        ])))->getPlaces();

        self::assertSame([1, 2], array_keys($places));
        self::assertFalse($places[1]->hasGps());
        self::assertFalse($places[2]->hasGps());
    }

    public function testTheParticipantReadCarriesPlaceIdAndImages(): void
    {
        $participant = $this->answering(self::session(programmes: [
            self::programme(['placeId' => 7, 'images' => [self::image(), self::image('https://evil.example')]]),
        ]))->getParticipant(self::TOKEN);

        self::assertSame(7, $participant->programmes[0]->placeId);
        self::assertCount(1, $participant->programmes[0]->images);
        self::assertSame(1, $this->log->getRecords()[0]->context['dropped']);
        // the session body has no places, and nothing asked for the list
        self::assertCount(1, $this->history);
        self::assertSame('/v3/programme/participant/session', $this->lastRequest()->getUri()->getPath());
    }
}
