<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Module\Programs\DayListBuilder;
use App\Module\Programs\RegistrationWriter;
use App\Module\Programs\ScheduleBuilder;
use App\Module\Programs\TimelineBuilder;
use App\Module\Programs\Times;
use App\Module\Programs\View\Card;
use App\Module\Programs\View\Gap;
use App\Module\Programs\View\Schedule;
use App\Module\Programs\View\TimelinePage;
use App\Program\Blocks;
use App\Program\Programme;
use App\Program\Section;
use PHPUnit\Framework\TestCase;

/**
 * The Program screen's view model is built entirely in PHP: the module takes arrays
 * from the provider and hands Twig a finished shape. Everything below exercises those
 * pure helpers directly, on the builder class that holds each (call()) — the
 * alternative is asserting on rendered HTML, which is how the packing, the grouping and
 * the date handling stayed uncovered.
 */
final class ProgramsModuleTest extends TestCase
{
    // --- interval packing ---------------------------------------------------

    public function testProgrammesThatDoNotOverlapShareOneTrack(): void
    {
        $tracks = self::pack([
            self::program(1, '2027-06-03 09:00:00', '2027-06-03 10:00:00'),
            self::program(2, '2027-06-03 10:00:00', '2027-06-03 11:00:00'),
        ]);

        self::assertCount(1, $tracks);
        self::assertCount(2, $tracks[0]);
        self::assertNoOverlap($tracks);
    }

    public function testOverlappingProgrammesGetATrackEach(): void
    {
        $tracks = self::pack([
            self::program(1, '2027-06-03 09:00:00', '2027-06-03 11:00:00'),
            // fully contained in the first one, which is the case a naive packer misses
            self::program(2, '2027-06-03 09:30:00', '2027-06-03 10:00:00'),
            self::program(3, '2027-06-03 10:00:00', '2027-06-03 12:00:00'),
        ]);

        self::assertCount(2, $tracks);
        self::assertNoOverlap($tracks);
    }

    /**
     * BUG-13: the packer used to free a track at the record's own end while the card was
     * drawn to a minimum width of a minute, so anything shorter than that had the next
     * programme drawn underneath its bar.
     */
    public function testAProgrammeTooShortToDrawDoesNotGetTheNextOneUnderneathIt(): void
    {
        $tracks = self::pack([
            self::program(1, '2027-06-03 10:00:00', '2027-06-03 10:00:30'),
            self::program(2, '2027-06-03 10:00:30', '2027-06-03 11:00:00'),
        ]);

        self::assertNoOverlap($tracks);
        self::assertCount(2, $tracks, 'the widened bar and its neighbour were packed into one track');
        // the widened bar is a full minute wide, which is what makes the two collide
        self::assertSame(round(60 / 3600, 4), $tracks[0][0]->span);
    }

    /**
     * A programme is drawn on every calendar day it overlaps, each piece clipped to its
     * own day, so a three-day programme is a bar on three pages rather than one bar
     * clipped at 24 hours on the first of them.
     */
    public function testAProgrammeIsCutIntoOnePiecePerDayItRuns(): void
    {
        $segments = self::call('segments', self::program(1, '2027-06-03 10:00:00', '2027-06-05 08:00:00'));

        self::assertSame(['2027-06-03', '2027-06-04', '2027-06-05'], array_column($segments, 'day'));
        self::assertSame(
            [['2027-06-03 10:00', '2027-06-04 00:00'], ['2027-06-04 00:00', '2027-06-05 00:00'], ['2027-06-05 00:00', '2027-06-05 08:00']],
            array_map(static fn(array $s): array => [Times::at($s['start'])->format('Y-m-d H:i'), Times::at($s['end'])->format('Y-m-d H:i')], $segments),
        );
    }

    /** An end at exactly midnight is the end of the evening, not a zero-width card on the next day. */
    public function testAProgrammeEndingAtMidnightStaysOnTheDayItStarts(): void
    {
        $segments = self::call('segments', self::program(1, '2027-06-03 23:45:00', '2027-06-04 00:00:00'));

        self::assertSame(['2027-06-03'], array_column($segments, 'day'));
        self::assertSame(self::prague('2027-06-04 00:00:00')->getTimestamp(), $segments[0]['end']);
    }

