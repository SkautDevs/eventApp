<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Cache\FileCache;
use App\Program\CachingProgramProvider;
use App\Program\Deal;
use App\Program\DealGroup;
use App\Program\Freshness;
use App\Program\Group;
use App\Program\KissjTransferException;
use App\Program\Occupancy;
use App\Program\Pairing;
use App\Program\Place;
use App\Program\PairingPoll;
use App\Program\PairingStatus;
use App\Program\Participant;
use App\Program\ParticipantEnrolment;
use App\Program\ProgramDataException;
use App\Program\Programme;
use App\Program\ProgramProviderInterface;
use App\Program\Registration;
use App\Program\RegistrationRefusedException;
use App\Program\RegistrationWindow;
use App\Program\RoleGroup;
use App\Program\Section;
use App\Program\SubcampGroup;
use App\Program\SessionExpiredException;
use App\Program\ProgramUnavailableException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\FixedClock;

final class CachingProgramProviderTest extends TestCase
{
    private const array SECTIONS = [
        10 => ['id' => 10, 'title' => 'Putování', 'description' => null, 'required' => true],
        1 => ['id' => 1, 'title' => 'Hlavní program', 'description' => null, 'required' => false],
    ];

    private const array PROGRAMMES = [[
        'id' => 5, 'name' => 'Ukázková vycházka', 'section' => ['id' => 10],
        'start' => ['date' => '2027-06-03 08:00:00'], 'end' => ['date' => '2027-06-03 12:00:00'],
        'lector' => null, 'location' => 'Sraz u brány', 'perex' => null, 'tools' => null, 'preregistered' => false,
    ]];

    private const array OLD_PROGRAMMES = [[
        'id' => 5, 'name' => 'Včerejší vycházka', 'section' => ['id' => 10],
        'start' => ['date' => '2027-06-03 08:00:00'], 'end' => ['date' => '2027-06-03 12:00:00'],
        'lector' => null, 'location' => 'Sraz u brány', 'perex' => null, 'tools' => null, 'preregistered' => false,
    ]];

    private const array REGISTRATION = ['start' => '2027-03-15T18:00:00+01:00', 'end' => '2027-05-19T00:00:00+02:00'];

    /** the empty registration FakeProgramProvider answers with, as the decorator stores it */
    private const array REGISTRATION_ROW = ['status' => 'open', 'personalCode' => null, 'entryCode' => null, 'group' => null, 'deals' => []];

    /** the device session token; the cache must never write it anywhere */
    private const string TOKEN = 'stub-1-0123456789abcdef';

    private string $dir;

    private \DateTimeImmutable $now;

    /** the clock every cache and provider of the test reads; setNow() moves it with $now */
    private FixedClock $clock;

