<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Program\Deal;
use App\Program\DealGroup;
use App\Program\Group;
use App\Program\Occupancy;
use App\Program\PairingStatus;
use App\Program\ParticipantEnrolment;
use App\Program\Programme;
use App\Program\Registration;
use App\Program\RegistrationRefusedException;
use App\Program\RoleGroup;
use App\Program\SubcampGroup;
use App\Program\SessionExpiredException;
use App\Program\LocalProgramProvider;
use App\Program\Section;
use App\Time\SystemClock;
use PHPUnit\Framework\TestCase;
use Psr\Clock\ClockInterface;
use Tests\FixedClock;

final class LocalProgramProviderTest extends TestCase
{
    /** korbo26's fixture participant 1: real registrations only, none of the preregistered 3, 36 and 51 */
    private const array KORBO_MINE = [5, 10, 26, 31, 45, 50];

    /** the clocks of the `blocks` fixture event: inside its window, and with 10 and 11 started, 12 not */
    private const string OPEN = '2027-04-01 12:00';

    private const string STARTED = '2027-05-20 10:00';

    private string $stateDir;

    private LocalProgramProvider $provider;

    protected function setUp(): void
    {
        $this->stateDir = sys_get_temp_dir() . '/stub-state-' . bin2hex(random_bytes(6));
        mkdir($this->stateDir);
        $this->provider = new LocalProgramProvider(self::fixtures('obrok19'), $this->stateDir);
    }

    protected function tearDown(): void
    {
        array_map('unlink', glob($this->stateDir . '/*') ?: []);
        @rmdir($this->stateDir);
    }

    private static function fixtures(string $slug): string
    {
        return dirname(__DIR__, 2) . '/events/' . $slug . '/fixtures';
    }

    /** korbo26 before its camp by default: once a programme has started, nobody registers for it or leaves it. */
    private function korbo(?ClockInterface $clock = null): LocalProgramProvider
    {
        return new LocalProgramProvider(self::fixtures('korbo26'), $this->stateDir, $clock ?? self::beforeKorbo());
    }

    private static function beforeKorbo(): FixedClock
    {
        return new FixedClock(new \DateTimeImmutable('2026-09-10 12:00', new \DateTimeZone('Europe/Prague')));
    }

    /** A session token of participant 1, the way the app gets one: a pairing. */
    private static function pair(LocalProgramProvider $provider): string
    {
        $poll = $provider->pollPairing($provider->startPairing(str_repeat('a', 64))->deviceCode);
        self::assertSame(PairingStatus::Approved, $poll->status);

        return (string) $poll->sessionToken;
    }

    private static function refusal(\Closure $call): string
    {
        try {
            $call();
        } catch (RegistrationRefusedException $e) {
            self::assertSame(sprintf('kissj refused the registration: %s', $e->refusal), $e->getMessage());

            return $e->refusal;
        }
        self::fail('the call should have been refused');
    }

    public function testGetPrograms(): void
    {
        $programs = $this->provider->getPrograms();

        self::assertNotEmpty($programs);
        self::assertArrayHasKey('name', $programs[0]->toArray());
        self::assertArrayHasKey('id', $programs[0]->toArray()['section']);
    }

    /** The fixture is the kissj list's own `sections`, so the stub maps it the same way. */
    public function testGetSectionsIsKeyedByIdInFixtureOrder(): void
    {
        $sections = array_map(static fn(Section $section): array => $section->toArray(), $this->provider->getSections());

        self::assertSame([10, 12, 13, 1, 2, 11, 14, 15, 16, 3, 4, 17, 18], array_keys($sections));
        self::assertSame(['id' => 10, 'title' => 'Putování', 'description' => null, 'required' => false], $sections[10]);
        self::assertSame('1. blok', $sections[3]['description']);
    }

    public function testNoSectionsFixtureMeansNoSections(): void
    {
        $provider = new LocalProgramProvider(sys_get_temp_dir() . '/no-such-fixtures-' . bin2hex(random_bytes(4)), $this->stateDir);

        self::assertSame([], $provider->getSections());
    }

    /**
     * Runs $test against a provider over a fixtures directory of its own holding $files,
     * each encoded as JSON, and removes the directory afterwards.
     *
     * @param array<string, mixed> $files
     * @param \Closure(LocalProgramProvider): void $test
     */
    private function withFixtures(array $files, \Closure $test): void
    {
        $dir = $this->stateDir . '/fixtures-' . bin2hex(random_bytes(4));
        mkdir($dir . '/fixtures', recursive: true);
        foreach ($files as $name => $content) {
            file_put_contents($dir . '/fixtures/' . $name, json_encode($content, JSON_THROW_ON_ERROR));
        }
        try {
            $test(new LocalProgramProvider($dir . '/fixtures', $this->stateDir));
        } finally {
            array_map('unlink', glob($dir . '/fixtures/*') ?: []);
            rmdir($dir . '/fixtures');
            rmdir($dir);
        }
    }

    public function testPlacesComeFromPlacesJson(): void
    {
        $this->withFixtures(
            ['places.json' => [['id' => 2, 'name' => 'B', 'lat' => null, 'lng' => null], ['id' => 1, 'name' => 'A', 'lat' => 50.1, 'lng' => 15.2]]],
            static function (LocalProgramProvider $provider): void {
                $places = $provider->getPlaces();
                self::assertSame([2, 1], array_keys($places), 'in the file\'s order');
                self::assertTrue($places[1]->hasGps());
                self::assertFalse($places[2]->hasGps());
            },
        );
    }