    /** A record of no length is still drawn once, on its day. */
    public function testAProgrammeOfNoLengthIsStillOnItsDay(): void
    {
        $segments = self::call('segments', self::program(1, '2027-06-03 10:00:00', '2027-06-03 10:00:00'));

        self::assertSame(['2027-06-03'], array_column($segments, 'day'));
    }

    /**
     * A typo'd `end` from kissj must not fill hundreds of pages: the pieces stop after
     * MAX_DRAWN_DAYS. The detail sheet still shows the record's own end.
     */
    public function testARecordClaimingToRunForMonthsIsDrawnOverABoundedNumberOfDays(): void
    {
        $segments = self::call('segments', self::program(1, '2027-06-03 10:00:00', '2027-12-24 10:00:00'));

        self::assertCount((new \ReflectionClassConstant(TimelineBuilder::class, 'MAX_DRAWN_DAYS'))->getValue(), $segments);
    }

    /**
     * Every piece of a multi-day programme opens the same single sheet, carries the same
     * registered state and names the whole run; the sheet, and with it the deep link,
     * belongs to the page of the day it starts on.
     */
    public function testAMultiDayProgrammeIsOnePageADayAndOneSheet(): void
    {
        $long = self::program(1, '2027-06-03 20:00:00', '2027-06-05 02:00:00');
        $model = self::buildViewModel([$long, self::program(2, '2027-06-04 09:00:00', '2027-06-04 10:00:00')], [$long]);

        self::assertSame(['page-20270603', 'page-20270604', 'page-20270605'], array_column($model->pages, 'key'));
        self::assertSame([1, 2], array_column($model->details, 'id'));
        self::assertSame('page-20270603', $model->details[0]->page);

        $cards = array_values(array_filter(self::cardsOf($model->pages), static fn(Card $c): bool => $c->id === 1));
        self::assertCount(3, $cards);
        foreach ($cards as $card) {
            self::assertSame('čt 3. 6. 20:00 – so 5. 6. 2:00', $card->time);
            self::assertTrue($card->registered);
            self::assertFalse($card->dimmed);
        }
        // each piece is clipped to its own day, so no page's axis runs past midnight
        self::assertSame(['20:00', '00:00', '00:00'], array_map(static fn(TimelinePage $p): string => $p->ruler[0]->label, $model->pages));
        self::assertSame([4, 24, 2], array_column($model->pages, 'hours'));

        // the list keeps it once, under the day it starts on, and names the day it ends on
        self::assertSame(['day-20270603'], array_column($model->days, 'key'));
        self::assertSame(['20:00'], array_column($model->days[0]->items, 'time'));
        self::assertSame(['do so 5. 6. 2:00'], array_column($model->days[0]->items, 'until'));
    }

    /**
     * Midnight does not count as another day in the labels either. A time range is written
     * as the toast writes it — no leading zero, an unspaced en dash — and only a range
     * between two dates is spaced.
     */
    public function testATimeLabelEndingAtMidnightNamesNoDay(): void
    {
        self::assertSame('23:45–0:00', self::call('timeRange', self::program(1, '2027-06-03 23:45:00', '2027-06-04 00:00:00')));
        self::assertSame('čt 3. 6. 23:45 – pá 4. 6. 0:30', self::call('timeRange', self::program(1, '2027-06-03 23:45:00', '2027-06-04 00:30:00')));
    }

    /** The sheet's Kdy and the register toast write one programme's time the same way. */
    public function testTheSheetAndTheToastWriteTheTimeAlike(): void
    {
        $program = self::program(1, '2027-06-03 08:00:00', '2027-06-03 22:00:00');

        self::assertSame('čt 3. 6. 8:00–22:00', self::call('whenLabel', $program));
        self::assertStringContainsString(' · 8:00–22:00', RegistrationWriter::toastLine($program));
        self::assertSame('8:00–22:00', self::call('timeRange', $program));
    }

    // --- day grouping -------------------------------------------------------