    /** @var list<\Throwable> what reached the collector */
    private array $reported = [];

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/caching-provider-' . bin2hex(random_bytes(4));
        $this->now = new \DateTimeImmutable('2026-10-04 12:00:00', new \DateTimeZone('Europe/Prague'));
        $this->clock = new FixedClock($this->now);
        $this->reported = [];
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir . '/*') ?: [] as $file) {
            unlink($file);
        }
        @rmdir($this->dir);
    }

    private function setNow(\DateTimeImmutable $now): void
    {
        $this->now = $now;
        $this->clock->set($now);
    }

    private function cache(): FileCache
    {
        return new FileCache($this->dir, $this->clock);
    }

    private function provider(FakeProgramProvider $inner, ?Freshness $freshness = null, int $ttl = 300, ?FileCache $cache = null, float $lockWait = 12.0): CachingProgramProvider
    {
        return new CachingProgramProvider(
            inner: $inner,
            cache: $cache ?? $this->cache(),
            freshness: $freshness ?? new Freshness(new FixedClock($this->now)),
            ttl: $ttl,
            clock: $this->clock,
            report: function (\Throwable $e): void {
                $this->reported[] = $e;
            },
            lockWait: $lockWait,
        );
    }

    /** An entry as it would have been written $age seconds before "now". */
    private function seed(string $key, mixed $data, int $age): void
    {
        $then = $this->now->modify(sprintf('-%d seconds', $age));
        (new FileCache($this->dir, new FixedClock($then)))->set($key, $data);
    }

    /** A list entry as the decorator writes it. */
    private static function listEntry(array $programmes): array
    {
        return ['sections' => self::SECTIONS, 'programmes' => $programmes, 'registration' => self::REGISTRATION];
    }

    /** A session entry as the decorator writes it. */
    /**
     * A session entry as a release since contract 6.1 writes it, but without `role`: the
     * `subcamp` and `registration` keys it must have to be a hit, with no subcamp.
     */
    private static function sessionEntry(array $programmes): array
    {
        return ['id' => 1, 'nickname' => 'Jana', 'programmes' => $programmes, 'subcamp' => null, 'registration' => self::REGISTRATION_ROW];
    }

    /** @return list<array> the programmes of the participant behind TOKEN, through $provider, as rows */
    private static function mine(CachingProgramProvider $provider): array
    {
        return self::rows($provider->getParticipant(self::TOKEN)->programmes);
    }

    /**
     * @param list<Programme> $programmes
     * @return list<array<string, mixed>> the rows they are stored as
     */
    private static function rows(array $programmes): array
    {
        return array_map(static fn(Programme $programme): array => $programme->toArray(), $programmes);
    }

    /**
     * @param array<int, Section> $sections
     * @return array<int, array<string, mixed>> the rows they are stored as, keys kept
     */
    private static function sectionRows(array $sections): array
    {
        return array_map(static fn(Section $section): array => $section->toArray(), $sections);
    }

    private static function down(): ProgramUnavailableException
    {
        return new \App\Program\ProgramUnavailableException('down');
    }

    public function testAFreshEntryMakesNoInnerCall(): void
    {
        $this->seed(CachingProgramProvider::LIST_KEY, self::listEntry(self::OLD_PROGRAMMES), 299);
        $inner = new FakeProgramProvider(self::SECTIONS, self::PROGRAMMES);

        $provider = $this->provider($inner);

        self::assertSame(self::OLD_PROGRAMMES, self::rows($provider->getPrograms()));
        self::assertSame(self::SECTIONS, self::sectionRows($provider->getSections()));
        self::assertSame(0, $inner->listCalls);
    }

    public function testAMissingEntryIsFetchedOnceForBothGettersAndWritten(): void
    {
        $inner = new FakeProgramProvider(self::SECTIONS, self::PROGRAMMES);
        $provider = $this->provider($inner);

        self::assertSame(self::PROGRAMMES, self::rows($provider->getPrograms()));
        self::assertSame(self::SECTIONS, self::sectionRows($provider->getSections()));

        // one fetch is getSections() + getPrograms() + getRegistrationWindow() on the inner provider
        self::assertSame(2, $inner->listCalls);
        self::assertSame(1, $inner->windowCalls);
        $entry = $this->cache()->get(CachingProgramProvider::LIST_KEY);
        self::assertSame(self::listEntry(self::PROGRAMMES) + ['places' => [], 'subcamps' => []], $entry->data);
        self::assertSame($this->now->format(\DATE_ATOM), $entry->fetchedAt->format(\DATE_ATOM));
    }

    public function testAnExpiredEntryIsRefetchedAndRewritten(): void
    {
        $this->seed(CachingProgramProvider::LIST_KEY, self::listEntry(self::OLD_PROGRAMMES), 301);
        $inner = new FakeProgramProvider(self::SECTIONS, self::PROGRAMMES);

        self::assertSame(self::PROGRAMMES, self::rows($this->provider($inner)->getPrograms()));

        self::assertSame(2, $inner->listCalls);
        self::assertSame(self::PROGRAMMES, $this->cache()->get(CachingProgramProvider::LIST_KEY)->data['programmes']);
        self::assertSame([], $this->reported);
    }

    public function testAnExpiredEntryIsServedWhenKissjCannotBeReached(): void
    {
        $this->seed(CachingProgramProvider::LIST_KEY, self::listEntry(self::OLD_PROGRAMMES), 86400 * 2);
        $inner = new FakeProgramProvider(self::SECTIONS, self::PROGRAMMES);
        $inner->failure = self::down();

        $provider = $this->provider($inner);

        // however old: Tuesday's schedule beats an empty grid on Thursday
        self::assertSame(self::OLD_PROGRAMMES, self::rows($provider->getPrograms()));
        self::assertSame(self::SECTIONS, self::sectionRows($provider->getSections()));
        self::assertCount(1, $this->reported);
        self::assertSame($inner->failure, $this->reported[0]);
    }

    public function testAMalformedAnswerAlsoFallsBackToTheStaleEntry(): void
    {
        $this->seed(CachingProgramProvider::LIST_KEY, self::listEntry(self::OLD_PROGRAMMES), 301);
        $inner = new FakeProgramProvider(self::SECTIONS, self::PROGRAMMES);
        $inner->failure = new ProgramDataException('kissj sent no list of programmes for v3/programme/list');

        self::assertSame(self::OLD_PROGRAMMES, self::rows($this->provider($inner)->getPrograms()));
        self::assertCount(1, $this->reported);
        self::assertInstanceOf(ProgramDataException::class, $this->reported[0]);
    }

    public function testWithoutAnEntryAFailureGoesThroughUnchanged(): void
    {
        $inner = new FakeProgramProvider(self::SECTIONS, self::PROGRAMMES);
        $inner->failure = self::down();

        try {
            $this->provider($inner)->getPrograms();
            self::fail('the failure was swallowed');
        } catch (ProgramUnavailableException $e) {
            self::assertSame($inner->failure, $e);
        }
        self::assertSame([], $this->reported, 'the module reports nothing either: it shows its notice');
    }

    /** The list entry carries the window, so the window costs no request of its own. */
    public function testTheWindowComesFromTheListEntry(): void
    {
        $inner = new FakeProgramProvider(self::SECTIONS, self::PROGRAMMES);
        $provider = $this->provider($inner);

        $provider->getPrograms();
        $window = $provider->getRegistrationWindow();

        self::assertSame(self::REGISTRATION['start'], $window->start?->format(\DATE_ATOM));
        self::assertSame(self::REGISTRATION['end'], $window->end?->format(\DATE_ATOM));
        self::assertSame(2, $inner->listCalls);
        self::assertSame(1, $inner->windowCalls, 'no second fetch for the window');
    }

    public function testAFreshListEntryAnswersTheWindowWithoutAsking(): void
    {
        $this->seed(CachingProgramProvider::LIST_KEY, ['sections' => self::SECTIONS, 'programmes' => [], 'registration' => ['start' => null, 'end' => '2027-05-19T00:00:00+02:00']], 10);
        $inner = new FakeProgramProvider(self::SECTIONS, self::PROGRAMMES);

        $window = $this->provider($inner)->getRegistrationWindow();

        self::assertNull($window->start);
        self::assertSame('2027-05-19T00:00:00+02:00', $window->end?->format(\DATE_ATOM));
        self::assertSame('Europe/Prague', $window->end?->getTimezone()->getName());
        self::assertSame(0, $inner->listCalls + $inner->windowCalls);
    }

    public function testParticipantIdsForAProgrammeAreNeverCached(): void
    {
        $inner = new FakeProgramProvider(self::SECTIONS, self::PROGRAMMES);
        $provider = $this->provider($inner);

        self::assertSame([1], $provider->getParticipantIdsForProgramme(5));
        self::assertSame([1], $provider->getParticipantIdsForProgramme(5));

        self::assertSame(2, $inner->participantIdCalls);
        self::assertSame([], glob($this->dir . '/*') ?: []);
    }

    public function testRolesAreNeverCached(): void
    {
        $inner = new FakeProgramProvider(self::SECTIONS, self::PROGRAMMES);
        $inner->roles = [new RoleGroup('ist', [1, 2])];
        $provider = $this->provider($inner);

        self::assertEquals([new RoleGroup('ist', [1, 2])], $provider->getRoles());
        self::assertEquals([new RoleGroup('ist', [1, 2])], $provider->getRoles());

        self::assertSame(2, $inner->rolesCalls);
        self::assertSame([], glob($this->dir . '/*') ?: []);
    }

    public function testRolesAreNotAskedForWhileTheBreakerIsOpen(): void
    {
        $this->seed(CachingProgramProvider::DOWN_KEY, null, CachingProgramProvider::BREAKER_SECONDS - 1);
        $inner = new FakeProgramProvider(self::SECTIONS, self::PROGRAMMES);
        $inner->roles = [new RoleGroup('ist', [1, 2])];
        $provider = $this->provider($inner);

        try {
            $provider->getRoles();
            self::fail('an open breaker answers the roles with an outage');
        } catch (ProgramUnavailableException) {
        }
        self::assertSame(0, $inner->rolesCalls, 'kissj is not asked');

        // once the breaker has closed, kissj is asked again
        $this->setNow($this->now->modify(sprintf('+%d seconds', 2)));
        self::assertEquals([new RoleGroup('ist', [1, 2])], $provider->getRoles());
        self::assertSame(1, $inner->rolesCalls);
    }

    public function testRolesAreNotAskedForAfterAFailureInTheSameRequest(): void
    {
        // a cache that cannot be written keeps no breaker: only the request's own failure remembers the outage
        $blocker = (string) tempnam(sys_get_temp_dir(), 'cache-blocker');
        try {
            $inner = new FakeProgramProvider(self::SECTIONS, self::PROGRAMMES);
            $inner->failure = self::down();
            $inner->roles = [new RoleGroup('ist', [1, 2])];
            $freshness = new Freshness(new FixedClock($this->now));
            $provider = $this->provider($inner, $freshness, cache: new FileCache($blocker . '/cache', $this->clock));

            try {
                $provider->getPrograms();
                self::fail('the list is down and nothing is cached');
            } catch (ProgramUnavailableException) {
            }
            try {
                $provider->getRoles();
                self::fail('the request already failed');
            } catch (ProgramUnavailableException) {
            }
            self::assertSame(0, $inner->rolesCalls, 'kissj is not asked again in this request');

            // the next request asks
            $freshness->reset($this->now);
            self::assertEquals([new RoleGroup('ist', [1, 2])], $provider->getRoles());
            self::assertSame(1, $inner->rolesCalls);
        } finally {
            unlink($blocker);
        }
    }

    /** A kissj before contract 4.1 answers the roles with a 404: that must not mark kissj down for the readers. */
    public function testARolesFailureOpensNoBreakerAndIsNotRemembered(): void
    {
        $inner = new FakeProgramProvider(self::SECTIONS, self::PROGRAMMES);
        $inner->rolesFailure = self::down();
        $provider = $this->provider($inner);

        foreach ([1, 2] as $call) {
            try {
                $provider->getRoles();
                self::fail('the failure passes through');
            } catch (ProgramUnavailableException $e) {
                self::assertSame($inner->rolesFailure, $e);
            }
            self::assertSame($call, $inner->rolesCalls, 'asked each call');
        }
        self::assertNull($this->cache()->get(CachingProgramProvider::DOWN_KEY), 'no breaker');
        self::assertSame(self::PROGRAMMES, self::rows($provider->getPrograms()), 'the list is still asked for');
    }

    public function testTheParticipantsRoleIsCached(): void
    {
        $inner = new FakeProgramProvider(self::SECTIONS, self::PROGRAMMES, mine: self::PROGRAMMES);
        $inner->role = 'ist';

        self::assertSame('ist', $this->provider($inner)->getParticipant(self::TOKEN)->role);
        // the next request: a fresh entry, served without asking
        self::assertSame('ist', $this->provider($inner)->getParticipant(self::TOKEN)->role);

        self::assertSame(1, $inner->identityCalls);
        self::assertSame('ist', $this->cache()->get(CachingProgramProvider::sessionKey(self::TOKEN))->data['role']);
    }

    /** An entry without `role` (and with the `subcamp` key) reads as no role, fresh or stale. */
    public function testAnEntryWithoutARoleIsStillUsable(): void
    {
        $key = CachingProgramProvider::sessionKey(self::TOKEN);
        $this->seed($key, self::sessionEntry(self::OLD_PROGRAMMES), 10);
        $inner = new FakeProgramProvider(self::SECTIONS, self::PROGRAMMES, mine: self::PROGRAMMES);
        $inner->role = 'ist';

        $fresh = $this->provider($inner)->getParticipant(self::TOKEN);
        self::assertNull($fresh->role);
        self::assertSame(self::OLD_PROGRAMMES, self::rows($fresh->programmes));
        self::assertSame(0, $inner->identityCalls);

        $this->seed($key, self::sessionEntry(self::OLD_PROGRAMMES), 301);
        $inner->identityFailure = self::down();

        $stale = $this->provider($inner)->getParticipant(self::TOKEN);
        self::assertNull($stale->role);
        self::assertSame(self::OLD_PROGRAMMES, self::rows($stale->programmes));
        self::assertSame(1, $inner->identityCalls);
        self::assertCount(1, $this->reported);
    }

    public function testSubcampGroupsAreNeverCached(): void
    {
        $inner = new FakeProgramProvider(self::SECTIONS, self::PROGRAMMES);
        $inner->subcampGroups = [new SubcampGroup('orange', [1, 2])];
        $provider = $this->provider($inner);

        self::assertEquals([new SubcampGroup('orange', [1, 2])], $provider->getSubcampGroups());
        self::assertEquals([new SubcampGroup('orange', [1, 2])], $provider->getSubcampGroups());

        self::assertSame(2, $inner->subcampGroupsCalls);
        self::assertSame([], glob($this->dir . '/*') ?: []);
    }

    public function testSubcampGroupsAreNotAskedForWhileTheBreakerIsOpen(): void
    {
        $this->seed(CachingProgramProvider::DOWN_KEY, null, CachingProgramProvider::BREAKER_SECONDS - 1);
        $inner = new FakeProgramProvider(self::SECTIONS, self::PROGRAMMES);
        $inner->subcampGroups = [new SubcampGroup('orange', [1, 2])];
        $provider = $this->provider($inner);

        try {
            $provider->getSubcampGroups();
            self::fail('an open breaker answers the subcamps with an outage');
        } catch (ProgramUnavailableException $e) {
            self::assertSame('kissj is marked down: the subcamps were not asked for', $e->getMessage());
        }
        self::assertSame(0, $inner->subcampGroupsCalls, 'kissj is not asked');

        $this->setNow($this->now->modify('+2 seconds'));
        self::assertEquals([new SubcampGroup('orange', [1, 2])], $provider->getSubcampGroups());
        self::assertSame(1, $inner->subcampGroupsCalls);
    }

    public function testSubcampGroupsAreNotAskedForAfterAFailureInTheSameRequest(): void
    {
        $blocker = (string) tempnam(sys_get_temp_dir(), 'cache-blocker');
        try {
            $inner = new FakeProgramProvider(self::SECTIONS, self::PROGRAMMES);
            $inner->failure = self::down();
            $inner->subcampGroups = [new SubcampGroup('orange', [1, 2])];
            $freshness = new Freshness(new FixedClock($this->now));
            $provider = $this->provider($inner, $freshness, cache: new FileCache($blocker . '/cache', $this->clock));

            try {
                $provider->getPrograms();
                self::fail('the list is down and nothing is cached');
            } catch (ProgramUnavailableException) {
            }
            try {
                $provider->getSubcampGroups();
                self::fail('the request already failed');
            } catch (ProgramUnavailableException) {
            }
            self::assertSame(0, $inner->subcampGroupsCalls, 'kissj is not asked again in this request');

            $freshness->reset($this->now);
            self::assertEquals([new SubcampGroup('orange', [1, 2])], $provider->getSubcampGroups());
            self::assertSame(1, $inner->subcampGroupsCalls);
        } finally {
            unlink($blocker);
        }
    }

    /** A kissj before contract 4.2 answers the subcamps with a 404: that must not mark kissj down for the readers. */
    public function testASubcampGroupsFailureOpensNoBreakerAndIsNotRemembered(): void
    {
        $inner = new FakeProgramProvider(self::SECTIONS, self::PROGRAMMES);
        $inner->subcampGroupsFailure = self::down();
        $provider = $this->provider($inner);

        foreach ([1, 2] as $call) {
            try {
                $provider->getSubcampGroups();
                self::fail('the failure passes through');
            } catch (ProgramUnavailableException $e) {
                self::assertSame($inner->subcampGroupsFailure, $e);
            }
            self::assertSame($call, $inner->subcampGroupsCalls, 'asked each call');
        }
        self::assertNull($this->cache()->get(CachingProgramProvider::DOWN_KEY), 'no breaker');
        self::assertSame(self::PROGRAMMES, self::rows($provider->getPrograms()), 'the list is still asked for');
    }

    public function testTheParticipantsSubcampIsCached(): void
    {
        $inner = new FakeProgramProvider(self::SECTIONS, self::PROGRAMMES, mine: self::PROGRAMMES);
        $inner->subcamp = 'orange';

        self::assertSame('orange', $this->provider($inner)->getParticipant(self::TOKEN)->subcamp);
        self::assertSame('orange', $this->provider($inner)->getParticipant(self::TOKEN)->subcamp);

        self::assertSame(1, $inner->identityCalls);
        self::assertSame('orange', $this->cache()->get(CachingProgramProvider::sessionKey(self::TOKEN))->data['subcamp']);
    }

    /** Review Focus 4: the previous release wrote the session entry without `subcamp`: it reads as none. */
    /**
     * Review Focus 4 (fix wave M4): an entry written before this release has no `subcamp`
     * key. Read as "no subcamp" it would hide the reader's own subcamp's programmes until it
     * expired, so even a fresh one is a miss and the participant is read again.
     */
    public function testAnEntryWithoutASubcampKeyIsAMiss(): void
    {
        $key = CachingProgramProvider::sessionKey(self::TOKEN);
        $this->seed($key, ['id' => 1, 'nickname' => 'Jana', 'programmes' => self::OLD_PROGRAMMES, 'role' => 'tl', 'registration' => self::REGISTRATION_ROW], 10);
        $inner = new FakeProgramProvider(self::SECTIONS, self::PROGRAMMES, mine: self::PROGRAMMES);
        $inner->role = 'tl';
        $inner->subcamp = 'orange';

        $participant = $this->provider($inner)->getParticipant(self::TOKEN);

        self::assertSame('orange', $participant->subcamp);
        self::assertSame(self::PROGRAMMES, self::rows($participant->programmes));
        self::assertSame(1, $inner->identityCalls);
        self::assertSame('orange', $this->cache()->get($key)->data['subcamp'], 'rewritten with the key');
    }

    /** `"subcamp": null` is a participant without a subcamp: a fresh entry with it is a hit. */
    public function testAnEntryWithANullSubcampIsAHit(): void
    {
        $this->seed(CachingProgramProvider::sessionKey(self::TOKEN), ['id' => 1, 'nickname' => 'Jana', 'programmes' => self::OLD_PROGRAMMES, 'role' => 'tl', 'subcamp' => null, 'registration' => self::REGISTRATION_ROW], 10);
        $inner = new FakeProgramProvider(self::SECTIONS, self::PROGRAMMES, mine: self::PROGRAMMES);
        $inner->subcamp = 'orange';

        $participant = $this->provider($inner)->getParticipant(self::TOKEN);

        self::assertNull($participant->subcamp);
        self::assertSame('tl', $participant->role);
        self::assertSame(0, $inner->identityCalls);
    }

    public function testAnEntryWithASubcampThatIsNoStringIsTreatedAsMissing(): void
    {
        $this->seed(CachingProgramProvider::sessionKey(self::TOKEN), ['subcamp' => 5] + self::sessionEntry(self::OLD_PROGRAMMES), 10);
        $inner = new FakeProgramProvider(self::SECTIONS, self::PROGRAMMES, mine: self::PROGRAMMES);
        $inner->subcamp = 'green';

        self::assertSame('green', $this->provider($inner)->getParticipant(self::TOKEN)->subcamp);
        self::assertSame(1, $inner->identityCalls);
    }

    public function testAnEntryWithARoleThatIsNoStringIsTreatedAsMissing(): void
    {
        $this->seed(CachingProgramProvider::sessionKey(self::TOKEN), self::sessionEntry(self::OLD_PROGRAMMES) + ['role' => 5], 10);
        $inner = new FakeProgramProvider(self::SECTIONS, self::PROGRAMMES, mine: self::PROGRAMMES);
        $inner->role = 'tl';

        self::assertSame('tl', $this->provider($inner)->getParticipant(self::TOKEN)->role);
        self::assertSame(1, $inner->identityCalls);
    }

    /** A paid registration with everything in it; the codes are invented. */
    private static function registration(): Registration
    {
        return new Registration(
            'paid',
            'QWERTZ',
            '0b1c7a52-6f0e-4c58-9d3e-2a4b8c1d9e77',
            new Group('troop', 'Stopaři', 'Petr Novák - Bobr', '+420 777 123 456'),
            [new Deal('sfh', 'Bezpečný skauting', false, 'https://deal.example/sfh#token=t1')],
        );
    }

    /** Compared with assertTrue(), so a failure prints no code. */
    public function testTheRegistrationIsCachedWithTheSession(): void
    {
        $inner = new FakeProgramProvider(self::SECTIONS, self::PROGRAMMES, mine: self::PROGRAMMES);
        $inner->registration = self::registration();

        self::assertTrue($this->provider($inner)->getParticipant(self::TOKEN)->registration == self::registration(), 'as fetched');
        self::assertTrue($this->provider($inner)->getParticipant(self::TOKEN)->registration == self::registration(), 'as stored');

        self::assertSame(1, $inner->identityCalls);
    }

    /** The entry holds the entry code and a deal's link: its owner alone reads the file, and no name says anything. */
    public function testTheSessionEntryIsReadableByItsOwnerAlone(): void
    {
        $inner = new FakeProgramProvider(self::SECTIONS, self::PROGRAMMES, mine: self::PROGRAMMES);
        $inner->registration = self::registration();
        $this->provider($inner)->getParticipant(self::TOKEN);

        $key = CachingProgramProvider::sessionKey(self::TOKEN);
        self::assertSame(0o600, fileperms($this->dir . '/' . $key . '.json') & 0o777);
        foreach (glob($this->dir . '/*') ?: [] as $file) {
            self::assertStringStartsWith($key . '.', basename($file));
        }
    }

    /** An entry of the release before the leader's phone; one of a reader without a group is read as it is. */
    public function testASessionEntryWhoseGroupHasNoLeaderPhoneIsReadAgain(): void
    {
        $key = CachingProgramProvider::sessionKey(self::TOKEN);
        $row = self::registration()->toArray();
        self::assertNotNull($row['group']);
        $old = ['registration' => ['group' => array_diff_key($row['group'], ['leaderPhone' => 0])] + $row] + self::sessionEntry(self::OLD_PROGRAMMES);
        $inner = new FakeProgramProvider(self::SECTIONS, self::PROGRAMMES, mine: self::PROGRAMMES);
        $inner->registration = self::registration();

        $this->seed($key, $old, 10);
        self::assertSame('+420 777 123 456', $this->provider($inner)->getParticipant(self::TOKEN)->registration?->group?->leaderPhone);
        self::assertSame(1, $inner->identityCalls);

        $this->seed($key, self::sessionEntry(self::OLD_PROGRAMMES), 10);
        self::assertSame(self::OLD_PROGRAMMES, self::mine($this->provider($inner)));
        self::assertSame(1, $inner->identityCalls, 'a hit');
    }

    /** @return iterable<string, array{array<string, mixed>}> what replaces the entry's `registration`; nothing: as the previous release wrote it */
    public static function entriesWithoutARegistration(): iterable
    {
        yield 'no key' => [[]];
        yield 'null' => [['registration' => null]];
        yield 'an unknown status' => [['registration' => ['status' => 'x'] + self::REGISTRATION_ROW]];
        yield 'no deals' => [['registration' => array_diff_key(self::REGISTRATION_ROW, ['deals' => 0])]];
    }

    /** @param array<string, mixed> $registration */
    #[DataProvider('entriesWithoutARegistration')]
    public function testASessionEntryWithoutARegistrationIsReadAgain(array $registration): void
    {
        $key = CachingProgramProvider::sessionKey(self::TOKEN);
        $old = $registration + array_diff_key(self::sessionEntry(self::OLD_PROGRAMMES), ['registration' => 0]);
        $inner = new FakeProgramProvider(self::SECTIONS, self::PROGRAMMES, mine: self::PROGRAMMES);

        $this->seed($key, $old, 10);
        self::assertSame(self::PROGRAMMES, self::mine($this->provider($inner)), 'a fresh one is a miss');
        self::assertSame(1, $inner->identityCalls);
        self::assertSame(self::REGISTRATION_ROW, $this->cache()->get($key)->data['registration'], 'rewritten with the key');

        // and in an outage it is not served stale: the failure passes to the caller
        $this->seed($key, $old, 301);
        $inner->identityFailure = self::down();
        try {
            $this->provider($inner)->getParticipant(self::TOKEN);
            self::fail('an entry without a registration was served stale');
        } catch (ProgramUnavailableException $e) {
            self::assertSame($inner->identityFailure, $e);
        }
        self::assertSame([], $this->reported, 'nothing was hidden');
    }

    /**
     * The reminders' two reads: the call, the fake's count of them, its answer, and what the
     * outage's message calls it.
     *
     * @return iterable<string, array{\Closure(ProgramProviderInterface): array<object>, \Closure(FakeProgramProvider): int, list<object>, string}>
     */
    public static function reminderReads(): iterable
    {
        yield 'deals' => [
            static fn(ProgramProviderInterface $p): array => $p->getPendingDeals(),
            static fn(FakeProgramProvider $p): int => $p->pendingDealsCalls,
            [new DealGroup('sfh', 'Bezpečný skauting', [1])],
            'deals',
        ];
        yield 'enrolments' => [
            static fn(ProgramProviderInterface $p): array => $p->getEnrolments(),
            static fn(FakeProgramProvider $p): int => $p->enrolmentsCalls,
            [new ParticipantEnrolment(1, 'ist', null, [5])],
            'enrolments',
        ];
    }

    /** @param list<object> $answer */
    #[DataProvider('reminderReads')]
    public function testPendingDealsAndEnrolmentsAreNeverCached(\Closure $read, \Closure $calls, array $answer, string $what): void
    {
        $inner = new FakeProgramProvider(self::SECTIONS, self::PROGRAMMES);
        $provider = $this->provider($inner);

        self::assertEquals($answer, $read($provider));
        self::assertEquals($answer, $read($provider));

        self::assertSame(2, $calls($inner), $what);
        self::assertSame([], glob($this->dir . '/*') ?: []);
    }

    /**
     * Guarded as the roles are: not asked while kissj is known to be down, and a failure of
     * its own opens no breaker.
     *
     * @param list<object> $answer
     */
    #[DataProvider('reminderReads')]
    public function testPendingDealsAndEnrolmentsAreGuardedAsTheRolesAre(\Closure $read, \Closure $calls, array $answer, string $what): void
    {
        $inner = new FakeProgramProvider(self::SECTIONS, self::PROGRAMMES);
        $inner->reminderFailure = self::down();
        $provider = $this->provider($inner);
        try {
            $read($provider);
            self::fail('the failure passes through');
        } catch (ProgramUnavailableException $e) {
            self::assertSame($inner->reminderFailure, $e);
        }
        self::assertNull($this->cache()->get(CachingProgramProvider::DOWN_KEY), 'no breaker');

        $inner->reminderFailure = null;
        $this->seed(CachingProgramProvider::DOWN_KEY, null, CachingProgramProvider::BREAKER_SECONDS - 1);
        try {
            $read($provider);
            self::fail('an open breaker answers with an outage');
        } catch (ProgramUnavailableException $e) {
            self::assertSame(sprintf('kissj is marked down: the %s were not asked for', $what), $e->getMessage());
        }
        self::assertSame(1, $calls($inner), 'kissj is not asked');
    }

    /** A pairing is a conversation with kissj, never an entry: every call reaches it. */
    public function testPairingAndRevokingPassThroughUncached(): void
    {
        $inner = new FakeProgramProvider(self::SECTIONS, self::PROGRAMMES);
        $provider = $this->provider($inner);

        self::assertSame('483291', $provider->startPairing(str_repeat('ab', 32))->userCode);
        self::assertSame('483291', $provider->startPairing(str_repeat('ab', 32))->userCode);
        self::assertSame(PairingStatus::Approved, $provider->pollPairing('0123456789abcdef0123456789abcdef')->status);
        self::assertSame(PairingStatus::Approved, $provider->pollPairing('0123456789abcdef0123456789abcdef')->status);
        $provider->revokeSession(self::TOKEN);

        self::assertSame(['start' => 2, 'poll' => 2, 'revoke' => 1], [
            'start' => $inner->startCalls,
            'poll' => $inner->pollCalls,
            'revoke' => $inner->revokeCalls,
        ]);
        self::assertSame([], glob($this->dir . '/*') ?: []);
    }

    public function testTheExchangeIsNeverCached(): void
    {
        $inner = new FakeProgramProvider(self::SECTIONS, self::PROGRAMMES);
        $provider = $this->provider($inner);
        $token = str_repeat('ab12', 16);

        $first = $provider->exchangeLogin($token);
        $second = $provider->exchangeLogin($token);

        self::assertSame(2, $inner->exchangeCalls);
        self::assertSame(PairingStatus::Approved, $first->status);
        self::assertNotSame($first->sessionToken, $second->sessionToken);
        self::assertSame([], glob($this->dir . '/*') ?: [], 'nothing of it is on disk');
    }

    /** The token works once: while kissj is known to be down it is kept for a later tap. */
    public function testTheExchangeIsNotSentWhileTheBreakerIsOpen(): void
    {
        $this->seed(CachingProgramProvider::DOWN_KEY, null, 30);
        $inner = new FakeProgramProvider(self::SECTIONS, self::PROGRAMMES);

        try {
            $this->provider($inner)->exchangeLogin(str_repeat('ab12', 16));
            self::fail('an open breaker answers with an outage');
        } catch (ProgramUnavailableException $e) {
            self::assertSame('kissj is marked down: the login exchange was not sent', $e->getMessage());
        }
        self::assertSame(0, $inner->exchangeCalls);
    }

    /** One bad token says nothing about kissj: the readers' pages are not made stale by it. */
    public function testAFailedExchangeDoesNotOpenTheBreaker(): void
    {
        $inner = new FakeProgramProvider(self::SECTIONS, self::PROGRAMMES);
        $inner->exchangeFailure = self::down();

        try {
            $this->provider($inner)->exchangeLogin(str_repeat('ab12', 16));
            self::fail('the failure is the caller\'s');
        } catch (ProgramUnavailableException $e) {
            self::assertSame($inner->exchangeFailure, $e);
        }
        self::assertSame(1, $inner->exchangeCalls, 'never retried');
        self::assertNull($this->cache()->get(CachingProgramProvider::DOWN_KEY));
    }

    public function testAnExpiredSessionDeletesTheEntryAndRethrows(): void
    {
        $key = CachingProgramProvider::sessionKey(self::TOKEN);
        $this->seed($key, self::sessionEntry(self::OLD_PROGRAMMES), 301);
        $inner = new FakeProgramProvider(self::SECTIONS, self::PROGRAMMES);
        $inner->identityFailure = new SessionExpiredException();

        try {
            $this->provider($inner)->getParticipant(self::TOKEN);
            self::fail('a session kissj no longer knows must not stay logged in from the cache');
        } catch (SessionExpiredException $e) {
            self::assertSame($inner->identityFailure, $e);
        }
        self::assertNull($this->cache()->get($key));
        self::assertSame([], $this->reported, 'an answer, not an outage');
    }

    public function testTheSessionEntryIsNamedByAHashAndHoldsTheParticipant(): void
    {
        $inner = new FakeProgramProvider(self::SECTIONS, self::PROGRAMMES, mine: self::PROGRAMMES);

        $participant = $this->provider($inner)->getParticipant(self::TOKEN);
        self::assertSame([1, 'Jana', self::PROGRAMMES], [$participant->id, $participant->nickname, self::rows($participant->programmes)]);

        $expected = 'session-' . substr(hash('sha256', self::TOKEN), 0, 32);
        self::assertSame($expected, CachingProgramProvider::sessionKey(self::TOKEN));
        // the entry and the lock that serialises fetching it: both named by the hash
        self::assertSame([$expected . '.json', $expected . '.lock'], array_map('basename', glob($this->dir . '/*') ?: []));
        self::assertStringNotContainsString(self::TOKEN, (string) file_get_contents($this->dir . '/' . $expected . '.json'));
        self::assertSame(['id' => 1, 'nickname' => 'Jana', 'programmes' => self::PROGRAMMES, 'role' => null, 'subcamp' => null, 'registration' => self::REGISTRATION_ROW], $this->cache()->get($expected)->data);
    }

    public function testAFreshSessionEntryIsServedWithoutAsking(): void
    {
        $this->seed(CachingProgramProvider::sessionKey(self::TOKEN), ['id' => 4711, 'nickname' => null, 'programmes' => self::OLD_PROGRAMMES, 'role' => null, 'subcamp' => null, 'registration' => self::REGISTRATION_ROW], 299);
        $inner = new FakeProgramProvider(self::SECTIONS, self::PROGRAMMES, mine: self::PROGRAMMES);

        $participant = $this->provider($inner)->getParticipant(self::TOKEN);

        self::assertSame([4711, null, self::OLD_PROGRAMMES], [$participant->id, $participant->nickname, self::rows($participant->programmes)]);
        self::assertSame(0, $inner->identityCalls);
    }

    /**
     * Review Focus: the redirect after a register or unregister reads the participant
     * again, in the same request or the next one, and must see the change — so a success
     * drops both the entry and this request's memo.
     */
    public function testASuccessfulWriteMakesTheNextReadFresh(): void
    {
        foreach (['register', 'unregister'] as $verb) {
            $this->tearDown();
            $key = CachingProgramProvider::sessionKey(self::TOKEN);
            $this->seed($key, self::sessionEntry(self::OLD_PROGRAMMES), 10);
            $inner = new FakeProgramProvider(self::SECTIONS, self::PROGRAMMES, mine: self::PROGRAMMES);
            $provider = $this->provider($inner);

            self::assertSame(self::OLD_PROGRAMMES, self::mine($provider), $verb);
            self::assertSame(0, $inner->identityCalls, $verb);

            $provider->$verb(self::TOKEN, 5);
            self::assertSame([[self::TOKEN, 5]], $inner->writes[$verb], $verb);
            self::assertNull($this->cache()->get($key), $verb . ': the entry is gone');

            // the same request, so the memo would have answered
            self::assertSame(self::PROGRAMMES, self::mine($provider), $verb);
            self::assertSame(1, $inner->identityCalls, $verb . ': the inner provider was asked');
        }
    }

    public function testARefusedWriteKeepsTheEntry(): void
    {
        foreach (['register', 'unregister'] as $verb) {
            $this->tearDown();
            $key = CachingProgramProvider::sessionKey(self::TOKEN);
            $this->seed($key, self::sessionEntry(self::OLD_PROGRAMMES), 10);
            $inner = new FakeProgramProvider(self::SECTIONS, self::PROGRAMMES, mine: self::PROGRAMMES);
            $inner->writeFailure = new RegistrationRefusedException('full');
            $provider = $this->provider($inner);
            self::mine($provider);

            try {
                $provider->$verb(self::TOKEN, 5);
                self::fail($verb . ': the refusal was swallowed');
            } catch (RegistrationRefusedException $e) {
                self::assertSame($inner->writeFailure, $e, $verb);
            }

            self::assertNotNull($this->cache()->get($key), $verb . ': nothing changed at kissj');
            self::assertSame(self::OLD_PROGRAMMES, self::mine($provider), $verb);
            self::assertSame(0, $inner->identityCalls, $verb);
        }
    }

    /**
     * A register refused as alreadyRegistered, or an unregister as notRegistered (kissj's
     * alreadyEnrolled and notEnrolled, renamed by KissjProgramProvider), says the cached
     * participant is not what kissj holds: the entry and the memo go, so the redirect shows
     * kissj's state. So does `conflict` (below); every other refusal keeps both.
     */
    public function testARefusalThatProvesTheEntryStaleForgetsIt(): void
    {
        foreach (['register' => 'alreadyRegistered', 'unregister' => 'notRegistered'] as $verb => $code) {
            $this->tearDown();
            $key = CachingProgramProvider::sessionKey(self::TOKEN);
            $this->seed($key, self::sessionEntry(self::OLD_PROGRAMMES), 10);
            $inner = new FakeProgramProvider(self::SECTIONS, self::PROGRAMMES, mine: self::PROGRAMMES);
            $inner->writeFailure = new RegistrationRefusedException($code);
            $provider = $this->provider($inner);
            self::assertSame(self::OLD_PROGRAMMES, self::mine($provider), $verb);

            try {
                $provider->$verb(self::TOKEN, 5);
                self::fail($verb . ': the refusal was swallowed');
            } catch (RegistrationRefusedException $e) {
                self::assertSame($inner->writeFailure, $e, $verb);
            }

            self::assertNull($this->cache()->get($key), $verb . ': the entry is gone');
            self::assertSame(self::PROGRAMMES, self::mine($provider), $verb . ': the memo is gone too');
            self::assertSame(1, $inner->identityCalls, $verb);
        }
    }

    /**
     * notFound, closed, notPossible and open say the programme list is not what kissj holds:
     * the programme is gone, the window moved, or the programme became preregistered or open.
     * The list entry and its memo go, so the redirect's read refetches the list and the window. So do
     * `started` and `conflict` (below); any other refusal keeps the list.
     */
    public function testARefusalThatProvesTheListStaleForgetsIt(): void
    {
        foreach (['notFound' => true, 'closed' => true, 'notPossible' => true, 'open' => true, 'full' => false, 'alreadyRegistered' => false] as $code => $forgets) {
            $this->tearDown();
            $this->seed(CachingProgramProvider::LIST_KEY, self::listEntry(self::OLD_PROGRAMMES), 10);
            $inner = new FakeProgramProvider(self::SECTIONS, self::PROGRAMMES);
            $inner->writeFailure = new RegistrationRefusedException($code);
            $provider = $this->provider($inner);
            self::assertSame(self::OLD_PROGRAMMES, self::rows($provider->getPrograms()), $code);

            try {
                $provider->register(self::TOKEN, 5);
                self::fail($code . ': the refusal was swallowed');
            } catch (RegistrationRefusedException $e) {
                self::assertSame($inner->writeFailure, $e, $code);
            }

            if ($forgets) {
                self::assertNull($this->cache()->get(CachingProgramProvider::LIST_KEY), $code . ': the list entry is gone');
                self::assertSame(self::PROGRAMMES, self::rows($provider->getPrograms()), $code . ': the memo is gone too');
                self::assertSame(1, $inner->windowCalls, $code . ': the window was asked again with the list');
            } else {
                self::assertSame(self::OLD_PROGRAMMES, self::rows($provider->getPrograms()), $code);
                self::assertSame(0, $inner->listCalls, $code);
            }
        }
    }

    /** @return iterable<string, array{\Closure(CachingProgramProvider): void, string, bool, bool}> the write, its refusal, whether the participant and the list are asked for again */
    public static function clashes(): iterable
    {
        foreach (self::writes() as $verb => [$write]) {
            if ($verb !== 'unregister') {
                yield $verb . ', conflict' => [$write, 'conflict', true, true];
            }
            yield $verb . ', started' => [$write, 'started', false, true];
        }
    }

    /**
     * The sheet works the swap out from the cached participant and list, by kissj's own rule,
     * and the lock from the list's starts: a `conflict` it did not see coming means either is
     * out of date, a `started` the list.
     */
    #[DataProvider('clashes')]
    public function testARefusalTheSheetDidNotForeseeForgetsWhatItWasDrawnFrom(\Closure $write, string $code, bool $asksForTheParticipant, bool $asksForTheList): void
    {
        $key = CachingProgramProvider::sessionKey(self::TOKEN);
        $this->seed($key, self::sessionEntry(self::OLD_PROGRAMMES), 10);
        $this->seed(CachingProgramProvider::LIST_KEY, self::listEntry(self::OLD_PROGRAMMES), 10);
        $inner = new FakeProgramProvider(self::SECTIONS, self::PROGRAMMES, mine: self::PROGRAMMES);
        $inner->writeFailure = new RegistrationRefusedException($code);
        $provider = $this->provider($inner);
        self::assertSame(self::OLD_PROGRAMMES, self::mine($provider));
        self::assertSame(self::OLD_PROGRAMMES, self::rows($provider->getPrograms()));

        try {
            $write($provider);
            self::fail('the refusal was swallowed');
        } catch (RegistrationRefusedException $e) {
            self::assertSame($inner->writeFailure, $e);
        }

        self::assertSame($asksForTheParticipant ? self::PROGRAMMES : self::OLD_PROGRAMMES, self::mine($provider), 'the participant');
        self::assertSame($asksForTheParticipant ? 1 : 0, $inner->identityCalls);
        self::assertSame($asksForTheList ? self::PROGRAMMES : self::OLD_PROGRAMMES, self::rows($provider->getPrograms()), 'the list');
        self::assertSame($asksForTheList ? 1 : 0, $inner->windowCalls, 'one fetch of the list');
    }

    /**
     * Two requests: A reads the participant with nothing cached, and while kissj's answer
     * from before the change is on its way, B's register lands and forgets the entry. A
     * shows what it was told but stores nothing, or the old list would stand for the TTL
     * after the write and the redirect.
     */
    public function testAReadOverlappingAWriteDoesNotStoreItsOlderAnswer(): void
    {
        $key = CachingProgramProvider::sessionKey(self::TOKEN);
        $kissjAfter = new FakeProgramProvider(self::SECTIONS, self::PROGRAMMES, mine: self::PROGRAMMES);
        // B finds A holding the entry's lock, and goes ahead once its short wait runs out
        $writer = $this->provider($kissjAfter, lockWait: 0.1);
        $kissjBefore = new FakeProgramProvider(self::SECTIONS, self::PROGRAMMES, mine: self::OLD_PROGRAMMES);
        $kissjBefore->duringIdentity = static function () use ($writer): void {
            $writer->register(self::TOKEN, 5);
        };

        self::assertSame(self::OLD_PROGRAMMES, self::mine($this->provider($kissjBefore)), 'A shows what kissj told it');
        self::assertSame([[self::TOKEN, 5]], $kissjAfter->writes['register']);
        self::assertNull($this->cache()->get($key), 'A stored an answer from before the write');

        // the next request asks kissj, and gets the present
        self::assertSame(self::PROGRAMMES, self::mine($this->provider($kissjAfter)));
        self::assertNotNull($this->cache()->get($key), 'a read with no write in between stores as before');
    }

    /** A revoke ends the session whatever kissj answers: the entry and the memo go either way. */
    public function testARevokeForgetsTheEntryEvenWhenItFails(): void
    {
        foreach ([null, self::down(), new SessionExpiredException()] as $failure) {
            $this->tearDown();
            $label = $failure === null ? 'success' : $failure::class;
            $key = CachingProgramProvider::sessionKey(self::TOKEN);
            $this->seed($key, self::sessionEntry(self::OLD_PROGRAMMES), 10);
            $inner = new FakeProgramProvider(self::SECTIONS, self::PROGRAMMES, mine: self::PROGRAMMES);
            $inner->revokeFailure = $failure;
            $provider = $this->provider($inner);
            self::mine($provider);

            try {
                $provider->revokeSession(self::TOKEN);
                self::assertNull($failure, $label . ': the failure was swallowed');
            } catch (\Throwable $e) {
                self::assertSame($failure, $e, $label);
            }

            self::assertNull($this->cache()->get($key), $label . ': the entry is gone');
            self::assertSame(self::PROGRAMMES, self::mine($provider), $label . ': the memo is gone too');
        }
    }

    /** A write that finds the session gone drops its entry, as the read does. */
    public function testAWriteOnAnExpiredSessionDeletesTheEntry(): void
    {
        $key = CachingProgramProvider::sessionKey(self::TOKEN);
        $this->seed($key, self::sessionEntry(self::OLD_PROGRAMMES), 10);
        $inner = new FakeProgramProvider(self::SECTIONS, self::PROGRAMMES);
        $inner->writeFailure = new SessionExpiredException();

        try {
            $this->provider($inner)->register(self::TOKEN, 5);
            self::fail('the expiry was swallowed');
        } catch (SessionExpiredException $e) {
            self::assertSame($inner->writeFailure, $e);
        }
        self::assertNull($this->cache()->get($key));
    }

    public function testFreshnessCarriesTheOldestFetchAndStaleAfterAMixedRequest(): void
    {
        $this->seed(CachingProgramProvider::LIST_KEY, self::listEntry(self::PROGRAMMES), 100);
        $this->seed(CachingProgramProvider::sessionKey(self::TOKEN), self::sessionEntry(self::OLD_PROGRAMMES), 400);
        $inner = new FakeProgramProvider(self::SECTIONS, self::PROGRAMMES);
        $inner->identityFailure = self::down();
        $freshness = new Freshness(new FixedClock($this->now));
        $provider = $this->provider($inner, $freshness);

        $provider->getPrograms();
        self::assertSame(['fetchedAt' => '2026-10-04T11:58:20+02:00', 'stale' => false], get_object_vars($freshness->forView()), 'a fresh hit alone');

        self::mine($provider);
        self::assertSame(['fetchedAt' => '2026-10-04T11:53:20+02:00', 'stale' => true], get_object_vars($freshness->forView()), 'the oldest, and stale');
    }

    public function testTtlZeroRefetchesYetServesStaleOnError(): void
    {
        $this->seed(CachingProgramProvider::LIST_KEY, self::listEntry(self::OLD_PROGRAMMES), 0);
        $inner = new FakeProgramProvider(self::SECTIONS, self::PROGRAMMES);

        // written this very second, and still asked again
        self::assertSame(self::PROGRAMMES, self::rows($this->provider($inner, ttl: 0)->getPrograms()));
        self::assertSame(2, $inner->listCalls);

        $inner->failure = self::down();
        self::assertSame(self::PROGRAMMES, self::rows($this->provider($inner, ttl: 0)->getPrograms()), 'the entry written above covers the outage');
        self::assertCount(1, $this->reported);
    }

    /** Review Focus 1: an outage costs one timeout per request, not one per getter. */
    public function testAFailureIsTriedOncePerRequestNotOncePerGetter(): void
    {
        $this->seed(CachingProgramProvider::LIST_KEY, self::listEntry(self::OLD_PROGRAMMES), 301);
        $inner = new FakeProgramProvider(self::SECTIONS, self::PROGRAMMES);
        $inner->failure = self::down();
        $freshness = new Freshness(new FixedClock($this->now));
        $provider = $this->provider($inner, $freshness);

        $provider->getPrograms();
        $provider->getSections();
        self::assertSame(1, $inner->listCalls, 'getSections() threw once; getPrograms() was never asked again');

        // the next request tries again once the breaker has closed: recovery is noticed on
        // the first request after it
        $this->setNow($this->now->modify(sprintf('+%d seconds', CachingProgramProvider::BREAKER_SECONDS + 1)));
        $freshness->reset($this->now);
        $provider->getPrograms();
        self::assertSame(2, $inner->listCalls);
    }

    /** Final review I1: ProgramsModule's order, both entries expired — one timeout per request, not per entry. */
    public function testAnOutageCostsOneInnerCallPerRequestAcrossEntries(): void
    {
        $this->seed(CachingProgramProvider::sessionKey(self::TOKEN), self::sessionEntry(self::OLD_PROGRAMMES), 400);
        $this->seed(CachingProgramProvider::LIST_KEY, self::listEntry(self::OLD_PROGRAMMES), 400);
        $inner = new FakeProgramProvider(self::SECTIONS, self::PROGRAMMES);
        $inner->failure = $inner->identityFailure = self::down();
        $freshness = new Freshness(new FixedClock($this->now));
        $provider = $this->provider($inner, $freshness);

        self::assertSame(self::OLD_PROGRAMMES, self::mine($provider));
        self::assertSame(self::OLD_PROGRAMMES, self::rows($provider->getPrograms()));
        self::assertSame(self::SECTIONS, self::sectionRows($provider->getSections()));

        self::assertSame(1, $inner->identityCalls + $inner->listCalls);
        self::assertSame([$inner->failure], $this->reported, 'the one failure, reported once');
        self::assertTrue($freshness->isStale());
    }

    /** Final review I1: a missing entry rethrows the request's failure; the expired one is served without a second try. */
    public function testAMissingEntryRethrowsAndTheNextExpiredOneIsServedWithoutAnotherCall(): void
    {
        $this->seed(CachingProgramProvider::LIST_KEY, self::listEntry(self::OLD_PROGRAMMES), 400);
        $inner = new FakeProgramProvider(self::SECTIONS, self::PROGRAMMES);
        $inner->failure = $inner->identityFailure = self::down();
        $freshness = new Freshness(new FixedClock($this->now));
        $provider = $this->provider($inner, $freshness);

        $thrown = null;
        try {
            self::mine($provider);
        } catch (ProgramUnavailableException $e) {
            $thrown = $e;
        }
        self::assertSame($inner->identityFailure, $thrown);

        self::assertSame(self::OLD_PROGRAMMES, self::rows($provider->getPrograms()));
        self::assertSame(self::SECTIONS, self::sectionRows($provider->getSections()));
        self::assertSame(1, $inner->identityCalls);
        self::assertSame(0, $inner->listCalls);
        self::assertTrue($freshness->isStale());
        self::assertSame([$inner->failure], $this->reported, 'served stale because of it, so Sentry hears of it once');
    }

    /** Final review I1: the failure is remembered for one request only. */
    public function testTheNextRequestTriesAgainAfterAFailure(): void
    {
        $this->seed(CachingProgramProvider::sessionKey(self::TOKEN), self::sessionEntry(self::OLD_PROGRAMMES), 400);
        $this->seed(CachingProgramProvider::LIST_KEY, self::listEntry(self::OLD_PROGRAMMES), 400);
        $inner = new FakeProgramProvider(self::SECTIONS, self::PROGRAMMES, mine: self::PROGRAMMES);
        $inner->identityFailure = self::down();
        $freshness = new Freshness(new FixedClock($this->now));
        $provider = $this->provider($inner, $freshness);

        self::mine($provider);
        $provider->getPrograms();
        self::assertSame(0, $inner->listCalls);

        // past the breaker: within it the expired entry would be served without asking
        $this->setNow($this->now->modify(sprintf('+%d seconds', CachingProgramProvider::BREAKER_SECONDS + 1)));
        $freshness->reset($this->now);
        self::assertSame(self::PROGRAMMES, self::rows($provider->getPrograms()));
        self::assertSame(2, $inner->listCalls, 'kissj is asked again on the next request');
        self::assertFalse($freshness->isStale());
    }

    /** Final review I1: an expired session is an answer, so the list is still asked. */
    public function testAnExpiredSessionDoesNotStopTheListFromBeingAsked(): void
    {
        $this->seed(CachingProgramProvider::sessionKey(self::TOKEN), self::sessionEntry(self::OLD_PROGRAMMES), 400);
        $this->seed(CachingProgramProvider::LIST_KEY, self::listEntry(self::OLD_PROGRAMMES), 400);
        $inner = new FakeProgramProvider(self::SECTIONS, self::PROGRAMMES);
        $inner->identityFailure = new SessionExpiredException();
        $provider = $this->provider($inner);

        $thrown = null;
        try {
            self::mine($provider);
        } catch (SessionExpiredException $e) {
            $thrown = $e;
        }
        self::assertSame($inner->identityFailure, $thrown);

        self::assertSame(self::PROGRAMMES, self::rows($provider->getPrograms()));
        self::assertSame(2, $inner->listCalls);
        self::assertSame([], $this->reported);
    }

    /** Review Focus 2: an older build's file, or a hand edit, is a miss — never a half-array for the module. */
    public function testAnEntryOfTheWrongShapeIsTreatedAsMissing(): void
    {
        $this->seed(CachingProgramProvider::LIST_KEY, ['programmes' => self::OLD_PROGRAMMES], 10);
        $this->seed(CachingProgramProvider::sessionKey(self::TOKEN), ['id' => '1', 'nickname' => null, 'programmes' => []], 10);
        $inner = new FakeProgramProvider(self::SECTIONS, self::PROGRAMMES, mine: self::PROGRAMMES);
        $provider = $this->provider($inner);

        self::assertSame(self::SECTIONS, self::sectionRows($provider->getSections()));
        self::assertSame(self::PROGRAMMES, self::mine($provider));
        self::assertSame(2, $inner->listCalls);
        self::assertSame(1, $inner->identityCalls);

        // and a wrong-shaped stale entry is no fallback either
        $this->seed(CachingProgramProvider::LIST_KEY, ['sections' => 'x', 'programmes' => []], 400);
        $inner->failure = self::down();
        $this->expectException(ProgramUnavailableException::class);
        $this->provider($inner)->getPrograms();
    }

    /**
     * Every stored section is keyed by its id. One stored under a name could never be looked up
     * by a programme's sectionId, so it is left out; the rest of the entry is served as it is.
     */
    public function testASectionStoredUnderANameIsLeftOut(): void
    {
        $this->seed(CachingProgramProvider::LIST_KEY, ['sections' => self::SECTIONS + ['putovani' => self::SECTIONS[10]]] + self::listEntry(self::OLD_PROGRAMMES), 10);
        $inner = new FakeProgramProvider(self::SECTIONS, self::PROGRAMMES);
        $provider = $this->provider($inner);

        self::assertSame(self::SECTIONS, self::sectionRows($provider->getSections()));
        self::assertSame(self::OLD_PROGRAMMES, self::rows($provider->getPrograms()));
        self::assertSame(0, $inner->listCalls);
    }

    /** A stored row that gives no Programme (no integer id) makes the whole entry the wrong shape: a miss. */
    public function testAnEntryWithARowThatIsNoProgrammeIsTreatedAsMissing(): void
    {
        foreach ([
            'list' => [CachingProgramProvider::LIST_KEY, self::listEntry([...self::OLD_PROGRAMMES, ['id' => '6', 'name' => 'x']])],
            'session' => [CachingProgramProvider::sessionKey(self::TOKEN), self::sessionEntry([...self::OLD_PROGRAMMES, 'x'])],
        ] as $label => [$key, $entry]) {
            $this->tearDown();
            $this->seed($key, $entry, 10);
            $inner = new FakeProgramProvider(self::SECTIONS, self::PROGRAMMES, mine: self::PROGRAMMES);
            $provider = $this->provider($inner);

            self::assertSame(self::PROGRAMMES, $label === 'list' ? self::rows($provider->getPrograms()) : self::mine($provider), $label);
            self::assertSame(1, $label === 'list' ? $inner->windowCalls : $inner->identityCalls, $label);
        }
    }

    /**
     * Entries written by the release before the Programme objects read as they did, row for
     * row, once their sections carry `required`; without it a list entry
     * is a miss (testAListEntryWithoutTheRequiredFlagIsReadAgain).
     */
    public function testEntriesOfThePreviousReleaseAreRead(): void
    {
        $list = json_decode('{"sections":{"10":{"id":10,"title":"Putování","description":null,"required":true},"1":{"id":1,"title":"Hlavní program","description":null,"required":false}},"programmes":[{"id":5,"name":"Včerejší vycházka","section":{"id":10},"start":{"date":"2027-06-03 08:00:00"},"end":{"date":"2027-06-03 12:00:00"},"lector":null,"location":"Sraz u brány","perex":null,"tools":null,"preregistered":false}],"registration":{"start":"2027-03-15T18:00:00+01:00","end":"2027-05-19T00:00:00+02:00"}}', true);
        $session = json_decode('{"id":1,"nickname":"Jana","programmes":[{"id":5,"name":"Včerejší vycházka","section":{"id":10},"start":{"date":"2027-06-03 08:00:00"},"end":{"date":"2027-06-03 12:00:00"},"lector":null,"location":"Sraz u brány","perex":null,"tools":null,"preregistered":false}]}', true);
        $this->seed(CachingProgramProvider::LIST_KEY, $list, 10);
        $this->seed(CachingProgramProvider::sessionKey(self::TOKEN), $session, 10);
        $inner = new FakeProgramProvider(self::SECTIONS, self::PROGRAMMES, mine: self::PROGRAMMES);
        $provider = $this->provider($inner);

        self::assertSame($list['programmes'], self::rows($provider->getPrograms()));
        self::assertSame($list['sections'], self::sectionRows($provider->getSections()));
        self::assertSame([10, 1], array_keys($provider->getSections()));
        self::assertSame(0, $inner->listCalls);
        // the session entry of a release before contract 4.2 has no `subcamp` key: a miss,
        // so the participant is read again rather than taken to have no subcamp
        self::assertSame(self::PROGRAMMES, self::mine($provider));
        self::assertSame(1, $inner->identityCalls);
    }

    /** A list entry written before contract 5.0 keeps `subTitle`, which no longer exists: the section has no description. */
    public function testASectionRowOfTheOldShapeLoadsWithoutADescription(): void
    {
        self::assertEquals(
            new Section(1, 'Vapro', null),
            Section::fromArray(['id' => 1, 'title' => 'Vapro', 'subTitle' => '1. blok']),
        );
    }

    /** Fifteen seconds of its own, whether PROGRAM_CACHE_TTL is longer, shorter or 0. */
    public function testOccupancyIsCachedForFifteenSeconds(): void
    {
        $start = $this->now;
        foreach ([300, 5, 0] as $ttl) {
            $this->tearDown();
            $this->setNow($start);
            $inner = new FakeProgramProvider();
            $inner->occupancy = [10 => new Occupancy(30, 22), 7 => new Occupancy(2, 5)];

            // a provider each, as each request has its own: the entry answers, not the memo
            self::assertEquals($inner->occupancy, $this->provider($inner, ttl: $ttl)->getOccupancy());
            $this->setNow($start->modify('+15 seconds'));
            $again = $this->provider($inner, ttl: $ttl)->getOccupancy();
            self::assertEquals($inner->occupancy, $again);
            self::assertSame([10, 7], array_keys($again), 'in the source\'s order');
            self::assertSame(1, $inner->occupancyCalls, "ttl {$ttl}");

            $this->setNow($start->modify('+16 seconds'));
            $this->provider($inner, ttl: $ttl)->getOccupancy();
            self::assertSame(2, $inner->occupancyCalls, "ttl {$ttl}");
        }
    }

    /** Free places from a minute ago are worse than none: past its seconds the entry is no fallback. */
    public function testOccupancyIsNeverServedStale(): void
    {
        $this->seed(CachingProgramProvider::OCCUPANCY_KEY, [['id' => 10, 'capacity' => 30, 'enrolled' => 22]], 16);
        $inner = new FakeProgramProvider();
        $inner->occupancyFailure = self::down();
        $provider = $this->provider($inner);

        foreach (['the first read', 'the second read of the same request'] as $label) {
            try {
                $provider->getOccupancy();
                self::fail($label . ' was served an expired entry');
            } catch (ProgramUnavailableException $e) {
                self::assertSame($inner->occupancyFailure, $e, $label);
            }
        }
        self::assertSame(1, $inner->occupancyCalls, 'an outage costs one timeout per request');
        self::assertSame([], $this->reported);
    }

    /** The numbers are optional: while the breaker is open no request waits for a timeout to get them. */
    public function testOccupancyIsNotAskedForWhileTheBreakerIsOpen(): void
    {
        $this->seed(CachingProgramProvider::OCCUPANCY_KEY, [['id' => 10, 'capacity' => 30, 'enrolled' => 22]], 16);
        $this->seed(CachingProgramProvider::DOWN_KEY, null, 59);
        $inner = new FakeProgramProvider();
        try {
            $this->provider($inner)->getOccupancy();
            self::fail('an expired entry was served');
        } catch (ProgramUnavailableException) {
            self::assertSame(0, $inner->occupancyCalls);
        }

        // a fresh entry needs no kissj
        $this->seed(CachingProgramProvider::OCCUPANCY_KEY, [['id' => 10, 'capacity' => 30, 'enrolled' => 22]], 5);
        self::assertEquals([10 => new Occupancy(30, 22)], $this->provider($inner)->getOccupancy());
        self::assertSame(0, $inner->occupancyCalls);
    }

    /** Another request holds the lock: one with only an expired entry waits, then asks itself, and never shows the old numbers. */
    public function testALockedOccupancyIsWaitedForNotServedExpired(): void
    {
        $this->seed(CachingProgramProvider::OCCUPANCY_KEY, [['id' => 10, 'capacity' => 30, 'enrolled' => 22]], 16);
        $release = $this->cache()->tryLock(CachingProgramProvider::OCCUPANCY_KEY);
        self::assertNotNull($release);
        $inner = new FakeProgramProvider();
        $inner->occupancy = [10 => new Occupancy(30, 23)];
        try {
            self::assertEquals($inner->occupancy, $this->provider($inner, lockWait: 0.05)->getOccupancy());
        } finally {
            $release();
        }
    }

    public function testAnOccupancyEntryOfTheWrongShapeIsAMiss(): void
    {
        foreach ([['x'], [['id' => 10, 'capacity' => 30]], [['id' => '10', 'capacity' => 30, 'enrolled' => 1]], ['a' => []], 'x'] as $data) {
            $this->seed(CachingProgramProvider::OCCUPANCY_KEY, $data, 5);
            $inner = new FakeProgramProvider();
            self::assertSame([], $this->provider($inner)->getOccupancy());
            self::assertSame(1, $inner->occupancyCalls, (string) json_encode($data));
        }
    }

    /** @return iterable<string, array{\Closure(CachingProgramProvider): void}> */
    public static function writes(): iterable
    {
        yield 'register' => [static fn(CachingProgramProvider $p) => $p->register(self::TOKEN, 5)];
        yield 'unregister' => [static fn(CachingProgramProvider $p) => $p->unregister(self::TOKEN, 5)];
        yield 'swap' => [static fn(CachingProgramProvider $p) => $p->swap(self::TOKEN, 5, [6])];
    }

    /** @param \Closure(CachingProgramProvider): void $write */
    #[DataProvider('writes')]
    public function testAWriteOfThisDeviceForgetsTheOccupancy(\Closure $write): void
    {
        $inner = new FakeProgramProvider();
        $inner->occupancy = [5 => new Occupancy(30, 22)];
        $provider = $this->provider($inner);
        $provider->getOccupancy();

        $write($provider);

        self::assertNull($this->cache()->get(CachingProgramProvider::OCCUPANCY_KEY), 'the entry is gone');
        $inner->occupancy = [5 => new Occupancy(30, 23)];
        self::assertEquals($inner->occupancy, $provider->getOccupancy(), 'the memo is gone too');
        self::assertSame(2, $inner->occupancyCalls);
    }

    /** The occupancy is one entry for the whole event: a write never queues behind a reader's fetch of it. */
    public function testAWriteDoesNotWaitForTheOccupancysLock(): void
    {
        $this->seed(CachingProgramProvider::OCCUPANCY_KEY, [['id' => 5, 'capacity' => 30, 'enrolled' => 22]], 5);
        $held = $this->cache()->tryLock(CachingProgramProvider::OCCUPANCY_KEY);
        self::assertNotNull($held);
        try {
            $start = microtime(true);
            $this->provider(new FakeProgramProvider(), lockWait: 2.0)->register(self::TOKEN, 5);
            self::assertLessThan(1.0, microtime(true) - $start);
            self::assertNull($this->cache()->get(CachingProgramProvider::OCCUPANCY_KEY), 'forgotten all the same');
        } finally {
            $held();
        }
    }

    /** Numbers from just before a write are a moment's reading like any: kept, or every write would cost the event a fetch more. */
    public function testAnOccupancyFetchOvertakenByAWriteIsStored(): void
    {
        $writer = $this->provider(new FakeProgramProvider(), lockWait: 0.1);
        $inner = new FakeProgramProvider();
        $inner->occupancy = [5 => new Occupancy(30, 22)];
        $inner->duringOccupancy = static fn() => $writer->register(self::TOKEN, 5);

        self::assertEquals($inner->occupancy, $this->provider($inner)->getOccupancy());
        self::assertEquals($inner->occupancy, $this->provider($inner)->getOccupancy());
        self::assertSame(1, $inner->occupancyCalls, 'the entry answers the next request');
    }

    /** @return iterable<string, array{\Closure(CachingProgramProvider): void, \Throwable, bool, bool}> the write, its failure, whether the occupancy and the session entry stay */
    public static function failedWrites(): iterable
    {
        foreach (self::writes() as $verb => [$write]) {
            if ($verb !== 'unregister') {
                yield $verb . ', full' => [$write, new RegistrationRefusedException('full'), false, true];
            }
            yield $verb . ', closed' => [$write, new RegistrationRefusedException('closed'), true, true];
            yield $verb . ', notRegistered' => [$write, new RegistrationRefusedException('notRegistered'), false, false];
            yield $verb . ', an outage' => [$write, self::down(), true, true];
        }
    }

    /** `full` disproves the numbers and nothing about the participant; an outage says nothing. */
    #[DataProvider('failedWrites')]
    public function testWhatAFailedWriteForgets(\Closure $write, \Throwable $failure, bool $occupancyStays, bool $sessionStays): void
    {
        $this->seed(CachingProgramProvider::OCCUPANCY_KEY, [['id' => 5, 'capacity' => 30, 'enrolled' => 22]], 5);
        $this->seed(CachingProgramProvider::sessionKey(self::TOKEN), self::sessionEntry([]), 5);
        $inner = new FakeProgramProvider();
        $inner->writeFailure = $failure;
        try {
            $write($this->provider($inner));
            self::fail('the failure was swallowed');
        } catch (\RuntimeException $e) {
            self::assertSame($failure, $e);
        }

        self::assertSame($occupancyStays, $this->cache()->get(CachingProgramProvider::OCCUPANCY_KEY) !== null, 'occupancy');
        self::assertSame($sessionStays, $this->cache()->get(CachingProgramProvider::sessionKey(self::TOKEN)) !== null, 'session');
    }

    /** @return iterable<string, array{\RuntimeException, bool}> what the occupancy read fails with, and whether all of kissj is down */
    public static function occupancyFailures(): iterable
    {
        yield 'nonsense' => [new ProgramDataException('kissj sent no list'), false];
        yield 'an HTTP error' => [KissjTransferException::on('the occupancy endpoint', 500, new \RuntimeException()), false];
        yield 'no answer' => [KissjTransferException::on('the occupancy endpoint', null, new \RuntimeException()), true];
    }

    /** The numbers are optional: their endpoint alone failing must not make the readers' pages stale. */
    #[DataProvider('occupancyFailures')]
    public function testOnlyAnUnreachableKissjOpensTheBreakerFromTheOccupancy(\RuntimeException $failure, bool $down): void
    {
        $this->seed(CachingProgramProvider::LIST_KEY, self::listEntry(self::OLD_PROGRAMMES), 400);
        $inner = new FakeProgramProvider(self::SECTIONS, self::PROGRAMMES);
        $inner->occupancyFailure = $failure;
        $provider = $this->provider($inner);
        try {
            $provider->getOccupancy();
            self::fail('the failure was swallowed');
        } catch (\RuntimeException $e) {
            self::assertSame($failure, $e);
        }

        self::assertSame($down, $this->cache()->get(CachingProgramProvider::DOWN_KEY) !== null, 'the breaker');
        $expected = $down ? self::OLD_PROGRAMMES : self::PROGRAMMES;
        self::assertSame($expected, self::rows($provider->getPrograms()), 'the same request');
        self::assertSame($expected, self::rows($this->provider($inner)->getPrograms()), 'the next one');
        self::assertSame($down ? 0 : 1, $inner->windowCalls);
    }

    /** One fetch serves everybody who waited for it. */
    public function testAReaderWaitingForTheOccupancyGetsTheHoldersEntry(): void
    {
        $this->seed(CachingProgramProvider::OCCUPANCY_KEY, [['id' => 5, 'capacity' => 30, 'enrolled' => 22]], 16);
        $cache = $this->contendedCache(fn() => $this->cache()->set(CachingProgramProvider::OCCUPANCY_KEY, [['id' => 5, 'capacity' => 30, 'enrolled' => 23]]));
        $inner = new FakeProgramProvider();

        self::assertEquals([5 => new Occupancy(30, 23)], $this->provider($inner, cache: $cache)->getOccupancy());
        self::assertSame(0, $inner->occupancyCalls);
    }

    /** Its holder's failure is everybody's too, or a broken endpoint would be asked once per waiter, one after another. */
    public function testAReaderWaitingForAFailedOccupancyFetchDoesNotAskAgain(): void
    {
        $holder = new FakeProgramProvider();
        $holder->occupancyFailure = new ProgramDataException('kissj sent no list');
        $cache = $this->contendedCache(function () use ($holder): void {
            try {
                $this->provider($holder)->getOccupancy();
                self::fail('the failure was swallowed');
            } catch (ProgramDataException) {
            }
        });
        $inner = new FakeProgramProvider(self::SECTIONS, self::PROGRAMMES);
        $provider = $this->provider($inner, cache: $cache);
        try {
            $provider->getOccupancy();
            self::fail('there was nothing to show');
        } catch (ProgramUnavailableException) {
            self::assertSame(0, $inner->occupancyCalls);
        }
        self::assertSame(self::PROGRAMMES, self::rows($provider->getPrograms()), 'the other reads are still asked for');
    }

    public function testSwapForgetsTheSessionEntryAsARegisterDoes(): void
    {
        $key = CachingProgramProvider::sessionKey(self::TOKEN);
        // a success, and the refusal that says the cached participant is not what kissj holds
        foreach ([null, new RegistrationRefusedException('notRegistered')] as $failure) {
            $this->tearDown();
            $this->seed($key, self::sessionEntry(self::OLD_PROGRAMMES), 10);
            $inner = new FakeProgramProvider(self::SECTIONS, self::PROGRAMMES, mine: self::PROGRAMMES);
            $inner->writeFailure = $failure;
            $provider = $this->provider($inner);
            self::assertSame(self::OLD_PROGRAMMES, self::mine($provider));

            try {
                $provider->swap(self::TOKEN, 5, [6, 7]);
                self::assertNull($failure, 'the refusal was swallowed');
            } catch (RegistrationRefusedException $e) {
                self::assertSame($failure, $e);
            }

            self::assertSame([[self::TOKEN, 5, [6, 7]]], $inner->swaps);
            self::assertNull($this->cache()->get($key), 'the entry is gone');
            self::assertSame(self::PROGRAMMES, self::mine($provider));
            self::assertSame(1, $inner->identityCalls);
        }
    }

    /**
     * With no backward compatibility: a list entry from a release before the flag is of the
     * wrong shape, fresh or stale, or no section would be required until it expired.
     */
    public function testAListEntryWithoutTheRequiredFlagIsReadAgain(): void
    {
        $sections = array_map(static fn(array $row): array => array_diff_key($row, ['required' => true]) + ['exclusive' => true], self::SECTIONS);
        $old = ['sections' => $sections] + self::listEntry(self::OLD_PROGRAMMES);
        $notBool = ['sections' => [1 => ['required' => 1] + self::SECTIONS[1]]] + self::listEntry(self::OLD_PROGRAMMES);
        foreach ([$old, $notBool] as $entry) {
            $this->tearDown();
            $this->seed(CachingProgramProvider::LIST_KEY, $entry, 10);
            $inner = new FakeProgramProvider(self::SECTIONS, self::PROGRAMMES);
            self::assertSame(self::SECTIONS, self::sectionRows($this->provider($inner)->getSections()));
            self::assertSame(1, $inner->windowCalls);
        }

        $this->seed(CachingProgramProvider::LIST_KEY, $old, 400);
        $inner->failure = self::down();
        $this->expectException(ProgramUnavailableException::class);
        $this->provider($inner)->getPrograms();
    }

    public function testPlacesAreCachedWithTheList(): void
    {
        $inner = new FakeProgramProvider(self::SECTIONS, self::PROGRAMMES, places: [7 => new Place(7, 'A', 50.1, 15.2)]);

        $places = $this->provider($inner)->getPlaces();
        self::assertSame([7], array_keys($places));
        self::assertSame(1, $inner->placesCalls);

        // a later request answers from the entry
        $again = $this->provider($inner)->getPlaces();
        self::assertEquals($places, $again);
        self::assertSame([1, 1], [$inner->placesCalls, $inner->windowCalls]);
        self::assertSame(
            [['id' => 7, 'name' => 'A', 'lat' => 50.1, 'lng' => 15.2]],
            $this->cache()->get(CachingProgramProvider::LIST_KEY)->data['places'],
        );
    }

    /** Plan call 3, Review Focus 1: an entry written before places were cached is read, with none. */
    public function testAListEntryWithoutPlacesIsStillUsable(): void
    {
        $this->seed(CachingProgramProvider::LIST_KEY, self::listEntry(self::OLD_PROGRAMMES), 10);
        $inner = new FakeProgramProvider(self::SECTIONS, self::PROGRAMMES);
        $inner->failure = self::down();
        $provider = $this->provider($inner);

        self::assertSame(self::OLD_PROGRAMMES, self::rows($provider->getPrograms()));
        self::assertSame([], $provider->getPlaces());
        self::assertSame([0, 0, 0], [$inner->listCalls, $inner->windowCalls, $inner->placesCalls]);
    }

    /** Review Focus 1: during an outage the old entry still shows the programme, without pins. */
    public function testAStaleEntryWithoutPlacesIsServedDuringAnOutage(): void
    {
        $this->seed(CachingProgramProvider::LIST_KEY, self::listEntry(self::OLD_PROGRAMMES), 400);
        $inner = new FakeProgramProvider(self::SECTIONS, self::PROGRAMMES);
        $inner->failure = self::down();
        $provider = $this->provider($inner);

        self::assertSame(self::OLD_PROGRAMMES, self::rows($provider->getPrograms()));
        self::assertSame([], $provider->getPlaces());
        self::assertCount(1, $this->reported);
    }

    /** places that are no list of rows make the entry the wrong shape: a miss, refetched. */
    public function testAListEntryWithUnusablePlacesIsTreatedAsMissing(): void
    {
        foreach (['a string' => 'x', 'an object' => ['7' => ['id' => 7]], 'a row that is no array' => ['x'], 'null' => null] as $label => $places) {
            $this->tearDown();
            $this->seed(CachingProgramProvider::LIST_KEY, self::listEntry(self::OLD_PROGRAMMES) + ['places' => $places], 10);
            $inner = new FakeProgramProvider(self::SECTIONS, self::PROGRAMMES);

            self::assertSame(self::PROGRAMMES, self::rows($this->provider($inner)->getPrograms()), $label);
            self::assertSame(1, $inner->windowCalls, $label);
        }
    }

    public function testSubcampNamesAreCachedWithTheList(): void
    {
        $inner = new FakeProgramProvider(self::SECTIONS, self::PROGRAMMES);
        $inner->subcampNames = ['orange' => 'Oranžový', '7' => 'Sedmý'];

        self::assertSame(['orange' => 'Oranžový', '7' => 'Sedmý'], $this->provider($inner)->getSubcampNames());
        // the next request: a fresh entry, served without asking
        self::assertSame(['orange' => 'Oranžový', '7' => 'Sedmý'], $this->provider($inner)->getSubcampNames());

        self::assertSame(2, $inner->listCalls, 'one inner fetch');
        // a list, so a code that looks like a number stays a string
        self::assertSame(
            [['code' => 'orange', 'name' => 'Oranžový'], ['code' => '7', 'name' => 'Sedmý']],
            $this->cache()->get(CachingProgramProvider::LIST_KEY)->data['subcamps'],
        );
    }

    /** Review Focus 4: an entry written before 4.3 has no `subcamps`; it stays usable and names none. */
    public function testAListEntryWithoutSubcampsIsStillUsable(): void
    {
        $this->seed(CachingProgramProvider::LIST_KEY, self::listEntry(self::OLD_PROGRAMMES), 10);
        $inner = new FakeProgramProvider(self::SECTIONS, self::PROGRAMMES);
        $inner->failure = self::down();
        $provider = $this->provider($inner);

        self::assertSame([], $provider->getSubcampNames());
        self::assertSame(self::OLD_PROGRAMMES, self::rows($provider->getPrograms()));
        self::assertSame(0, $inner->listCalls);
    }

    /** subcamps that are no list of `{code, name}` strings make the entry the wrong shape: a miss, refetched. */
    public function testAListEntryWithUnusableSubcampsIsTreatedAsMissing(): void
    {
        foreach ([
            'an object' => ['orange' => 'Oranžový'],
            'a row without a name' => [['code' => 'orange']],
            'a code that is a number' => [['code' => 7, 'name' => 'Sedmý']],
            'null' => null,
        ] as $label => $subcamps) {
            $this->tearDown();
            $this->seed(CachingProgramProvider::LIST_KEY, self::listEntry(self::OLD_PROGRAMMES) + ['subcamps' => $subcamps], 10);
            $inner = new FakeProgramProvider(self::SECTIONS, self::PROGRAMMES);
            $inner->subcampNames = ['green' => 'Zelený'];

            self::assertSame(['green' => 'Zelený'], $this->provider($inner)->getSubcampNames(), $label);
            self::assertSame(1, $inner->windowCalls, $label);
        }
    }

    /** Programme rows keep their targets in the entry; a row of the release before has none. */
    public function testProgrammeTargetsAreCached(): void
    {
        $targeted = [self::PROGRAMMES[0] + ['targetRoles' => ['tl'], 'targetSubcamps' => ['orange']]];
        $inner = new FakeProgramProvider(self::SECTIONS, $targeted);

        $this->provider($inner)->getPrograms();
        $programme = $this->provider($inner)->getPrograms()[0];

        self::assertSame(['tl'], $programme->targetRoles);
        self::assertSame(['orange'], $programme->targetSubcamps);
        self::assertSame(2, $inner->listCalls, 'the second read was the entry');
    }

    /** A list entry from before the window was cached, or one whose window is not two instants, is a miss. */
    public function testAListEntryWithoutAUsableWindowIsTreatedAsMissing(): void
    {
        foreach ([
            'no registration' => ['sections' => self::SECTIONS, 'programmes' => self::OLD_PROGRAMMES],
            'no end key' => ['registration' => ['start' => null]] + self::listEntry(self::OLD_PROGRAMMES),
            'not a datetime' => ['registration' => ['start' => 'soon', 'end' => null]] + self::listEntry(self::OLD_PROGRAMMES),
        ] as $label => $entry) {
            $this->tearDown();
            $this->seed(CachingProgramProvider::LIST_KEY, $entry, 10);
            $inner = new FakeProgramProvider(self::SECTIONS, self::PROGRAMMES);

            self::assertSame(self::PROGRAMMES, self::rows($this->provider($inner)->getPrograms()), $label);
            self::assertSame(1, $inner->windowCalls, $label);
        }
    }

    /** Review Focus 3: a cache that cannot be written costs the reader nothing. */
    public function testAnUnwritableCacheStillServesTheFreshAnswer(): void
    {
        $blocker = (string) tempnam(sys_get_temp_dir(), 'cache-blocker');
        try {
            $inner = new FakeProgramProvider(self::SECTIONS, self::PROGRAMMES);
            $provider = $this->provider($inner, cache: new FileCache($blocker . '/cache', $this->clock));

            self::assertSame(self::PROGRAMMES, self::rows($provider->getPrograms()));
            self::assertCount(1, $this->reported);
            self::assertInstanceOf(\RuntimeException::class, $this->reported[0]);
        } finally {
            unlink($blocker);
        }
    }

    public function testALoserServesTheExpiredEntryWithoutAskingKissj(): void
    {
        $this->seed(CachingProgramProvider::LIST_KEY, self::listEntry(self::OLD_PROGRAMMES), 400);
        $held = $this->cache()->tryLock(CachingProgramProvider::LIST_KEY);
        self::assertNotNull($held);
        $inner = new FakeProgramProvider(self::SECTIONS, self::PROGRAMMES);
        $freshness = new Freshness(new FixedClock($this->now));

        try {
            self::assertSame(self::OLD_PROGRAMMES, self::rows($this->provider($inner, $freshness)->getPrograms()));
            self::assertSame(0, $inner->listCalls, 'another request is fetching it right now');
            self::assertFalse($freshness->isStale(), 'being refreshed is not kissj failing');
        } finally {
            $held();
        }
    }

    public function testALoserWithNothingToShowWaitsThenAsksItself(): void
    {
        $held = $this->cache()->tryLock(CachingProgramProvider::LIST_KEY);
        self::assertNotNull($held);
        $inner = new FakeProgramProvider(self::SECTIONS, self::PROGRAMMES);

        try {
            $start = microtime(true);
            self::assertSame(self::PROGRAMMES, self::rows($this->provider($inner, lockWait: 0.2)->getPrograms()));
            self::assertGreaterThanOrEqual(0.2, microtime(true) - $start);
            // one inner call is getSections() + getPrograms()
            self::assertSame(2, $inner->listCalls);
        } finally {
            $held();
        }
    }

    public function testAFailureKeepsEveryRequestOffKissjForSixtySecondsWhileAnEntryExists(): void
    {
        $this->seed(CachingProgramProvider::LIST_KEY, self::listEntry(self::OLD_PROGRAMMES), 400);
        $inner = new FakeProgramProvider(self::SECTIONS, self::PROGRAMMES);
        $inner->failure = self::down();
        $freshness = new Freshness(new FixedClock($this->now));

        self::assertSame(self::OLD_PROGRAMMES, self::rows($this->provider($inner, $freshness)->getPrograms()));
        self::assertSame(1, $inner->listCalls);
        self::assertTrue($freshness->isStale());

        $start = $this->now;
        $this->setNow($start->modify('+30 seconds'));
        $freshness->reset($this->now);
        $healthy = new FakeProgramProvider(self::SECTIONS, self::PROGRAMMES);
        self::assertSame(self::OLD_PROGRAMMES, self::rows($this->provider($healthy, $freshness)->getPrograms()));
        self::assertSame(0, $healthy->listCalls, 'the breaker is open');
        self::assertTrue($freshness->isStale());

        $this->setNow($start->modify('+61 seconds'));
        $freshness->reset($this->now);
        $healthy = new FakeProgramProvider(self::SECTIONS, self::PROGRAMMES);
        self::assertSame(self::PROGRAMMES, self::rows($this->provider($healthy, $freshness)->getPrograms()));
        self::assertSame(2, $healthy->listCalls, 'one inner fetch: getSections() + getPrograms()');
        self::assertSame(self::PROGRAMMES, $this->cache()->get(CachingProgramProvider::LIST_KEY)->data['programmes']);
        self::assertFalse($freshness->isStale());
    }

    public function testTheBreakerNeverHoldsBackAMissingEntry(): void
    {
        $this->seed(CachingProgramProvider::LIST_KEY, self::listEntry(self::OLD_PROGRAMMES), 400);
        $inner = new FakeProgramProvider(self::SECTIONS, self::PROGRAMMES);
        $inner->failure = self::down();
        $this->provider($inner)->getPrograms();
        self::assertNotNull($this->cache()->get(CachingProgramProvider::DOWN_KEY), 'the breaker is open');

        $freshness = new Freshness(new FixedClock($this->now));
        $healthy = new FakeProgramProvider(self::SECTIONS, self::PROGRAMMES, mine: self::PROGRAMMES);
        self::assertSame(self::PROGRAMMES, self::mine($this->provider($healthy, $freshness)));
        self::assertSame(1, $healthy->identityCalls);
    }

    public function testASuccessClosesTheBreaker(): void
    {
        $this->seed(CachingProgramProvider::LIST_KEY, self::listEntry(self::OLD_PROGRAMMES), 400);
        $inner = new FakeProgramProvider(self::SECTIONS, self::PROGRAMMES);
        $inner->failure = self::down();
        $this->provider($inner)->getPrograms();
        self::assertNotNull($this->cache()->get(CachingProgramProvider::DOWN_KEY));

        $this->setNow($this->now->modify('+61 seconds'));
        $this->provider(new FakeProgramProvider(self::SECTIONS, self::PROGRAMMES))->getPrograms();

        self::assertNull($this->cache()->get(CachingProgramProvider::DOWN_KEY));
        self::assertNotNull($this->cache()->get(CachingProgramProvider::REPORTED_KEY), 'a success forgets the outage, not the report');
    }

    public function testAHiddenFailureIsReportedAtMostOncePerFiveMinutes(): void
    {
        $start = $this->now;
        $this->seed(CachingProgramProvider::LIST_KEY, self::listEntry(self::OLD_PROGRAMMES), 400);
        foreach ([0, 61, 122] as $offset) {
            $this->setNow($start->modify(sprintf('+%d seconds', $offset)));
            $inner = new FakeProgramProvider(self::SECTIONS, self::PROGRAMMES);
            $inner->failure = self::down();
            self::assertSame(self::OLD_PROGRAMMES, self::rows($this->provider($inner)->getPrograms()));
            self::assertSame(1, $inner->listCalls, sprintf('asked at +%d s', $offset));
        }
        self::assertCount(1, $this->reported);

        $this->setNow($start->modify('+305 seconds'));
        $inner = new FakeProgramProvider(self::SECTIONS, self::PROGRAMMES);
        $inner->failure = self::down();
        $this->provider($inner)->getPrograms();
        self::assertCount(2, $this->reported);
    }

    /** A flapping kissj: a success in between does not reset the five minutes. */
    public function testASuccessInBetweenDoesNotReopenReporting(): void
    {
        $start = $this->now;
        $this->seed(CachingProgramProvider::LIST_KEY, self::listEntry(self::OLD_PROGRAMMES), 400);
        $failing = new FakeProgramProvider(self::SECTIONS, self::PROGRAMMES);
        $failing->failure = self::down();
        $this->provider($failing)->getPrograms();

        $this->setNow($start->modify('+61 seconds'));
        $this->provider(new FakeProgramProvider(self::SECTIONS, self::PROGRAMMES))->getPrograms();

        // within five minutes of the first report: the entry is old again and kissj fails again
        $this->setNow($start->modify('+200 seconds'));
        $this->seed(CachingProgramProvider::LIST_KEY, self::listEntry(self::OLD_PROGRAMMES), 400);
        $failing = new FakeProgramProvider(self::SECTIONS, self::PROGRAMMES);
        $failing->failure = self::down();
        $this->provider($failing)->getPrograms();
        self::assertSame(1, $failing->listCalls);

        self::assertCount(1, $this->reported);
    }

    /** Review T6-M1: during an outage a `locked` read is an old copy like any other. */
    public function testALockedReadIsStaleWhileKissjIsMarkedDown(): void
    {
        $this->seed(CachingProgramProvider::LIST_KEY, self::listEntry(self::OLD_PROGRAMMES), 400);
        // a failure long enough ago that the breaker has closed, and nothing has succeeded since
        $this->seed(CachingProgramProvider::DOWN_KEY, null, 3600);
        $held = $this->cache()->tryLock(CachingProgramProvider::LIST_KEY);
        self::assertNotNull($held);
        $inner = new FakeProgramProvider(self::SECTIONS, self::PROGRAMMES);
        $freshness = new Freshness(new FixedClock($this->now));

        try {
            self::assertSame(self::OLD_PROGRAMMES, self::rows($this->provider($inner, $freshness)->getPrograms()));
            self::assertSame(0, $inner->listCalls);
            self::assertTrue($freshness->isStale(), 'the probe holding the lock may well fail too');
        } finally {
            $held();
        }
    }

    /** A FileCache whose lock is held on the first try and, while this request waits, $during runs. */
    private function contendedCache(\Closure $during): FileCache
    {
        $tries = 0;

        return new FileCache($this->dir, $this->clock, static function ($handle, int $operation, &$wouldBlock = null) use (&$tries, $during): bool {
            if ($tries++ === 0) {
                $wouldBlock = 1;

                return false;
            }
            $during();

            return flock($handle, $operation, $wouldBlock);
        });
    }

    /** Review T6-M2: the holder failed while this request waited, so this one does not pay a timeout too. */
    public function testAWaiterWhoseHolderFailedDoesNotAskKissjAgain(): void
    {
        $cache = $this->contendedCache(fn() => $this->cache()->set(CachingProgramProvider::DOWN_KEY, null));
        $inner = new FakeProgramProvider(self::SECTIONS, self::PROGRAMMES);
        $provider = $this->provider($inner, cache: $cache);

        try {
            $provider->getPrograms();
            self::fail('there is nothing to show and the holder failed');
        } catch (\App\Program\ProgramUnavailableException $e) {
            self::assertStringNotContainsString('KORBO', $e->getMessage());
        }
        self::assertSame(0, $inner->listCalls);
        self::assertSame([], $this->reported, 'a rethrown failure is the module\'s notice');
    }

    public function testAWaiterAsksItselfWhenTheFailureWasBeforeItsWait(): void
    {
        $this->seed(CachingProgramProvider::DOWN_KEY, null, 30);
        $cache = $this->contendedCache(static function (): void {});
        $inner = new FakeProgramProvider(self::SECTIONS, self::PROGRAMMES);

        self::assertSame(self::PROGRAMMES, self::rows($this->provider($inner, cache: $cache)->getPrograms()));
        self::assertSame(2, $inner->listCalls, 'one inner fetch: getSections() + getPrograms()');
    }
}

