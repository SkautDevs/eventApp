<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Push\MessageRepository;
use App\Storage\Database;
use App\Storage\Migrator;
use PHPUnit\Framework\TestCase;

final class MessageRepositoryTest extends TestCase
{
    private function repo(): MessageRepository
    {
        $pdo = Database::open(':memory:');
        (new Migrator())->migrate($pdo);

        return new MessageRepository($pdo);
    }

    private function at(string $time): \DateTimeImmutable
    {
        return new \DateTimeImmutable($time, new \DateTimeZone('Europe/Prague'));
    }

    public function testAMessageIsStoredWithEveryField(): void
    {
        $repo = $this->repo();
        $id = $repo->add(event: 'korbo26', programmeId: 42, role: null, subcamp: null, pending: null, targetLabel: 'Vodní hrátky', title: 'Změna', body: "Řádek 1\nŘádek 2", signature: 'Lung', sent: 3, removed: 1, unreached: 5, at: $this->at('2026-10-02 14:05:00'));

        self::assertSame([[
            'id' => $id, 'event' => 'korbo26', 'sentAt' => '2026-10-02 14:05:00', 'programmeId' => 42, 'role' => null, 'subcamp' => null,
            'pending' => null,
            'targetLabel' => 'Vodní hrátky', 'title' => 'Změna', 'body' => "Řádek 1\nŘádek 2", 'signature' => 'Lung',
            'sent' => 3, 'removed' => 1, 'failed' => null, 'unreached' => 5, 'hidden' => false, 'toggledAt' => null, 'toggledBy' => null,
        ]], array_map(get_object_vars(...), $repo->page('korbo26', 1)));
    }

    public function testPagesAreNewestFirstAndPerEvent(): void
    {
        $repo = $this->repo();
        foreach (range(1, 3) as $n) {
            $repo->add(event: 'korbo26', programmeId: null, role: null, subcamp: null, pending: null, targetLabel: 'Všem', title: 'Zpráva ' . $n, body: 'text', signature: 'Lung', sent: 0, removed: 0, unreached: null);
        }
        $repo->add(event: 'obrok27', programmeId: null, role: null, subcamp: null, pending: null, targetLabel: 'Všem', title: 'Jinde', body: 'text', signature: 'Lung', sent: 0, removed: 0, unreached: null);

        self::assertSame(['Zpráva 3', 'Zpráva 2'], array_column($repo->page('korbo26', 1, 2), 'title'));
        self::assertSame(['Zpráva 1'], array_column($repo->page('korbo26', 2, 2), 'title'));
        self::assertSame(3, $repo->count('korbo26'));
    }

    public function testHidingIsReversibleRecordedAndScopedToTheEvent(): void
    {
        $repo = $this->repo();
        $id = $repo->add(event: 'korbo26', programmeId: null, role: null, subcamp: null, pending: null, targetLabel: 'Všem', title: 'Překlep', body: 'text', signature: 'Lung', sent: 0, removed: 0, unreached: null);

        self::assertFalse($repo->setHidden('obrok27', $id, true, 'Cizí'));
        self::assertTrue($repo->setHidden('korbo26', $id, true, 'Jana', $this->at('2026-10-02 15:00:00')));
        self::assertSame([], $repo->visible('korbo26'));
        $row = $repo->page('korbo26', 1)[0];
        self::assertTrue($row->hidden);
        self::assertSame('Jana', $row->toggledBy);
        self::assertSame('2026-10-02 15:00:00', $row->toggledAt);

        self::assertTrue($repo->setHidden('korbo26', $id, false, 'Lung'));
        self::assertSame(['Překlep'], array_column($repo->visible('korbo26'), 'title'));
        self::assertSame('Lung', $repo->page('korbo26', 1)[0]->toggledBy);
    }

    public function testAddRecordsTheFailedCountWhenGiven(): void
    {
        $repo = $this->repo();
        $repo->add(event: 'korbo26', programmeId: null, role: null, subcamp: null, pending: null, targetLabel: 'Všem', title: 'Změna', body: 'text', signature: 'Lung', sent: 3, removed: 1, unreached: null, failed: 2);

        self::assertSame(2, $repo->page('korbo26', 1)[0]->failed);
    }

    public function testBeginLogsTheMessageWithoutCounts(): void
    {
        $repo = $this->repo();
        $id = $repo->begin(event: 'korbo26', programmeId: 42, role: null, subcamp: null, pending: null, targetLabel: 'Vodní hrátky', title: 'Změna', body: 'text', signature: 'Lung', at: $this->at('2026-10-02 14:05:00'));

        $row = $repo->page('korbo26', 1)[0];
        self::assertSame($id, $row->id);
        self::assertSame(['2026-10-02 14:05:00', 42, 'Vodní hrátky', 'Změna', 'Lung'], [$row->sentAt, $row->programmeId, $row->targetLabel, $row->title, $row->signature]);
        self::assertSame([null, null, null, null], [$row->sent, $row->removed, $row->failed, $row->unreached]);
        self::assertSame(['Změna'], array_column($repo->visible('korbo26'), 'title'), 'readers see it before the send returns');
    }