    public function testTheListGroupsByDayAloneAndSortsEachDayByStart(): void
    {
        $days = self::call('buildDays', [
            self::program(1, '2027-06-04 09:00:00', '2027-06-04 10:00:00', name: 'Druhý den'),
            self::program(2, '2027-06-03 14:00:00', '2027-06-03 15:00:00', name: 'Odpoledne'),
            self::program(3, '2027-06-03 08:00:00', '2027-06-03 09:00:00', name: 'Ráno'),
        ], [3 => true], true);

        self::assertSame(['day-20270603', 'day-20270604'], array_column($days, 'key'));
        self::assertSame(['Ráno', 'Odpoledne'], array_column($days[0]->items, 'name'));
        self::assertSame('čt 3. 6.', $days[0]->label);
        $first = $days[0]->items[0];
        self::assertSame('8:00', $first->time);
        self::assertSame('do 9:00', $first->until);
        self::assertSame('8:00–9:00', $first->range);
        self::assertSame('Louka', $first->location);
        self::assertTrue($first->registered);
        self::assertFalse($first->dimmed);
        // with the personal list read, what is not the participant's steps back
        self::assertFalse($days[0]->items[1]->registered);
        self::assertTrue($days[0]->items[1]->dimmed);
    }

    /**
     * kissj's personal list holds real registrations only: a preregistered programme
     * belongs to a role eventApp does not know, so it is never "not yours" — not dimmed in
     * Seznam nor on the timeline — and, absent from that list, not in Moje either.
     */
    public function testAPreregisteredProgrammeIsNeverDimmed(): void
    {
        $fixed = self::programme(self::row(1, '2027-06-03 08:00:00', '2027-06-03 09:00:00') + ['preregistered' => true]);
        $free = self::programme(self::row(2, '2027-06-03 10:00:00', '2027-06-03 11:00:00') + ['preregistered' => false]);

        $model = self::call('buildViewModel', [1 => Section::fromArray(['id' => 1, 'title' => 'Blok'])], [$fixed, $free], [], true, new \DateTimeImmutable());

        $dimmed = array_column($model->overview[0]->items, 'dimmed', 'id');
        self::assertSame([1 => false, 2 => true], $dimmed);
        self::assertSame([1 => false, 2 => true], array_column(self::cardsOf($model->pages), 'dimmed', 'id'));
        self::assertSame([], $model->days);
    }

    /** Anyone can come to an open programme, so it is never "not yours", in Seznam or on the timeline. */
    public function testAnOpenProgrammeIsNeverDimmed(): void
    {
        $open = self::programme(self::row(1, '2027-06-03 08:00:00', '2027-06-03 09:00:00') + ['open' => true]);
        $byEnrolment = self::programme(self::row(2, '2027-06-03 10:00:00', '2027-06-03 11:00:00'));

        $model = self::call('buildViewModel', [1 => Section::fromArray(['id' => 1, 'title' => 'Blok'])], [$open, $byEnrolment], [], true, new \DateTimeImmutable());

        self::assertSame([1 => false, 2 => true], array_column($model->overview[0]->items, 'dimmed', 'id'));
        self::assertSame([1 => false, 2 => true], array_column(self::cardsOf($model->pages), 'dimmed', 'id'));
        self::assertSame([], $model->days, 'nor is it anybody\'s own');
    }

    /** Without a personal list nothing is dimmed: "not yours" would be a guess. */
    public function testTheListDimsNothingWhenThePersonalListWasNotRead(): void
    {
        $days = self::call('buildDays', [self::program(1, '2027-06-03 08:00:00', '2027-06-03 09:00:00')], [], false);

        self::assertFalse($days[0]->items[0]->registered);
        self::assertFalse($days[0]->items[0]->dimmed);
    }