    public function testNoPlacesJsonMeansNoPlaces(): void
    {
        $provider = new LocalProgramProvider(sys_get_temp_dir() . '/no-such-fixtures-' . bin2hex(random_bytes(4)), $this->stateDir);

        self::assertSame([], $provider->getPlaces());
    }

    public function testAParticipantsProgrammesKeepTheirPhotos(): void
    {
        $this->withFixtures(
            [
                'programs.json' => [['id' => 3, 'name' => 'Lanovka', 'placeId' => 1, 'images' => [
                    ['url' => '/events/x/demo/a.webp', 'thumbUrl' => '/events/x/demo/a-thumb.webp', 'alt' => ''],
                ]]],
                'registered.json' => ['1' => [3]],
            ],
            static function (LocalProgramProvider $provider): void {
                $programme = $provider->getParticipant(self::pair($provider))->programmes[0];
                self::assertSame('/events/x/demo/a.webp', $programme->images[0]->url);
                self::assertSame(1, $programme->placeId);
            },
        );
    }

    public function testEveryProgrammeSaysWhetherItIsPreregistered(): void
    {
        $preregistered = [];
        foreach ($this->korbo()->getPrograms() as $programme) {
            self::assertIsBool($programme->toArray()['preregistered']);
            if ($programme->preregistered) {
                $preregistered[] = $programme->id;
            }
        }

        self::assertSame([3, 36, 51], $preregistered);
        self::assertNotContains(true, array_column($this->provider->getPrograms(), 'preregistered'), 'a fixture without the key is false');
    }

    public function testTheRegistrationWindowComesFromTheFixture(): void
    {
        $window = $this->korbo()->getRegistrationWindow();
        self::assertEquals(new \DateTimeImmutable('2020-01-01T00:00:00+01:00'), $window->start);
        self::assertEquals(new \DateTimeImmutable('2099-01-01T00:00:00+01:00'), $window->end);

        $obrok27 = (new LocalProgramProvider(self::fixtures('obrok27'), $this->stateDir))->getRegistrationWindow();
        self::assertSame('2027-03-15T18:00:00+01:00', $obrok27->start?->format(DATE_ATOM));
        self::assertSame('2027-05-19T00:00:00+02:00', $obrok27->end?->format(DATE_ATOM));

        // no registration.json: no window
        self::assertSame('none', $this->provider->getRegistrationWindow()->state(new \DateTimeImmutable()));
    }

    public function testAPairingStartsWithTheContractsShape(): void
    {
        $deviceId = hash('sha256', 'session-id');
        $before = new \DateTimeImmutable();

        $pairing = $this->korbo(new SystemClock())->startPairing($deviceId);

        self::assertSame(substr(hash('sha256', 'pairing:' . $deviceId), 0, 32), $pairing->deviceCode);
        self::assertSame('483291', $pairing->userCode);
        self::assertSame('483 291', $pairing->formattedUserCode());
        self::assertSame('https://kissj.example/pairing', $pairing->verificationUrl);
        self::assertSame(5, $pairing->interval);
        self::assertGreaterThanOrEqual($before->modify('+1 hour')->getTimestamp(), $pairing->expiresAt->getTimestamp());
        self::assertLessThanOrEqual((new \DateTimeImmutable('+1 hour'))->getTimestamp(), $pairing->expiresAt->getTimestamp());
    }

    public function testThePairingIsApprovedAtOnceWithAFreshTokenEveryTime(): void
    {
        $provider = $this->korbo(new SystemClock());
        $deviceCode = $provider->startPairing(str_repeat('a', 64))->deviceCode;

        $first = $provider->pollPairing($deviceCode);
        $second = $provider->pollPairing($deviceCode);

        self::assertSame(PairingStatus::Approved, $first->status);
        self::assertMatchesRegularExpression('/^stub-1-[0-9a-f]{16}$/', (string) $first->sessionToken);
        self::assertMatchesRegularExpression('/^stub-1-[0-9a-f]{16}$/', (string) $second->sessionToken);
        self::assertNotSame($first->sessionToken, $second->sessionToken);
        self::assertGreaterThan(new \DateTimeImmutable('+5 months'), $first->sessionExpiresAt);
    }

    public function testADeviceCodeThatIsNotOneHasExpired(): void
    {
        $poll = $this->korbo()->pollPairing('not-a-device-code');

        self::assertSame(PairingStatus::Expired, $poll->status);
        self::assertNull($poll->sessionToken);
    }

    public function testAWellFormedLoginTokenIsApprovedAndZerosAreExpired(): void
    {
        $provider = $this->korbo(new SystemClock());

        $approved = $provider->exchangeLogin(str_repeat('ab12', 16));

        self::assertSame(PairingStatus::Approved, $approved->status);
        self::assertSame(1, $provider->getParticipant((string) $approved->sessionToken)->id);
        self::assertGreaterThan(new \DateTimeImmutable('+5 months'), $approved->sessionExpiresAt);
        foreach ([str_repeat('0', 64), str_repeat('AB12', 16), 'x'] as $token) {
            $expired = $provider->exchangeLogin($token);
            self::assertSame(PairingStatus::Expired, $expired->status);
            self::assertNull($expired->sessionToken);
        }
    }

    /** The fixture events have no registered.json: participant 1, with nothing registered. */
    public function testAnEventWithoutRegistrationsPairsParticipantOneWithNoProgrammes(): void
    {
        $provider = new LocalProgramProvider(dirname(__DIR__) . '/fixtures/events/programs/fixtures', $this->stateDir);

        $participant = $provider->getParticipant(self::pair($provider));

        self::assertSame(1, $participant->id);
        self::assertNull($participant->nickname);
        self::assertSame([], $participant->programmes);
    }