/** The inner provider, counting what reaches it. */
final class FakeProgramProvider implements ProgramProviderInterface
{
    /** getSections() and getPrograms() calls together */
    public int $listCalls = 0;

    public int $windowCalls = 0;

    public int $placesCalls = 0;

    public int $identityCalls = 0;

    public int $participantIdCalls = 0;

    public int $rolesCalls = 0;

    public int $occupancyCalls = 0;

    /** @var array<int, Occupancy> what getOccupancy() answers */
    public array $occupancy = [];

    /** thrown by getOccupancy() */
    public ?\Throwable $occupancyFailure = null;

    /** run by getOccupancy() after it has its answer: what another request does meanwhile */
    public ?\Closure $duringOccupancy = null;

    /** @var list<array{string, int, list<int>}> swap()'s calls */
    public array $swaps = [];

    /** @var list<RoleGroup> what getRoles() answers */
    public array $roles = [];

    /** the role getParticipant() answers with */
    public ?string $role = null;

    /** the subcamp getParticipant() answers with */
    public ?string $subcamp = null;

    /** the registration getParticipant() answers with; null: an empty one */
    public ?Registration $registration = null;

    public int $pendingDealsCalls = 0;

    public int $enrolmentsCalls = 0;

    /** thrown by getPendingDeals() and getEnrolments() */
    public ?\Throwable $reminderFailure = null;

