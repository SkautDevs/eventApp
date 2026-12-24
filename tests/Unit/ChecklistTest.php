<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Module\Home\Checklist;
use App\Module\Home\View\Checklist as ChecklistView;
use App\Module\Home\View\ChecklistItem;
use App\Program\Block;
use App\Program\Deal;
use App\Program\Participant;
use App\Program\Programme;
use App\Program\Registration;
use App\Program\RegistrationWindow;
use App\Time\Zone;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Domů's checklist, item by item as the meeting upgrade round's spec tables it ("Domů"). */
final class ChecklistTest extends TestCase
{
    private const string KISSJ = 'https://kissj.example/v2/event/blocks';
    private const string PROFILE = '/blocks/profil';
    private const string CHOICE = '/blocks/programy/vyber';
    private const string OPEN = '2027-04-01 12:00';

    /** @param list<Deal> $deals */
    private static function reader(?string $status, array $deals = [], int ...$held): Participant
    {
        return new Participant(
            1,
            null,
            array_map(self::programme(...), array_values($held)),
            'ist',
            null,
            $status === null ? null : new Registration($status, 'ABCDEF', 'entry-code', null, $deals),
        );
    }

    private static function programme(int $id): Programme
    {
        return new Programme($id, 'Program', 2, self::at('2027-05-20 09:00'), self::at('2027-05-20 10:00'), null, null, null, null, false);
    }

    /**
     * Blocks of one programme each, whose ids are 1 to $count.
     *
     * @return list<Block>
     */
    private static function blocks(int $count): array
    {
        return array_map(
            static fn(int $id): Block => new Block('blok-' . $id, self::at('2027-05-20 09:00'), self::at('2027-05-20 10:00'), [self::programme($id)], true),
            $count === 0 ? [] : range(1, $count),
        );
    }

    private static function at(string $time): \DateTimeImmutable
    {
        return new \DateTimeImmutable($time, Zone::prague());
    }

    private static function window(): RegistrationWindow
    {
        // written in UTC: the label is the Prague time
        return new RegistrationWindow(new \DateTimeImmutable('2027-03-15T17:00:00Z'), new \DateTimeImmutable('2027-05-22T22:00:00Z'));
    }

    /** @param list<Block> $blocks */
    private static function build(
        ?Participant $reader,
        array $blocks = [],
        string $now = self::OPEN,
        ?RegistrationWindow $window = null,
        ?string $kissjUrl = self::KISSJ,
        ?string $choiceUrl = self::CHOICE,
        bool $paired = true,
    ): ?ChecklistView {
        return Checklist::build($paired, $reader, $blocks, $window ?? self::window(), self::at($now), $kissjUrl, self::PROFILE, $choiceUrl);
    }

    /** @param list<array{string, string, string, ?string, bool}> $items key, state, label, href, external */
    private static function assertItems(array $items, bool $done, ?ChecklistView $checklist): void
    {
        self::assertNotNull($checklist);
        self::assertSame($items, array_map(
            static fn(ChecklistItem $item): array => [$item->key, $item->state, $item->label, $item->href, $item->external],
            $checklist->items,
        ));
        self::assertSame($done, $checklist->done);
    }

    public function testAReaderWhoIsNotPairedHasOnlyTheLogin(): void
    {
        self::assertItems(
            [['login', 'todo', 'Přihlas se do aplikace', self::PROFILE, false]],
            false,
            self::build(null, self::blocks(2), paired: false),
        );
    }

    public function testAPairedReaderWhoCouldNotBeReadHasNoChecklist(): void
    {
        self::assertNull(self::build(null, self::blocks(2)));
    }

    /** Missing blocks are given each time: a reader who has not paid is not asked to pick. */
    #[DataProvider('unpaidStatuses')]
    public function testTheStatusOfAnUnpaidRegistration(string $status, string $state, string $label, ?string $href): void
    {
        self::assertItems([['status', $state, $label, $href, $href !== null]], false, self::build(self::reader($status), self::blocks(2)));
        self::assertItems([['status', $state, $label, null, false]], false, self::build(self::reader($status), self::blocks(2), kissjUrl: null));
        self::assertItems(
            [['status', $state, $label, $href, $href !== null]],
            false,
            self::build(self::reader($status), self::blocks(2), '2027-03-01 12:00'),
        );
    }

    /** @return iterable<string, array{string, string, string, ?string}> */
    public static function unpaidStatuses(): iterable
    {
        yield 'open' => ['open', 'todo', 'Dokonči registraci v KissJ', self::KISSJ];
        yield 'closed' => ['closed', 'waiting', 'Registrace čeká na schválení', null];
        yield 'approved' => ['approved', 'todo', 'Zaplať registraci', self::KISSJ];
    }

    public function testAPaidRegistrationIsDone(): void
    {
        self::assertItems([['status', 'done', 'Registrace je zaplacená', null, false]], true, self::build(self::reader('paid')));
    }