    private function roles(): LocalProgramProvider
    {
        return new LocalProgramProvider(dirname(__DIR__) . '/fixtures/events/roles/fixtures', $this->stateDir);
    }

    public function testRolesComeFromRolesJson(): void
    {
        self::assertEquals([new RoleGroup('ist', [1, 2]), new RoleGroup('tl', [3]), new RoleGroup('ot', [4])], $this->roles()->getRoles());
    }

    public function testSubcampsComeFromSubcampsJsonInFileOrder(): void
    {
        $provider = $this->roles();

        self::assertSame(['orange' => 'Oranžový', 'green' => 'Zelený', 'purple' => 'Fialový'], $provider->getSubcampNames());
        // purple has nobody in it, and kissj leaves such a subcamp out of the groups
        self::assertEquals([new SubcampGroup('orange', [1, 3]), new SubcampGroup('green', [2])], $provider->getSubcampGroups());
    }

    public function testNoSubcampsFileIsNoSubcamps(): void
    {
        $provider = new LocalProgramProvider(dirname(__DIR__) . '/fixtures/events/programs/fixtures', $this->stateDir);

        self::assertSame([], $provider->getSubcampNames());
        self::assertSame([], $provider->getSubcampGroups());
        self::assertNull($provider->getParticipant(self::pair($provider))->subcamp);
    }

    public function testTheParticipantsSubcampIsTheFirstEntryListingIt(): void
    {
        $provider = $this->roles();

        self::assertSame('orange', $provider->getParticipant('stub-3-0000000000000000')->subcamp);
        self::assertSame('green', $provider->getParticipant('stub-2-0000000000000000')->subcamp);
        self::assertNull($provider->getParticipant('stub-4-0000000000000000')->subcamp, 'ot is in no subcamp');
    }

    public function testIrregularSubcampEntries(): void
    {
        $dir = sys_get_temp_dir() . '/subcamps-' . bin2hex(random_bytes(4)) . '/x/fixtures';
        mkdir($dir, 0o777, true);
        try {
            file_put_contents($dir . '/subcamps.json', json_encode([
                ['name' => 'Bez kódu', 'participantIds' => [1]],
                ['code' => 'white', 'participantIds' => [1, 1]],
                ['code' => 'orange', 'name' => 'Oranžový', 'participantIds' => ['1']],
                'x',
                ['code' => 'white', 'name' => 'Bílý podruhé', 'participantIds' => [2]],
            ]));
            $provider = new LocalProgramProvider($dir, $this->stateDir);

            self::assertSame(['white' => 'white', 'orange' => 'Oranžový'], $provider->getSubcampNames());
            self::assertEquals([new SubcampGroup('white', [1]), new SubcampGroup('white', [2])], $provider->getSubcampGroups());
            self::assertSame('white', $provider->getParticipant('stub-1-0000000000000000')->subcamp);
        } finally {
            array_map('unlink', glob($dir . '/*') ?: []);
            rmdir($dir);
            rmdir(dirname($dir));
            rmdir(dirname($dir, 2));
        }
    }

    public function testTargetsPassThroughFromProgramsJson(): void
    {
        $byId = [];
        foreach ($this->roles()->getPrograms() as $programme) {
            $byId[$programme->id] = $programme;
        }

        self::assertSame([[], []], [$byId[101]->targetRoles, $byId[101]->targetSubcamps]);
        self::assertSame([['tl', 'tp'], ['orange', 'green']], [$byId[106]->targetRoles, $byId[106]->targetSubcamps]);
    }

    public function testNoRolesFileIsNoRoles(): void
    {
        $provider = new LocalProgramProvider(dirname(__DIR__) . '/fixtures/events/programs/fixtures', $this->stateDir);

        self::assertSame([], $provider->getRoles());
        self::assertNull($provider->getParticipant(self::pair($provider))->role);
    }

    public function testTheParticipantsRoleIsTheRoleListingIt(): void
    {
        $provider = $this->roles();

        self::assertSame('tl', $provider->getParticipant('stub-3-0000000000000000')->role);
        self::assertSame('ist', $provider->getParticipant('stub-1-0000000000000000')->role);
    }

    public function testTheParticipantHasTheirProgrammesAndNickname(): void
    {
        $provider = $this->korbo();

        $participant = $provider->getParticipant(self::pair($provider));

        self::assertSame(1, $participant->id);
        self::assertSame('Jana Nováková', $participant->nickname);
        self::assertSame(self::KORBO_MINE, array_column($participant->programmes, 'id'));
        self::assertSame('Volejbal', $provider->getPrograms()[0]->name, 'the programmes are in the internal shape');
        self::assertArrayHasKey('preregistered', $participant->programmes[0]->toArray());
    }

    public function testAnEventWithoutNicknamesHasNone(): void
    {
        $participant = $this->provider->getParticipant(self::pair($this->provider));

        self::assertSame(1, $participant->id);
        self::assertNull($participant->nickname);
        $ids = array_column($participant->programmes, 'id');
        sort($ids);
        self::assertSame([5, 22, 29, 34, 49, 62, 73, 84], $ids);
    }

    /** @return iterable<string, array{string}> */
    public static function notASession(): iterable
    {
        yield 'empty' => [''];
        yield 'a kissj-looking token' => [str_repeat('ab', 32)];
        yield 'a short random part' => ['stub-1-0123456789abcde'];
        yield 'an upper-case random part' => ['stub-1-0123456789ABCDEF'];
        yield 'a participant nobody registered' => ['stub-2-0123456789abcdef'];
    }