    /**
     * Seznam is every programme of the event, by day, with the participant's own marked and
     * the rest that takes enrolment dimmed; Moje (`days`) is the participant's alone. Measured
     * on obrok27's fixtures, which have programmes of every kind.
     */
    public function testTheOverviewHoldsEveryProgrammeAndTheListOnlyTheParticipants(): void
    {
        $fixtures = dirname(__DIR__, 2) . '/events/obrok27/fixtures';
        $provider = new \App\Program\LocalProgramProvider($fixtures, sys_get_temp_dir() . '/eventapp-unused-' . bin2hex(random_bytes(4)));
        $all = $provider->getPrograms();
        $mineIds = json_decode((string) file_get_contents($fixtures . '/registered.json'), true)['1'];
        $mine = array_values(array_filter($all, static fn(Programme $p): bool => in_array($p->id, $mineIds, true)));

        $model = self::call('buildViewModel', $provider->getSections(), $all, $mine, true, new \DateTimeImmutable());
        $preregistered = array_column(array_filter($all, static fn(Programme $p): bool => $p->preregistered), 'id');
        self::assertCount(15, $preregistered);
        $open = array_column(array_filter($all, static fn(Programme $p): bool => $p->open), 'id');
        self::assertCount(135, $open);
        self::assertSame([], array_intersect($preregistered, $mineIds), 'kissj lists no preregistered programme as anybody\'s');

        $overviewIds = [];
        foreach ($model->overview as $day) {
            foreach ($day->items as $item) {
                $overviewIds[] = $item->id;
                // grouped under the day it starts on
                self::assertSame($day->key, 'day-' . (new \DateTimeImmutable($item->start))->format('Ymd'), "programme {$item->id}");
                // a preregistered programme is everybody's as far as eventApp can tell, an open one anybody's: never dimmed
                self::assertSame(!in_array($item->id, $mineIds, true) && !in_array($item->id, $preregistered, true) && !in_array($item->id, $open, true), $item->dimmed, "programme {$item->id}");
                self::assertSame(in_array($item->id, $mineIds, true), $item->registered, "programme {$item->id}");
            }
        }
        $allIds = array_column($all, 'id');
        sort($allIds);
        sort($overviewIds);
        self::assertSame($allIds, $overviewIds);
        self::assertSame(['day-20270519', 'day-20270520', 'day-20270521', 'day-20270522'], array_column($model->overview, 'key'));
        self::assertSame('day-20270519', $model->activeOverview);

        $listIds = [];
        foreach ($model->days as $day) {
            array_push($listIds, ...array_column($day->items, 'id'));
        }
        self::assertEqualsCanonicalizing($mineIds, $listIds);
        self::assertSame([9, 48, 32], $listIds, 'in the order they start');
    }

    // --- Moje's gaps --------------------------------------------------------

    /** The address of Výběr the gaps below link into. */
    private const string CHOICE = '/x/programy/vyber';

    public function testAGapSitsInItsDayAtItsStart(): void
    {
        $days = self::call('buildDays', [
            self::program(1, '2027-06-03 08:00:00', '2027-06-03 09:00:00'),
            self::program(2, '2027-06-03 09:30:00', '2027-06-03 10:00:00'),
            self::program(3, '2027-06-03 14:00:00', '2027-06-03 15:00:00'),
        ], [1 => true, 2 => true, 3 => true], true);
        $blocks = self::blocks(
            self::program(4, '2027-06-03 09:30:00', '2027-06-03 11:00:00'),
            self::program(5, '2027-06-03 10:00:00', '2027-06-03 12:30:00'),
        );

        $merged = self::call('withGaps', $days, $blocks, self::CHOICE, $blocks);

        self::assertSame(['day-20270603'], array_column($merged, 'key'));
        self::assertSame(['8:00', '9:30', '9:30', '14:00'], array_column($merged[0]->items, 'time'));
        self::assertEquals(new Gap(
            key: 'gap-blok-202706030930',
            blockKey: 'blok-202706030930',
            time: '9:30',
            until: 'do 12:30',
            start: '2027-06-03T09:30:00+02:00',
            end: '2027-06-03T12:30:00+02:00',
            label: 'Vybrat z nabídky 2 programů',
            href: '/x/programy/vyber#blok-202706030930',
        ), $merged[0]->items[1], 'before the programme that starts with it');
        self::assertSame(2, $merged[0]->items[2]->id);
    }