    /** @var array<string, string> what getSubcampNames() answers */
    public array $subcampNames = [];

    public int $subcampGroupsCalls = 0;

    /** @var list<SubcampGroup> what getSubcampGroups() answers */
    public array $subcampGroups = [];

    /** thrown by getSubcampGroups() */
    public ?\Throwable $subcampGroupsFailure = null;

    public int $startCalls = 0;

    public int $pollCalls = 0;

    public int $exchangeCalls = 0;

    /** thrown by exchangeLogin() */
    public ?\Throwable $exchangeFailure = null;

    public int $revokeCalls = 0;

    /** @var array{register: list<array{string, int}>, unregister: list<array{string, int}>} */
    public array $writes = ['register' => [], 'unregister' => []];

    /** thrown by getSections(), getPrograms(), getPlaces() and getRegistrationWindow() */
    public ?\Throwable $failure = null;

    /** thrown by getParticipant() */
    public ?\Throwable $identityFailure = null;

    /** thrown by getRoles() */
    public ?\Throwable $rolesFailure = null;

    /** thrown by register(), unregister() and swap() */
    public ?\Throwable $writeFailure = null;

    /** thrown by revokeSession() */
    public ?\Throwable $revokeFailure = null;

    /** run by getParticipant() after it has its answer: what another request does meanwhile */
    public ?\Closure $duringIdentity = null;