    /** The message never carries the token: messages reach logs and Sentry. */
    public function testATokenThatIsNoSessionHasExpired(): void
    {
        foreach (self::notASession() as $name => [$token]) {
            try {
                $this->korbo()->getParticipant($token);
                self::fail($name . ' should not be a session');
            } catch (SessionExpiredException $e) {
                self::assertSame('Device session is no longer valid', $e->getMessage());
                self::assertNull($e->getPrevious());
            }
        }
    }

    public function testARevokedSessionHasExpiredAndTheNextPairingWorks(): void
    {
        $provider = $this->korbo();
        $token = self::pair($provider);

        $provider->revokeSession($token);

        try {
            $provider->getParticipant($token);
            self::fail('a revoked session must not read');
        } catch (SessionExpiredException) {
        }
        try {
            (new LocalProgramProvider(self::fixtures('korbo26'), $this->stateDir))->getParticipant($token);
            self::fail('the revocation is kept across requests');
        } catch (SessionExpiredException) {
        }
        self::assertSame(1, $provider->getParticipant(self::pair($provider))->id, 'the same participant pairs again');
    }

    public function testRevokingASessionThatIsNoneHasExpired(): void
    {
        $this->expectException(SessionExpiredException::class);

        $this->korbo()->revokeSession('stub-2-0123456789abcdef');
    }

    public function testARegistrationIsKeptForTheNextRequest(): void
    {
        $provider = $this->blocks();
        $token = self::token(2);

        $provider->register($token, 12);

        self::assertSame([12, 20], array_column($provider->getParticipant($token)->programmes, 'id'));
        self::assertSame([12, 20], array_column($this->blocks()->getParticipant($token)->programmes, 'id'));
        self::assertSame(
            ['registrations' => ['2' => [20, 12]], 'revoked' => []],
            json_decode((string) file_get_contents($this->stateDir . '/blocks.json'), true),
            'the state file is <stateDir>/<slug>.json',
        );
    }

    public function testAnUnregistrationIsKeptForTheNextRequest(): void
    {
        $this->blocks()->unregister(self::token(3), 10);

        self::assertSame([12, 21], self::held($this->blocks(), 3));
    }

    public function testTheRefusalsInTheContractsOrder(): void
    {
        $provider = $this->blocks();
        $token = self::pair($provider);

        self::assertSame('alreadyRegistered', self::refusal(fn() => $provider->register($token, 10)));
        self::assertSame('notRegistered', self::refusal(fn() => $provider->unregister($token, 12)));
        self::assertSame('notFound', self::refusal(fn() => $provider->register($token, 9999)));
        self::assertSame('notFound', self::refusal(fn() => $provider->unregister($token, 9999)));
        // preregistered: nobody's to take and nobody's to leave
        self::assertSame('notPossible', self::refusal(fn() => $provider->register($token, 1)));
        self::assertSame('notPossible', self::refusal(fn() => $provider->unregister($token, 1)));
        // every check is made under the state file's lock, which may create it empty
        self::assertSame('', (string) @file_get_contents($this->stateDir . '/blocks.json'), 'a refusal writes nothing');
    }

    /** A programme the state file lists as full is refused as kissj refuses one; the list survives a write. */
    public function testAFullProgrammeIsRefused(): void
    {
        $provider = $this->blocks();
        $token = self::pair($provider);
        file_put_contents($this->stateDir . '/blocks.json', json_encode(['registrations' => [], 'revoked' => [], 'full' => [12]]));

        self::assertSame('full', self::refusal(fn() => $provider->register($token, 12)));
        $provider->register($token, 20);
        self::assertSame([12], json_decode((string) file_get_contents($this->stateDir . '/blocks.json'), true)['full']);
        // already having it is said first, and leaving a full programme is never refused
        file_put_contents($this->stateDir . '/blocks.json', json_encode(['registrations' => [], 'revoked' => [], 'full' => [10]]));
        self::assertSame('alreadyRegistered', self::refusal(fn() => $provider->register($token, 10)));
        $provider->unregister($token, 10);
        self::assertNotContains(10, array_column($provider->getParticipant($token)->programmes, 'id'));
    }

    /**
     * As kissj: a preregistered programme belongs to a role and holds no registrations, so
     * it is in nobody's list — even when a hand-edited registered.json names it.
     */
    public function testAPreregisteredProgrammeIsNeverRegistered(): void
    {
        $dir = $this->stateDir . '/fixtures-' . bin2hex(random_bytes(4));
        mkdir($dir . '/fixtures', recursive: true);
        file_put_contents($dir . '/fixtures/registered.json', json_encode(['1' => [3, 5]]));
        file_put_contents($dir . '/fixtures/programs.json', json_encode([['id' => 3, 'preregistered' => true], ['id' => 5]]));
        $provider = new LocalProgramProvider($dir . '/fixtures', $this->stateDir);

        try {
            self::assertSame([5], array_column($provider->getParticipant('stub-1-0123456789abcdef')->programmes, 'id'));
            self::assertSame([], $provider->getParticipantIdsForProgramme(3));
            self::assertSame([1], $provider->getParticipantIdsForProgramme(5));
        } finally {
            array_map('unlink', glob($dir . '/fixtures/*') ?: []);
            rmdir($dir . '/fixtures');
            rmdir($dir);
        }
    }