    public function testAGapMakesADayOfItsOwn(): void
    {
        $days = self::call('buildDays', [
            self::program(1, '2027-06-03 08:00:00', '2027-06-03 09:00:00'),
            self::program(2, '2027-06-05 08:00:00', '2027-06-05 09:00:00'),
        ], [1 => true, 2 => true], true);
        $blocks = self::blocks(self::program(3, '2027-06-04 22:00:00', '2027-06-05 01:30:00'));

        $merged = self::call('withGaps', $days, $blocks, self::CHOICE, $blocks);

        self::assertSame(['day-20270603', 'day-20270604', 'day-20270605'], array_column($merged, 'key'));
        self::assertSame('2027-06-04', $merged[1]->day);
        self::assertSame('pá 4. 6.', $merged[1]->label);
        self::assertCount(1, $merged[1]->items);
        self::assertSame('do so 5. 6. 1:30', $merged[1]->items[0]->until, 'the day it ends on, as a programme\'s row says it');
        self::assertCount(1, $merged[2]->items);
    }

    public function testAGapOfOneProgrammeSaysVybratProgram(): void
    {
        $blocks = self::blocks(self::program(1, '2027-06-03 22:00:00', '2027-06-04 00:00:00'));

        $gap = self::call('withGaps', [], $blocks, self::CHOICE, $blocks)[0]->items[0];

        self::assertSame('Vybrat program', $gap->label);
        self::assertSame('do 0:00', $gap->until);
    }

    public function testNoBlocksLeaveTheDaysAsTheyWere(): void
    {
        $days = self::call('buildDays', [
            self::program(1, '2027-06-03 08:00:00', '2027-06-03 09:00:00'),
            self::program(2, '2027-06-04 08:00:00', '2027-06-04 09:00:00'),
        ], [1 => true, 2 => true], true);

        self::assertSame($days, self::call('withGaps', $days, [], self::CHOICE, []));
        self::assertSame([], self::call('withGaps', [], [], self::CHOICE, []));
    }

    /**
     * Výběr's blocks are of all it shows, one the reader may not enrol in included, and that one
     * may start a block earlier or join two: each gap keeps its own time and leads to the block
     * that holds its programmes, with that block's number.
     */
    public function testAGapLeadsToTheBlockOnVyberThatHoldsIt(): void
    {
        $first = self::program(1, '2027-06-03 09:00:00', '2027-06-03 10:00:00');
        $second = self::program(2, '2027-06-03 11:00:00', '2027-06-03 12:00:00');
        $shown = self::blocks($first, $second, self::program(3, '2027-06-03 08:30:00', '2027-06-03 11:30:00'));

        $gaps = self::call('withGaps', [], self::blocks($first, $second), self::CHOICE, $shown)[0]->items;

        self::assertSame(['gap-blok-202706030900', 'gap-blok-202706031100'], array_column($gaps, 'key'));
        self::assertSame(['9:00', '11:00'], array_column($gaps, 'time'));
        self::assertSame(['blok-202706030830', 'blok-202706030830'], array_column($gaps, 'blockKey'));
        self::assertSame(array_fill(0, 2, self::CHOICE . '#blok-202706030830'), array_column($gaps, 'href'));
        self::assertSame(array_fill(0, 2, 'Vybrat z nabídky 3 programů'), array_column($gaps, 'label'));
    }

    /** What the reader may enrol in or holds is always shown to them, so a gap without a block to lead to is a bug, not data. */
    public function testAGapWithoutItsBlockOnVyberIsABug(): void
    {
        $this->expectException(\LogicException::class);

        self::call('withGaps', [], self::blocks(self::program(1, '2027-06-03 09:00:00', '2027-06-03 10:00:00')), self::CHOICE, []);
    }

    // --- the page the screen opens on ---------------------------------------

    public function testTheScreenOpensOnTodayWhileTheEventIsRunning(): void
    {
        $pages = [
            self::page('page-a', date('Y-m-d', strtotime('-1 day'))),
            self::page('page-b', date('Y-m-d')),
        ];

        self::assertSame('page-b', self::call('activeKey', $pages, new \DateTimeImmutable()));
    }