    /**
     * @param array<int, array> $sections section rows, keyed by id
     * @param list<array> $programmes programme rows, as the decorator stores them
     * @param list<array> $mine the participant's programme rows
     * @param array<int, Place> $places keyed by id
     */
    public function __construct(
        private readonly array $sections = [],
        private readonly array $programmes = [],
        private readonly array $mine = [],
        private readonly array $places = [],
    ) {}

    public function getPrograms(): array
    {
        $this->listCalls++;
        if ($this->failure !== null) {
            throw $this->failure;
        }

        return array_values(array_filter(array_map(Programme::fromArray(...), $this->programmes)));
    }

    public function getSections(): array
    {
        $this->listCalls++;
        if ($this->failure !== null) {
            throw $this->failure;
        }

        return array_map(Section::fromArray(...), $this->sections);
    }

    public function getPlaces(): array
    {
        $this->placesCalls++;
        if ($this->failure !== null) {
            throw $this->failure;
        }

        return $this->places;
    }

    public function getRegistrationWindow(): RegistrationWindow
    {
        $this->windowCalls++;
        if ($this->failure !== null) {
            throw $this->failure;
        }

        return new RegistrationWindow(
            new \DateTimeImmutable('2027-03-15T18:00:00+01:00'),
            new \DateTimeImmutable('2027-05-19T00:00:00+02:00'),
        );
    }