    /** No shipped fixture lists a preregistered programme as somebody's, as no kissj answer does. */
    public function testNoFixtureRegistersAPreregisteredProgramme(): void
    {
        $checked = 0;
        foreach (glob(dirname(__DIR__, 2) . '/events/*/fixtures/registered.json') ?: [] as $path) {
            $preregistered = array_column(array_filter(
                json_decode((string) file_get_contents(dirname($path) . '/programs.json'), true),
                static fn(array $programme): bool => ($programme['preregistered'] ?? false) === true,
            ), 'id');
            foreach (json_decode((string) file_get_contents($path), true) as $participant => $ids) {
                $checked++;
                self::assertSame([], array_values(array_intersect($ids, $preregistered)), $path . ' participant ' . $participant);
            }
        }
        foreach (glob(dirname(__DIR__) . '/fixtures/kissj/*/participant.json') ?: [] as $path) {
            $checked++;
            self::assertNotContains(true, array_column(json_decode((string) file_get_contents($path), true)['programmes'], 'isAutoenrolled'), $path);
        }
        self::assertGreaterThan(5, $checked);
    }

    /**
     * A state directory that cannot be made is an outage, not a crash: a ProgramUnavailableException,
     * which the Program screen's write turns into "zkus to prosím později".
     */
    public function testAnUnwritableStateDirectoryIsAnOutage(): void
    {
        // a plain file where the directory should be: no mkdir under it, even for root
        $file = $this->stateDir . '/not-a-directory';
        touch($file);
        $provider = $this->blocks(stateDir: $file . '/state');
        $token = self::pair($provider);

        try {
            $provider->register($token, 12);
            self::fail('the write cannot have landed');
        } catch (\App\Program\ProgramUnavailableException $e) {
            self::assertInstanceOf(\App\Program\LocalStateException::class, $e);
        }
    }

    public function testOutsideTheWindowEveryWriteIsClosed(): void
    {
        $provider = $this->blocks('2027-03-01T12:00:00+01:00');

        self::assertSame('closed', self::refusal(fn() => $provider->register(self::token(1), 12)));
        self::assertSame('closed', self::refusal(fn() => $provider->unregister(self::token(1), 10)));
    }

    public function testAWriteWithAnExpiredSessionIsNoRefusal(): void
    {
        $this->expectException(SessionExpiredException::class);

        $this->blocks()->register(self::token(5), 12);
    }

    /** Two workers write the file at once; a reader that catches it half-written sees no state. */
    public function testAStateFileThatIsNotJsonCountsAsEmpty(): void
    {
        file_put_contents($this->stateDir . '/blocks.json', '{');
        $provider = $this->blocks();

        self::assertSame([20], self::held($provider, 2));

        $provider->register(self::token(2), 12);
        self::assertSame([12, 20], self::held($this->blocks(), 2));
    }

    public function testTheStateDirectoryIsCreatedOnTheFirstWrite(): void
    {
        $dir = $this->stateDir . '/nested';
        $provider = $this->blocks(stateDir: $dir);
        $token = self::pair($provider);

        try {
            $provider->register($token, 12);
            self::assertFileExists($dir . '/blocks.json');
        } finally {
            @unlink($dir . '/blocks.json');
            @rmdir($dir);
        }
    }

    public function testParticipantIdsForAProgrammeAreTheRegistrationsInverted(): void
    {
        $dir = $this->stateDir . '/fixtures-' . bin2hex(random_bytes(4));
        mkdir($dir . '/fixtures', recursive: true);
        file_put_contents($dir . '/fixtures/registered.json', json_encode(['1' => [3, 5], '2' => [5], '3' => []]));
        file_put_contents($dir . '/fixtures/programs.json', json_encode([['id' => 3], ['id' => 5], ['id' => 7]]));
        file_put_contents($dir . '/fixtures/registration.json', json_encode(['start' => '2020-01-01T00:00:00+01:00', 'end' => '2099-01-01T00:00:00+01:00']));
        $provider = new LocalProgramProvider($dir . '/fixtures', $this->stateDir);

        try {
            self::assertSame([1, 2], $provider->getParticipantIdsForProgramme(5));
            self::assertSame([1], $provider->getParticipantIdsForProgramme(3));
            self::assertSame([], $provider->getParticipantIdsForProgramme(99));

            // a registration made in the app counts too
            $provider->getParticipant('stub-3-0123456789abcdef');
            $provider->register('stub-3-0123456789abcdef', 7);
            self::assertSame([3], $provider->getParticipantIdsForProgramme(7));
        } finally {
            array_map('unlink', glob($dir . '/fixtures/*') ?: []);
            rmdir($dir . '/fixtures');
            rmdir($dir);
        }
    }

    /** The `blocks` fixture event at $at, a Prague time. */
    private function blocks(string $at = self::OPEN, ?string $stateDir = null): LocalProgramProvider
    {
        $clock = new FixedClock(new \DateTimeImmutable($at, new \DateTimeZone('Europe/Prague')));

        return new LocalProgramProvider(dirname(__DIR__) . '/fixtures/events/blocks/fixtures', $stateDir ?? $this->stateDir, $clock);
    }

    private static function token(int $participantId): string
    {
        return 'stub-' . $participantId . '-0123456789abcdef';
    }

    /** @return list<int> the programmes participant $id holds */
    private static function held(LocalProgramProvider $provider, int $id): array
    {
        return array_column($provider->getParticipant(self::token($id))->programmes, 'id');
    }

    public function testASectionRowMayCarryItsRequiredFlag(): void
    {
        self::assertSame([1 => false, 2 => true, 3 => true], array_map(static fn(Section $s): bool => $s->required, $this->blocks()->getSections()));
        self::assertNotContains(true, array_column($this->roles()->getSections(), 'required'), 'a row without the key is not required');
    }