    public function testFinishFillsTheCounts(): void
    {
        $repo = $this->repo();
        $id = $repo->begin(event: 'korbo26', programmeId: null, role: null, subcamp: null, pending: null, targetLabel: 'Všem', title: 'Změna', body: 'text', signature: 'Lung');

        $repo->finish('korbo26', $id, 3, 1, 2, 4);

        $row = $repo->page('korbo26', 1)[0];
        self::assertSame([3, 1, 2, 4], [$row->sent, $row->removed, $row->failed, $row->unreached]);
    }

    public function testFinishWithAnotherEventChangesNothing(): void
    {
        $repo = $this->repo();
        $id = $repo->begin(event: 'korbo26', programmeId: null, role: null, subcamp: null, pending: null, targetLabel: 'Všem', title: 'Změna', body: 'text', signature: 'Lung');

        $repo->finish('obrok27', $id, 3, 1, 2, 4);

        $row = $repo->page('korbo26', 1)[0];
        self::assertSame([null, null, null, null], [$row->sent, $row->removed, $row->failed, $row->unreached]);
    }

    public function testBeginKeepsTheRoleTheMessageWasSentTo(): void
    {
        $repo = $this->repo();
        $repo->begin(event: 'korbo26', programmeId: null, role: 'ist', subcamp: null, pending: null, targetLabel: 'IST', title: 'Jen IST', body: 'text', signature: 'Lung');

        $message = $repo->visible('korbo26')[0];
        self::assertSame('ist', $message->role);
        self::assertNull($message->programmeId);
        self::assertSame('IST', $message->targetLabel);
    }

    public function testAddKeepsTheRoleTheMessageWasSentTo(): void
    {
        $repo = $this->repo();
        $repo->add(event: 'korbo26', programmeId: null, role: 'tl', subcamp: null, pending: null, targetLabel: 'Vedoucí oddílů', title: 'Jen TL', body: 'text', signature: 'Lung', sent: 1, removed: 0, unreached: 0);

        self::assertSame('tl', $repo->visible('korbo26')[0]->role);
    }

    public function testAMessageWithoutARoleReadsNull(): void
    {
        $repo = $this->repo();
        $repo->begin(event: 'korbo26', programmeId: null, role: null, subcamp: null, pending: null, targetLabel: 'Všem', title: 'Všem', body: 'text', signature: 'Lung');
        $repo->add(event: 'korbo26', programmeId: 42, role: null, subcamp: null, pending: null, targetLabel: 'Raft', title: 'Raft', body: 'text', signature: 'Lung', sent: 0, removed: 0, unreached: 0);

        self::assertSame([null, null], array_column($repo->visible('korbo26'), 'role'));
    }

    public function testBeginAndAddKeepTheSubcampTheMessageWasSentTo(): void
    {
        $repo = $this->repo();
        $repo->begin(event: 'roles', programmeId: null, role: null, subcamp: 'orange', pending: null, targetLabel: 'Oranžový subcamp', title: 'Jen oranžoví', body: 'text', signature: 'Lung');
        $repo->add(event: 'roles', programmeId: null, role: null, subcamp: 'green', pending: null, targetLabel: 'Zelený subcamp', title: 'Jen zelení', body: 'text', signature: 'Lung', sent: 1, removed: 0, unreached: 0);

        [$green, $orange] = $repo->visible('roles');
        self::assertSame(['green', null, null, 'Zelený subcamp'], [$green->subcamp, $green->role, $green->programmeId, $green->targetLabel]);
        self::assertSame(['orange', null, null, 'Oranžový subcamp'], [$orange->subcamp, $orange->role, $orange->programmeId, $orange->targetLabel]);
    }

    public function testAMessageWithoutASubcampReadsNull(): void
    {
        $repo = $this->repo();
        $repo->begin(event: 'korbo26', programmeId: null, role: 'ist', subcamp: null, pending: null, targetLabel: 'IST', title: 'IST', body: 'text', signature: 'Lung');

        self::assertSame([null], array_column($repo->visible('korbo26'), 'subcamp'));
    }

    public function testBeginAndAddKeepWhatAReminderIsAbout(): void
    {
        $repo = $this->repo();
        $repo->begin(event: 'blocks', programmeId: null, role: null, subcamp: null, pending: 'deal:sfh', targetLabel: 'Nemají hotové: Bezpečný skauting', title: 'Dodělej to', body: 'text', signature: 'Lung');
        $repo->add(event: 'blocks', programmeId: null, role: null, subcamp: null, pending: 'programmes', targetLabel: 'Nemají vybrané programy', title: 'Vyber si', body: 'text', signature: 'Lung', sent: 1, removed: 0, unreached: 0);
        $repo->begin(event: 'blocks', programmeId: null, role: null, subcamp: null, pending: null, targetLabel: 'Všem', title: 'Všem', body: 'text', signature: 'Lung');

        self::assertSame([null, 'programmes', 'deal:sfh'], array_column($repo->visible('blocks'), 'pending'));
    }
}