    public function getParticipant(string $sessionToken): Participant
    {
        $this->identityCalls++;
        if ($this->identityFailure !== null) {
            throw $this->identityFailure;
        }
        $answer = new Participant(1, 'Jana', array_values(array_filter(array_map(Programme::fromArray(...), $this->mine))), $this->role, $this->subcamp, $this->registration ?? new Registration('open', null, null, null, []));
        if ($this->duringIdentity !== null) {
            ($this->duringIdentity)();
        }

        return $answer;
    }

    public function getParticipantIdsForProgramme(int $programmeId): array
    {
        $this->participantIdCalls++;

        return [1];
    }

    public function getRoles(): array
    {
        $this->rolesCalls++;
        if ($this->rolesFailure !== null) {
            throw $this->rolesFailure;
        }

        return $this->roles;
    }

    public function getSubcampNames(): array
    {
        if ($this->failure !== null) {
            throw $this->failure;
        }

        return $this->subcampNames;
    }

    public function getSubcampGroups(): array
    {
        $this->subcampGroupsCalls++;
        if ($this->subcampGroupsFailure !== null) {
            throw $this->subcampGroupsFailure;
        }

        return $this->subcampGroups;
    }

    public function getPendingDeals(): array
    {
        $this->pendingDealsCalls++;
        if ($this->reminderFailure !== null) {
            throw $this->reminderFailure;
        }

        return [new DealGroup('sfh', 'Bezpečný skauting', [1])];
    }