    public function testAProgrammeRowMayBeOpen(): void
    {
        $open = array_filter($this->blocks()->getPrograms(), static fn(Programme $programme): bool => $programme->open);

        self::assertSame([30], array_values(array_column($open, 'id')));
    }

    public function testOccupancyComesFromItsFileAndCountsTheAppsRegistrations(): void
    {
        $provider = $this->blocks();
        self::assertSame([10, 11, 12, 20, 21, 22], array_keys($provider->getOccupancy()));
        self::assertEquals(new Occupancy(5, 0), $provider->getOccupancy()[12]);
        // registered.json's own picks are inside the file's count already
        self::assertEquals(new Occupancy(30, 22), $provider->getOccupancy()[10]);

        $provider->register(self::token(2), 12);
        self::assertEquals(new Occupancy(5, 1), $this->blocks()->getOccupancy()[12]);

        // leaving one made in the app takes it back, leaving one of the file's frees its place
        $provider->unregister(self::token(2), 12);
        $provider->unregister(self::token(1), 10);
        self::assertEquals(new Occupancy(5, 0), $provider->getOccupancy()[12]);
        self::assertEquals(new Occupancy(30, 21), $provider->getOccupancy()[10]);

        // the file says nobody has 12, though participant 3 does: never below 0
        $provider->unregister(self::token(3), 12);
        self::assertEquals(new Occupancy(5, 0), $provider->getOccupancy()[12]);
    }

    /** Compared with assertTrue(), so a failure prints no code, though these are invented. */
    public function testTheRegistrationComesFromItsFile(): void
    {
        $provider = $this->blocks();
        $first = new Registration(
            'paid',
            'ABCDEF',
            '0b1c7a52-6f0e-4c58-9d3e-2a4b8c1d9e77',
            new Group('troop', 'Bobři', 'Petr Novák', '+420 777 123 456'),
            [new Deal('sfh', 'Bezpečný skauting', false, 'https://deal.example/sfh#token=t1')],
        );
        $third = new Registration('paid', null, '7d2e9c10-1a2b-4c3d-8e4f-5a6b7c8d9e0f', new Group('troop', 'Stopaři', null, null), []);

        self::assertTrue($provider->getParticipant(self::token(1))->registration == $first, 'participant 1');
        self::assertTrue($provider->getParticipant(self::token(3))->registration == $third, 'participant 3');
        self::assertSame(['approved', 'open'], [
            $provider->getParticipant(self::token(2))->registration?->status,
            $provider->getParticipant(self::token(4))->registration?->status,
        ]);
    }

    /** A row kissj could not have sent is no registration either, as the other optional files' irregular rows are left out. */
    public function testAParticipantWithoutARowHasNoRegistration(): void
    {
        $this->withFixtures(
            [
                'registered.json' => ['1' => [], '2' => [], '3' => []],
                'registrations.json' => [
                    '2' => ['status' => 'open', 'personalCode' => null, 'entryCode' => null, 'group' => null, 'deals' => []],
                    '3' => ['status' => 'paid'],
                ],
            ],
            static function (LocalProgramProvider $provider): void {
                self::assertNull($provider->getParticipant(self::token(1))->registration);
                self::assertNotNull($provider->getParticipant(self::token(2))->registration);
                self::assertNull($provider->getParticipant(self::token(3))->registration);
            },
        );
    }

    public function testNoFileIsNoRegistration(): void
    {
        $provider = $this->korbo();

        self::assertNull($provider->getParticipant(self::pair($provider))->registration);
        self::assertSame([], $provider->getPendingDeals());
    }

    public function testPendingDealsListWhoHasNotFinished(): void
    {
        self::assertEquals([new DealGroup('sfh', 'Bezpečný skauting', [1])], $this->blocks()->getPendingDeals());
    }

    /** As kissj, a deal everybody has finished is a row with nobody in it, and ids ascend. */
    public function testADealEverybodyFinishedListsNobody(): void
    {
        $row = static fn(array ...$deals): array => ['status' => 'open', 'personalCode' => null, 'entryCode' => null, 'group' => null, 'deals' => $deals];
        $deal = static fn(string $slug, bool $done): array => ['slug' => $slug, 'name' => 'Deal ' . $slug, 'isDone' => $done, 'url' => null];
        $this->withFixtures(
            ['registrations.json' => ['7' => $row($deal('b', false), $deal('a', true)), '2' => $row($deal('a', true), $deal('b', false))]],
            static fn(LocalProgramProvider $provider) => self::assertEquals(
                [new DealGroup('b', 'Deal b', [2, 7]), new DealGroup('a', 'Deal a', [])],
                $provider->getPendingDeals(),
            ),
        );
    }

    public function testEnrolmentsListThePaidParticipants(): void
    {
        $provider = $this->blocks();
        self::assertEquals(
            [new ParticipantEnrolment(1, 'ist', null, [10]), new ParticipantEnrolment(3, 'tl', null, [10, 12, 21])],
            $provider->getEnrolments(),
        );

        // the picks made in the app count
        $provider->unregister(self::token(1), 10);
        self::assertSame([], $this->blocks()->getEnrolments()[0]->programmeIds);
        $provider->register(self::token(1), 12);
        self::assertSame([12], $this->blocks()->getEnrolments()[0]->programmeIds);

        // without a registrations file nobody's status is known: everybody is listed
        self::assertEquals(
            [new ParticipantEnrolment(1, 'ist', 'orange', []), new ParticipantEnrolment(2, 'ist', 'green', []), new ParticipantEnrolment(3, 'tl', 'orange', []), new ParticipantEnrolment(4, 'ot', null, [])],
            array_map(static fn(ParticipantEnrolment $one): ParticipantEnrolment => new ParticipantEnrolment($one->id, $one->role, $one->subcamp, []), $this->roles()->getEnrolments()),
        );
        // and an event without registered.json has its participant 1, with nothing
        self::assertEquals([new ParticipantEnrolment(1, null, null, [])], (new LocalProgramProvider($this->stateDir . '/none/fixtures', $this->stateDir))->getEnrolments());
    }