    public function testTheScreenOpensOnItsFirstPageOutsideTheEvent(): void
    {
        $pages = [self::page('page-a', '2027-06-03'), self::page('page-b', '2027-06-04')];

        self::assertSame('page-a', self::call('activeKey', $pages, new \DateTimeImmutable()));
        self::assertNull(self::call('activeKey', [], new \DateTimeImmutable()));
    }

    // --- records the screen cannot draw -------------------------------------

    /**
     * BUG-7: `strtotime` answers false for a missing date, which used to become
     * 1970-01-01 — its own page, sorted first, and the page the screen opened on
     * whenever today was not in the event.
     */
    public function testProgrammesWithoutAParsableDateNeverReachTheScreen(): void
    {
        $model = self::buildViewModel([
            self::program(1, '2027-06-03 09:00:00', '2027-06-03 10:00:00', name: 'Dobrý'),
            self::program(2, '', '2027-06-03 12:00:00', name: 'Bez začátku'),
            self::program(3, '2027-06-03 13:00:00', '', name: 'Bez konce'),
            self::program(4, 'není datum', 'taky ne', name: 'Nesmysl'),
        ]);

        self::assertCount(1, $model->pages);
        self::assertSame('page-20270603', $model->activePage);
        self::assertSame([1], array_column($model->details, 'id'));
    }

    /** The same guard is what keeps a null date from being a TypeError five frames in. */
    public function testANullDateIsADroppedRecordAndNotACrash(): void
    {
        $broken = self::row(2, '2027-06-03 09:00:00', '2027-06-03 10:00:00');
        $broken['start'] = null;
        unset($broken['end']);

        $model = self::buildViewModel([
            self::program(1, '2027-06-03 09:00:00', '2027-06-03 10:00:00'),
            self::programme($broken),
        ]);

        self::assertSame([1], array_column($model->details, 'id'));
    }

    /**
     * BUG-14: two records sharing an id rendered two cards and one detail body, so both
     * cards opened the second one's sheet — and the morph, which keys on the id, re-created
     * the duplicate instead of matching it. The first occurrence wins.
     */
    public function testDuplicateIdsCollapseToTheFirstRecord(): void
    {
        $model = self::buildViewModel([
            self::program(7, '2027-06-03 09:00:00', '2027-06-03 10:00:00', name: 'První'),
            self::program(7, '2027-06-03 11:00:00', '2027-06-03 12:00:00', name: 'Druhý'),
        ]);

        self::assertCount(1, $model->details);
        self::assertSame('První', $model->details[0]->name);
        self::assertSame(1, self::countCards($model->pages));
    }

    // --- time ---------------------------------------------------------------

    /**
     * The provider hands the module naive local datetimes — the event's own wall clock —
     * and the module reads and formats them with the same zone, so what the reader sees is
     * what the record says whatever zone the server happens to run in. A shift introduced
     * anywhere in here is a shift on the screen, and nothing else in the suite would see it.
     */
    public function testTheProgrammeClockIsTheEventsOwnInAnyServerTimezone(): void
    {
        $programs = [self::program(1, '2027-06-03 09:00:00', '2027-06-03 10:30:00')];

        $models = [];
        foreach (['UTC', 'Europe/Prague', 'America/New_York'] as $zone) {
            $models[$zone] = self::withTimezone($zone, static fn(): Schedule => self::buildViewModel($programs, $programs));
        }

        self::assertSame('9:00', $models['UTC']->days[0]->items[0]->time);
        self::assertSame('do 10:30', $models['UTC']->days[0]->items[0]->until);
        self::assertSame('čt 3. 6. 9:00–10:30', $models['UTC']->details[0]->when);
        // the axis handed to the client is an instant in the event's own zone
        self::assertSame('2027-06-03T09:00:00+02:00', $models['UTC']->pages[0]->axisStart);
        self::assertSame('2027-06-03T11:00:00+02:00', $models['UTC']->pages[0]->axisEnd);
        // serialize() tells 2 from 2.0, which assertEquals() does not
        self::assertSame(serialize($models['UTC']), serialize($models['Europe/Prague']));
        self::assertSame(serialize($models['UTC']), serialize($models['America/New_York']));
    }

