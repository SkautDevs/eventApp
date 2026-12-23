<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Push\Message;
use App\Push\NotificationList;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class NotificationListTest extends TestCase
{
    private static function prague(string $datetime): \DateTimeImmutable
    {
        return new \DateTimeImmutable($datetime, new \DateTimeZone('Europe/Prague'));
    }

    /** @return iterable<string, array{string, string, string}> */
    public static function bands(): iterable
    {
        yield 'just now' => ['2027-05-20 10:00:00', '2027-05-20 10:00:59', 'právě teď'];
        yield 'a clock a little ahead' => ['2027-05-20 10:00:30', '2027-05-20 10:00:00', 'právě teď'];
        yield 'one minute' => ['2027-05-20 10:00:00', '2027-05-20 10:01:00', 'před 1 min'];
        yield 'minutes' => ['2027-05-20 10:00:00', '2027-05-20 10:59:59', 'před 59 min'];
        // minutes win over the calendar
        yield 'minutes across midnight' => ['2027-05-20 23:50:00', '2027-05-21 00:10:00', 'před 20 min'];
        yield 'hours the same day' => ['2027-05-20 08:00:00', '2027-05-20 11:30:00', 'před 3 h'];
        yield 'one hour' => ['2027-05-20 08:00:00', '2027-05-20 09:00:00', 'před 1 h'];
        yield 'yesterday, not hours ago' => ['2027-05-20 22:00:00', '2027-05-21 00:10:00', 'včera 22:00'];
        yield 'yesterday morning' => ['2027-05-20 07:05:00', '2027-05-21 23:00:00', 'včera 07:05'];
        yield 'older as a date' => ['2027-05-19 21:40:00', '2027-05-21 08:00:00', '19. 5. 21:40'];
    }

    #[DataProvider('bands')]
    public function testRelative(string $at, string $now, string $expected): void
    {
        self::assertSame($expected, NotificationList::relative(self::prague($at), self::prague($now)));
    }

    /** The bands are Prague's, whatever zone the two instants arrive in. */
    public function testRelativeReadsTheCalendarInPrague(): void
    {
        // 22:00 and 00:10 in Prague (CEST, UTC+2), handed over in UTC
        $at = new \DateTimeImmutable('2027-05-20 20:00:00', new \DateTimeZone('UTC'));
        $now = new \DateTimeImmutable('2027-05-20 22:10:00', new \DateTimeZone('UTC'));

        self::assertSame('včera 22:00', NotificationList::relative($at, $now));
    }

    /** @return list<Message> MessageRepository::visible() rows, newest first */
    private static function messages(): array
    {
        return [
            self::message(4, '2027-05-21 00:05:00', null, 'Všem', 'Po půlnoci', 'd'),
            self::message(3, '2027-05-20 23:50:00', 7, 'Raft', 'Pro raft', 'c'),
            self::message(2, '2027-05-20 08:00:00', 9, 'Cizí', 'Cizí', 'b'),
            self::message(1, '2027-05-19 12:00:00', null, 'Všem', 'První', 'a'),
        ];
    }

    private static function message(int $id, string $sentAt, ?int $programmeId, string $targetLabel, string $title, string $body, ?string $role = null, ?string $subcamp = null, ?string $pending = null): Message
    {
        return new Message($id, 'korbo26', $sentAt, $programmeId, $role, $subcamp, $pending, $targetLabel, $title, $body, 'Lung', null, null, null, null, false, null, null);
    }

    /** @return list<Message> one message for everyone, one for `ist`, one for `tl`, newest first */
    private static function roleMessages(): array
    {
        return [
            self::message(3, '2027-05-21 09:00:00', null, 'Vedoucí oddílů', 'Pro TL', 'c', 'tl'),
            self::message(2, '2027-05-21 08:00:00', null, 'IST', 'Pro IST', 'b', 'ist'),
            self::message(1, '2027-05-21 07:00:00', null, 'Všem', 'Pro všechny', 'a'),
        ];
    }

    public function testARoleMessageIsKeptOnlyForThatRole(): void
    {
        $now = self::prague('2027-05-21 10:00:00');

        self::assertSame([2, 1], array_column(NotificationList::items(self::roleMessages(), [], $now, role: 'ist'), 'id'));
        self::assertSame([1], array_column(NotificationList::items(self::roleMessages(), [], $now, role: null), 'id'));
        self::assertSame([1], array_column(NotificationList::items(self::roleMessages(), [], $now), 'id'), 'no role given is no role');
    }

    public function testARoleMessageCarriesItsLabel(): void
    {
        $items = NotificationList::items(self::roleMessages(), [], self::prague('2027-05-21 10:00:00'), role: 'ist');

        self::assertSame('IST', $items[0]->role);
        self::assertNull($items[0]->programme);
        self::assertNull($items[1]->role);
    }

    /** The label is the current map's, whatever the message was logged under; an unknown code is its own. */
    public function testARoleMessagesLabelIsTheMapsNotTheLoggedOne(): void
    {
        $messages = [
            self::message(2, '2027-05-21 08:00:00', null, 'Stará značka', 'Pro TL', 'b', 'tl'),
            self::message(1, '2027-05-21 07:00:00', null, 'xyz', 'Nová role', 'a', 'xyz'),
        ];

        self::assertSame('Vedoucí oddílů', NotificationList::items($messages, [], self::prague('2027-05-21 10:00:00'), role: 'tl')[0]->role);
        self::assertSame('xyz', NotificationList::items($messages, [], self::prague('2027-05-21 10:00:00'), role: 'xyz')[0]->role);
    }

    /** @return list<Message> one message for everyone, one for `orange`, one for `green`, newest first */
    private static function subcampMessages(): array
    {
        return [
            self::message(3, '2027-05-21 09:00:00', null, 'Zelený subcamp', 'Pro zelené', 'c', subcamp: 'green'),
            self::message(2, '2027-05-21 08:00:00', null, 'Oranžový subcamp', 'Pro oranžové', 'b', subcamp: 'orange'),
            self::message(1, '2027-05-21 07:00:00', null, 'Všem', 'Pro všechny', 'a'),
        ];
    }

    public function testASubcampMessageIsKeptOnlyForThatSubcamp(): void
    {
        $now = self::prague('2027-05-21 10:00:00');

        self::assertSame([2, 1], array_column(NotificationList::items(self::subcampMessages(), [], $now, role: 'tl', subcamp: 'orange'), 'id'));
        self::assertSame([3, 1], array_column(NotificationList::items(self::subcampMessages(), [], $now, subcamp: 'green'), 'id'));
        self::assertSame([1], array_column(NotificationList::items(self::subcampMessages(), [], $now, role: 'tl'), 'id'), 'no subcamp is no subcamp message');
    }

    /** Review Focus 3: `ot` sees every programme, but only its own subcamp's messages. */
    public function testOtSeesNoOtherSubcampsMessage(): void
    {
        $now = self::prague('2027-05-21 10:00:00');

        self::assertSame([1], array_column(NotificationList::items(self::subcampMessages(), [], $now, role: 'ot'), 'id'));
        self::assertSame([3, 1], array_column(NotificationList::items(self::subcampMessages(), [], $now, role: 'ot', subcamp: 'green'), 'id'));
    }

    /** A subcamp message's `Pro:` line is the label it was sent under, the subcamp's name then. */
    public function testASubcampMessageCarriesItsTargetLabel(): void
    {
        $items = NotificationList::items(self::subcampMessages(), [], self::prague('2027-05-21 10:00:00'), subcamp: 'orange');

        self::assertSame('Oranžový subcamp', $items[0]->role);
        self::assertNull($items[0]->programme);
        self::assertNull($items[1]->role);
    }

    /** @return list<Message> one message for everyone and two reminders, newest first */
    private static function reminders(): array
    {
        return [
            self::message(3, '2027-05-21 09:00:00', null, 'Nemají hotové: Bezpečný skauting', 'Dodělej to', 'c', pending: 'deal:sfh'),
            self::message(2, '2027-05-21 08:00:00', null, 'Nemají vybrané programy', 'Vyber si', 'b', pending: 'programmes'),
            self::message(1, '2027-05-21 07:00:00', null, 'Všem', 'Pro všechny', 'a'),
        ];
    }

    public function testAReminderIsKeptOnlyWhileItHolds(): void
    {
        $now = self::prague('2027-05-21 10:00:00');

        self::assertSame([2, 1], array_column(NotificationList::items(self::reminders(), [], $now, pending: ['programmes']), 'id'));
        self::assertSame([3, 1], array_column(NotificationList::items(self::reminders(), [], $now, pending: ['deal:sfh']), 'id'));
        self::assertSame([1], array_column(NotificationList::items(self::reminders(), [], $now, pending: []), 'id'));
        self::assertSame([1], array_column(NotificationList::items(self::reminders(), [], $now, role: 'ist', subcamp: 'orange'), 'id'), 'nothing said to be open is nothing open');
    }

    public function testAReminderHasNoProLine(): void
    {
        $items = NotificationList::items(self::reminders(), [], self::prague('2027-05-21 10:00:00'), pending: ['programmes', 'deal:sfh']);

        self::assertSame([3, 2, 1], array_column($items, 'id'));
        self::assertSame([null, null, null], array_column($items, 'role'));
        self::assertSame([null, null, null], array_column($items, 'programme'));
    }

    public function testAProgrammeMessageIsUnaffectedByTheReadersRole(): void
    {
        $now = self::prague('2027-05-21 00:10:00');

        foreach (['ist', 'tl', null] as $role) {
            $items = NotificationList::items(self::messages(), [7 => 'Raft na Labi'], $now, role: $role);
            self::assertSame([4, 3, 1], array_column($items, 'id'), 'role ' . var_export($role, true));
            self::assertSame('Raft na Labi', $items[1]->programme);
            self::assertNull($items[1]->role);
        }
    }

    public function testItemsKeepEverybodysMessagesAndTheReadersProgrammes(): void
    {
        $items = NotificationList::items(self::messages(), [7 => 'Raft na Labi'], self::prague('2027-05-21 00:10:00'));

        self::assertSame([4, 3, 1], array_column($items, 'id'));
        self::assertSame('před 5 min', $items[0]->when);
        self::assertSame('před 20 min', $items[1]->when);
        self::assertSame('20. 5.', $items[1]->sentAt->format('j. n.'));
        // the programme's current name, not the label it was sent under
        self::assertSame('Raft na Labi', $items[1]->programme);
        self::assertNull($items[0]->programme);
        self::assertSame('Po půlnoci', $items[0]->title);
        self::assertSame('d', $items[0]->body);
    }

    public function testAProgrammeWithoutANameFallsBackToItsTargetLabel(): void
    {
        $items = NotificationList::items(self::messages(), [7 => ''], self::prague('2027-05-21 00:10:00'));

        self::assertSame('Raft', $items[1]->programme);
    }

    /** The 23:50 message is "před 20 min" at 00:10, and still in its own day's group. */
    public function testGroupsByThePragueDayTheMessageWasSent(): void
    {
        $groups = NotificationList::groups(NotificationList::items(self::messages(), [7 => 'Raft', 9 => 'Cizí'], self::prague('2027-05-21 00:10:00')));

        self::assertSame(['news-20270521', 'news-20270520', 'news-20270519'], array_column($groups, 'key'));
        self::assertSame(['Pá 21. 5.', 'Čt 20. 5.', 'St 19. 5.'], array_column($groups, 'label'));
        self::assertSame([4], array_column($groups[0]->items, 'id'));
        self::assertSame([3, 2], array_column($groups[1]->items, 'id'));
        self::assertSame([1], array_column($groups[2]->items, 'id'));
    }

    public function testNoItemsNoGroups(): void
    {
        self::assertSame([], NotificationList::groups([]));
    }

    public function testTodayIsThePragueCalendarDayOfNow(): void
    {
        $items = NotificationList::items(self::messages(), [7 => 'Raft', 9 => 'Cizí'], self::prague('2027-05-21 00:10:00'));

        self::assertSame([4], array_column(NotificationList::today($items, self::prague('2027-05-21 00:10:00')), 'id'));
        self::assertSame([3, 2], array_column(NotificationList::today($items, self::prague('2027-05-20 23:59:00')), 'id'));
        self::assertSame([], NotificationList::today($items, self::prague('2027-05-22 09:00:00')));
    }
}