    /** kissj lists everyone who has paid, with `[]` when they hold nothing: registered.json need not name them. */
    public function testAPaidParticipantWithoutARegisteredRowIsListedWithNothing(): void
    {
        $row = static fn(string $status): array => ['status' => $status, 'personalCode' => null, 'entryCode' => null, 'group' => null, 'deals' => []];
        $this->withFixtures(
            [
                'programs.json' => [['id' => 10]],
                'registered.json' => ['5' => [10]],
                'registrations.json' => ['7' => $row('paid'), '6' => $row('approved'), '5' => $row('paid')],
            ],
            static fn(LocalProgramProvider $provider) => self::assertEquals(
                [new ParticipantEnrolment(5, null, null, [10]), new ParticipantEnrolment(7, null, null, [])],
                $provider->getEnrolments(),
            ),
        );
    }

    public function testNoOccupancyFileIsNoOccupancy(): void
    {
        self::assertSame([], $this->korbo()->getOccupancy());

        $this->withFixtures(
            ['programs.json' => [['id' => 1]], 'registration.json' => ['start' => '2020-01-01T00:00:00+01:00', 'end' => '2099-01-01T00:00:00+01:00']],
            static function (LocalProgramProvider $provider): void {
                self::assertSame([], $provider->getOccupancy());
                $provider->register(self::token(1), 1);
                self::assertSame([1], self::held($provider, 1));
            },
        );
    }

    /** As kissj, an auto-enrolled programme has no occupancy; a row that is not two counts is left out. */
    public function testIrregularOccupancyRowsAreLeftOut(): void
    {
        $this->withFixtures(
            [
                'programs.json' => [['id' => 1, 'preregistered' => true], ['id' => 2], ['id' => 3], ['id' => 4], ['id' => 5]],
                'occupancy.json' => [
                    '1' => ['capacity' => 5, 'enrolled' => 1], '2' => ['capacity' => 5], '3' => ['capacity' => -1, 'enrolled' => 1],
                    '4' => 'x', '5' => ['capacity' => 0, 'enrolled' => 0], '99' => ['capacity' => 5, 'enrolled' => 1],
                ],
            ],
            static fn(LocalProgramProvider $provider) => self::assertEquals([5 => new Occupancy(0, 0)], $provider->getOccupancy()),
        );
    }

    public function testAFullProgrammeRefusesFull(): void
    {
        $provider = $this->blocks();

        self::assertSame('full', self::refusal(fn() => $provider->register(self::token(1), 21)));
        self::assertSame([10], self::held($provider, 1));

        // the app's own registration takes 11's last place
        $provider->register(self::token(2), 11);
        self::assertSame('full', self::refusal(fn() => $provider->register(self::token(4), 11)));
    }

    public function testAStartedProgrammeRefusesStarted(): void
    {
        $provider = $this->blocks(self::STARTED);

        self::assertSame('started', self::refusal(fn() => $provider->register(self::token(1), 11)));
        self::assertSame('started', self::refusal(fn() => $provider->unregister(self::token(1), 10)));
        self::assertSame('started', self::refusal(fn() => $provider->swap(self::token(1), 12, [10])), 'a listed one has started');
        self::assertSame([10], self::held($provider, 1));
        $provider->register(self::token(1), 12);
        self::assertSame([10, 12], self::held($provider, 1));

        // the start itself is not in the future
        self::assertSame('started', self::refusal(fn() => $this->blocks('2027-05-20 12:30')->unregister(self::token(1), 12)));
    }

    public function testAnOverlapAcrossRequiredSectionsIsAConflict(): void
    {
        $provider = $this->blocks();

        self::assertSame('conflict', self::refusal(fn() => $provider->register(self::token(1), 11)));
        self::assertSame([10], self::held($provider, 1));
    }

    public function testTouchingProgrammesDoNotConflict(): void
    {
        $provider = $this->blocks();
        $provider->register(self::token(1), 12);
        $provider->register(self::token(4), 11);
        $provider->register(self::token(4), 12);

        self::assertSame([10, 12], self::held($provider, 1));
        self::assertSame([11, 12], self::held($provider, 4), '12 starts as 11 ends');
    }

    public function testAnOverlapOfTwoProgrammesWithEnrolmentIsAConflictWhateverTheirSections(): void
    {
        $at = static fn(string $time): array => ['date' => '2098-05-20 ' . $time . ':00'];
        $this->withFixtures(
            [
                'sections.json' => [['id' => 1, 'name' => 'Společný program'], ['id' => 2, 'name' => 'Dílny', 'isRequired' => true]],
                'programs.json' => [
                    ['id' => 1, 'section' => ['id' => 1], 'start' => $at('09:00'), 'end' => $at('11:00')],
                    ['id' => 2, 'section' => ['id' => 1], 'start' => $at('10:00'), 'end' => $at('12:00')],
                    ['id' => 3, 'section' => ['id' => 2], 'start' => $at('10:00'), 'end' => $at('12:00')],
                    ['id' => 4, 'section' => ['id' => 2], 'start' => $at('09:00'), 'end' => $at('18:00'), 'open' => true],
                ],
                'registered.json' => ['1' => [1], '2' => [3], '3' => [4]],
                'registration.json' => ['start' => '2020-01-01T00:00:00+01:00', 'end' => '2099-01-01T00:00:00+01:00'],
            ],
            static function (LocalProgramProvider $provider): void {
                self::assertSame('conflict', self::refusal(static fn() => $provider->register(self::token(1), 2)), 'both plain');
                self::assertSame('conflict', self::refusal(static fn() => $provider->register(self::token(1), 3)), 'a plain one held');
                self::assertSame('conflict', self::refusal(static fn() => $provider->register(self::token(2), 1)), 'a plain target');

                $provider->register(self::token(3), 3);
                self::assertSame([3, 4], self::held($provider, 3), 'an open one held overlaps nothing');
            },
        );
    }