    // --- helpers ------------------------------------------------------------

    /** @return list<list<Card>> */
    private static function pack(array $programs): array
    {
        $segments = array_map(static fn(Programme $p): array => self::call('segments', $p)[0], $programs);

        return self::call('packTracks', $segments, self::prague('2027-06-03 00:00:00')->getTimestamp(), [], false);
    }

    private static function buildViewModel(array $all, array $mine = []): Schedule
    {
        $sections = [1 => Section::fromArray(['id' => 1, 'title' => 'Sekce', 'description' => null])];

        return self::call('buildViewModel', $sections, $all, $mine, $mine !== [], new \DateTimeImmutable());
    }

    /** A timeline page with only the key and the day activeKey() reads. */
    private static function page(string $key, string $day): TimelinePage
    {
        return new TimelinePage($key, $day, '', 0, [], '', '', []);
    }

    private static function program(int $id, string $start, string $end, string $location = 'Louka', string $name = 'Program'): Programme
    {
        return self::programme(self::row($id, $start, $end, $location, $name));
    }

    /** A programme row in the shape programs.json stores. */
    private static function row(int $id, string $start, string $end, string $location = 'Louka', string $name = 'Program'): array
    {
        return [
            'id' => $id,
            'name' => $name,
            'section' => ['id' => 1],
            'start' => ['date' => $start],
            'end' => ['date' => $end],
            'location' => $location,
        ];
    }

    private static function programme(array $row): Programme
    {
        return Programme::fromArray($row) ?? throw new \LogicException('not a programme row');
    }

    private static function prague(string $datetime): \DateTimeImmutable
    {
        return new \DateTimeImmutable($datetime, new \DateTimeZone('Europe/Prague'));
    }

    /** No two cards in one track may cover the same stretch of the axis. */
    private static function assertNoOverlap(array $tracks): void
    {
        foreach ($tracks as $index => $cards) {
            usort($cards, static fn(Card $a, Card $b): int => $a->offset <=> $b->offset);
            for ($i = 1; $i < count($cards); $i++) {
                self::assertGreaterThanOrEqual(
                    $cards[$i - 1]->offset + $cards[$i - 1]->span,
                    $cards[$i]->offset,
                    sprintf('track %d draws #%d on top of #%d', $index, $cards[$i]->id, $cards[$i - 1]->id),
                );
            }
        }
    }

    /** @return list<\App\Program\Block> the blocks of $programmes, all of one required section */
    private static function blocks(Programme ...$programmes): array
    {
        return Blocks::of(array_values($programmes), [1 => new Section(1, 'Dílny', null, true)]);
    }

    private static function countCards(array $pages): int
    {
        return count(self::cardsOf($pages));
    }

    /** @return list<Card> every card on every page */
    private static function cardsOf(array $pages): array
    {
        $cards = [];
        foreach ($pages as $page) {
            foreach ($page->rows as $row) {
                foreach ($row->tracks as $track) {
                    array_push($cards, ...$track);
                }
            }
        }

        return $cards;
    }

    private static function withTimezone(string $zone, callable $body): mixed
    {
        $previous = date_default_timezone_get();
        date_default_timezone_set($zone);

        try {
            return $body();
        } finally {
            date_default_timezone_set($previous);
        }
    }

    /** The builder class that holds each helper the tests call. */
    private const array OWNERS = [
        'segments' => TimelineBuilder::class,
        'packTracks' => TimelineBuilder::class,
        'timeRange' => Times::class,
        'whenLabel' => Times::class,
        'buildViewModel' => ScheduleBuilder::class,
        'activeKey' => ScheduleBuilder::class,
        'buildDays' => DayListBuilder::class,
        'withGaps' => DayListBuilder::class,
    ];

    private static function call(string $method, mixed ...$arguments): mixed
    {
        return (new \ReflectionMethod(self::OWNERS[$method], $method))->invoke(null, ...$arguments);
    }
}