    public function testADealLinksItsOwnAddressElseKissj(): void
    {
        $url = 'https://deal.example/sfh#token=t1';
        $reader = self::reader('paid', [
            new Deal('sfh', 'Bezpečný skauting', false, $url),
            new Deal('gdpr', 'Souhlas rodičů', false, null),
            new Deal('food', 'Strava', true, 'https://deal.example/food#token=t2'),
        ]);
        $status = ['status', 'done', 'Registrace je zaplacená', null, false];
        $food = ['deal-food', 'done', 'Strava', null, false];

        self::assertItems([
            ['deal-sfh', 'todo', 'Bezpečný skauting', $url, true],
            ['deal-gdpr', 'todo', 'Souhlas rodičů', self::KISSJ, true],
            $status,
            $food,
        ], false, self::build($reader));
        self::assertItems([
            ['deal-sfh', 'todo', 'Bezpečný skauting', $url, true],
            ['deal-gdpr', 'todo', 'Souhlas rodičů', null, false],
            $status,
            $food,
        ], false, self::build($reader, kissjUrl: null));
    }

    #[DataProvider('blockCounts')]
    public function testTheBlocksLeftAreCounted(int $count, string $label): void
    {
        // the first block is picked, so one more than the count is given
        self::assertItems(
            [['programmes', 'todo', $label, self::CHOICE, false]],
            false,
            self::build(self::reader(null, [], 1), self::blocks($count + 1)),
        );
    }

    /** @return iterable<int, array{int, string}> */
    public static function blockCounts(): iterable
    {
        yield 1 => [1, 'Zbývá ti vybrat 1 blok'];
        yield 2 => [2, 'Zbývá ti vybrat 2 bloky'];
        yield 4 => [4, 'Zbývá ti vybrat 4 bloky'];
        yield 5 => [5, 'Zbývá ti vybrat 5 bloků'];
        yield 22 => [22, 'Zbývá ti vybrat 22 bloků'];
    }

    public function testEveryBlockPickedIsDone(): void
    {
        self::assertItems(
            [['programmes', 'done', 'Programy máš vybrané', null, false]],
            true,
            self::build(self::reader(null, [], 1, 2), self::blocks(2)),
        );
    }

    /** The start belongs to the window and the end does not, as on the sheet. */
    public function testTheWindowDecidesTheProgrammesItem(): void
    {
        $before = [['programmes', 'waiting', 'Výběr programů začne 15. 3. v 18:00', null, false]];
        $open = [['programmes', 'todo', 'Zbývá ti vybrat 1 blok', self::CHOICE, false]];
        $reader = self::reader(null);

        self::assertItems($before, false, self::build($reader, self::blocks(1), '2027-03-15 17:59:59'));
        self::assertItems($open, false, self::build($reader, self::blocks(1), '2027-03-15 18:00:00'));
        self::assertItems($open, false, self::build($reader, self::blocks(1), '2027-05-22 23:59:59'));
        self::assertNull(self::build($reader, self::blocks(1), '2027-05-23 00:00:00'));
        self::assertNull(self::build($reader, self::blocks(1), window: new RegistrationWindow(null, null)));
    }

    #[DataProvider('moments')]
    public function testNothingToPickIsNoItem(string $now): void
    {
        self::assertNull(self::build(self::reader(null), [], $now));
        self::assertNull(self::build(self::reader(null), self::blocks(2), $now, choiceUrl: null));
    }

    /** @return iterable<string, array{string}> */
    public static function moments(): iterable
    {
        yield 'before the window' => ['2027-03-01 12:00'];
        yield 'open' => [self::OPEN];
    }

    public function testOpenItemsComeFirstThenWaitingThenDone(): void
    {
        $deals = [new Deal('a', 'A', true, null), new Deal('b', 'B', false, null), new Deal('c', 'C', false, null)];
        $order = static fn(?ChecklistView $checklist): array => array_map(
            static fn(ChecklistItem $item): string => $item->key . ' ' . $item->state,
            $checklist->items ?? [],
        );

        self::assertSame(
            ['deal-b todo', 'deal-c todo', 'programmes todo', 'status done', 'deal-a done'],
            $order(self::build(self::reader('paid', $deals), self::blocks(1))),
        );
        self::assertSame(
            ['deal-b todo', 'deal-c todo', 'programmes waiting', 'status done', 'deal-a done'],
            $order(self::build(self::reader('paid', $deals), self::blocks(1), '2027-03-01 12:00')),
        );
        self::assertSame(
            ['deal-b todo', 'deal-c todo', 'status waiting', 'deal-a done'],
            $order(self::build(self::reader('closed', $deals), self::blocks(1))),
        );
    }

    /** The checklist is rendered and stored by the worker: the codes are Profil's alone. */
    public function testNoCodeIsOnTheChecklist(): void
    {
        $checklist = serialize(self::build(self::reader('paid'), self::blocks(1)));

        self::assertStringNotContainsString('ABCDEF', $checklist);
        self::assertStringNotContainsString('entry-code', $checklist);
    }
}