    /** As at kissj: no window, no limit and no conflict, only the start locks it; a swap still needs the window. */
    public function testAnOpenProgrammeIsAddedAndLeftWithoutAWindow(): void
    {
        $provider = $this->blocks('2027-03-01T12:00:00+01:00');

        $provider->register(self::token(1), 30);
        self::assertSame([10, 30], self::held($provider, 1));
        self::assertSame('alreadyRegistered', self::refusal(fn() => $provider->register(self::token(1), 30)));
        $provider->unregister(self::token(1), 30);
        self::assertSame([10], self::held($provider, 1));
        self::assertSame('closed', self::refusal(fn() => $provider->swap(self::token(1), 30, [10])));
        self::assertSame('closed', self::refusal(fn() => $provider->register(self::token(1), 12)));
        self::assertSame('closed', self::refusal(fn() => $provider->register(self::token(1), 999)));
        self::assertSame('started', self::refusal(fn() => $this->blocks(self::STARTED)->register(self::token(1), 30)));
    }

    /** One that an organiser assigned may be given back, alone or in a swap. */
    public function testAnOpenProgrammeMayBeWithdrawnFrom(): void
    {
        file_put_contents($this->stateDir . '/blocks.json', json_encode(['registrations' => ['1' => [10, 30], '2' => [30]]], JSON_THROW_ON_ERROR));
        $provider = $this->blocks();

        $provider->unregister(self::token(1), 30);
        self::assertSame([10], self::held($provider, 1));
        $provider->swap(self::token(2), 12, [30]);
        self::assertSame([12], self::held($provider, 2));
    }

    public function testOccupancyLeavesOutOpenProgrammes(): void
    {
        $file = json_decode((string) file_get_contents(dirname(__DIR__) . '/fixtures/events/blocks/fixtures/occupancy.json'), true, flags: JSON_THROW_ON_ERROR);

        self::assertIsArray($file);
        self::assertArrayHasKey(30, $file);
        self::assertArrayNotHasKey(30, $this->blocks()->getOccupancy());
    }

    public function testSwapWithdrawsTheListedAndRegistersTheTarget(): void
    {
        $provider = $this->blocks();
        $provider->swap(self::token(1), 11, [10]);

        self::assertSame([11], self::held($this->blocks(), 1));
        self::assertEquals(new Occupancy(2, 2), $provider->getOccupancy()[11]);
        self::assertEquals(new Occupancy(30, 21), $provider->getOccupancy()[10]);
    }

    public function testSwapIntoAFullProgrammeChangesNothing(): void
    {
        $provider = $this->blocks();

        self::assertSame('full', self::refusal(fn() => $provider->swap(self::token(2), 21, [20])));
        self::assertSame([20], self::held($provider, 2));
    }

    public function testSwapListingAProgrammeNotHeldIsRefused(): void
    {
        $provider = $this->blocks();

        self::assertSame('notRegistered', self::refusal(fn() => $provider->swap(self::token(1), 11, [10, 12])));
        self::assertSame([10], self::held($provider, 1));
    }

    public function testSwapKeepsAConflictThatIsNotListed(): void
    {
        $provider = $this->blocks();

        self::assertSame('conflict', self::refusal(fn() => $provider->swap(self::token(3), 20, [10])));
        self::assertSame([10, 12, 21], self::held($provider, 3));
    }

    /** The contract's order: the target's codes first, then each listed programme's, in the order sent. */
    public function testASwapsRefusalsInTheContractsOrder(): void
    {
        $provider = $this->blocks();

        self::assertSame('notFound', self::refusal(fn() => $provider->swap(self::token(1), 99, [12])));
        self::assertSame('notPossible', self::refusal(fn() => $provider->swap(self::token(1), 1, [99])));
        self::assertSame('alreadyRegistered', self::refusal(fn() => $provider->swap(self::token(1), 10, [99])));
        self::assertSame('notFound', self::refusal(fn() => $provider->swap(self::token(1), 11, [99, 1])));
        self::assertSame('notPossible', self::refusal(fn() => $provider->swap(self::token(1), 11, [1, 99])));
        self::assertSame('closed', self::refusal(fn() => $this->blocks('2027-03-01 12:00')->swap(self::token(1), 11, [10])));
    }

    /** kissj answers such a list with a plain-text 400, which is an outage and no refusal. */
    public function testASwapWithoutAListOfOneToTenProgrammesIsAnOutage(): void
    {
        foreach ([[], [10, 10], [0], range(1, 11)] as $withdrawFrom) {
            try {
                $this->blocks()->swap(self::token(1), 11, $withdrawFrom);
                self::fail('accepted ' . json_encode($withdrawFrom));
            } catch (\App\Program\ProgramUnavailableException) {
                self::assertSame([10], self::held($this->blocks(), 1));
            }
        }
    }
}