    public function getEnrolments(): array
    {
        $this->enrolmentsCalls++;
        if ($this->reminderFailure !== null) {
            throw $this->reminderFailure;
        }

        return [new ParticipantEnrolment(1, 'ist', null, [5])];
    }

    public function getOccupancy(): array
    {
        $this->occupancyCalls++;
        if ($this->occupancyFailure !== null) {
            throw $this->occupancyFailure;
        }
        if ($this->duringOccupancy !== null) {
            ($this->duringOccupancy)();
        }

        return $this->occupancy;
    }

    public function startPairing(string $deviceId): Pairing
    {
        $this->startCalls++;

        return new Pairing('0123456789abcdef0123456789abcdef', '483291', 'https://kissj.example/pairing', new \DateTimeImmutable('+1 hour'), 5);
    }

    public function pollPairing(string $deviceCode): PairingPoll
    {
        $this->pollCalls++;

        return new PairingPoll(PairingStatus::Approved, 'stub-1-' . bin2hex(random_bytes(8)), new \DateTimeImmutable('+6 months'));
    }

    public function exchangeLogin(#[\SensitiveParameter] string $loginToken): PairingPoll
    {
        $this->exchangeCalls++;
        if ($this->exchangeFailure !== null) {
            throw $this->exchangeFailure;
        }

        return new PairingPoll(PairingStatus::Approved, 'stub-1-' . bin2hex(random_bytes(8)), new \DateTimeImmutable('+6 months'));
    }

    public function register(string $sessionToken, int $programmeId): void
    {
        $this->writes['register'][] = [$sessionToken, $programmeId];
        if ($this->writeFailure !== null) {
            throw $this->writeFailure;
        }
    }

    public function unregister(string $sessionToken, int $programmeId): void
    {
        $this->writes['unregister'][] = [$sessionToken, $programmeId];
        if ($this->writeFailure !== null) {
            throw $this->writeFailure;
        }
    }

    public function swap(string $sessionToken, int $programmeId, array $withdrawFrom): void
    {
        $this->swaps[] = [$sessionToken, $programmeId, $withdrawFrom];
        if ($this->writeFailure !== null) {
            throw $this->writeFailure;
        }
    }

    public function revokeSession(string $sessionToken): void
    {
        $this->revokeCalls++;
        if ($this->revokeFailure !== null) {
            throw $this->revokeFailure;
        }
    }
}
