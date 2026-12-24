<?php

declare(strict_types=1);

namespace App\Module\Programs;

use App\Auth\Authenticator;
use App\Auth\CurrentParticipant;
use App\EventConfig;
use App\Http\ScreenMiddleware;
use App\Module\Map\PlaceLinks;
use App\Module\Programs\View\ProgramsPage;
use App\Module\Programs\View\Sheet;
use App\Module\Programs\View\SheetMessage;
use App\Module\Programs\View\TimelinePage;
use App\Program\Audience;
use App\Program\Blocks;
use App\Program\Pending;
use App\Program\Place;
use App\Program\ProgramDataException;
use App\Program\Programme;
use App\Program\ProgramProviderInterface;
use App\Program\ProgramUnavailableException;
use App\Program\RegistrationWindow;
use App\Push\MessageRepository;
use App\Push\NotificationList;
use App\Toast\Toasts;
use App\View\TemplateContext;
use Psr\Clock\ClockInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Slim\Interfaces\RouteParserInterface;
use Slim\Routing\RouteContext;
use Slim\Views\Twig;

/**
 * GET /programy and its four view addresses: the views of the programme
 * (ScheduleBuilder), the one the route's `view` argument names painted first, or on the
 * screen's own address the default (DefaultView), the timeline on the page the query `den`
 * names (a day chip's link) or today's, Výběr's blocks (ChoiceBuilder), the free places
 * there and in the sheets, every sheet with its footer (SheetBuilder::footer()), the organisers' messages about it, its
 * pin to the place on Místa (placeHref()) and its `Pro` fact (SheetBuilder::audience()),
 * and the toast a register, unregister or swap left.
 * The paired reader's own programmes are read best effort: a session kissj no longer
 * knows logs the reader out, and this very page says why; an outage leaves a notice.
 * A paired reader whose participant was read sees only the programmes offered to them
 * (Audience); everyone else sees every programme. Their own programmes are the session's
 * records, but for one that the programme list says is open: a session entry of the release
 * before does not say it. Moje has a gap for each required block they have yet to pick in
 * while the window is ahead or open: the blocks Domů counts (Pending::unpicked()), so of the
 * list before it is narrowed to what Program shows them.
 */
final class ShowAction
{
    public function __construct(
        private readonly EventConfig $event,
        private readonly ClockInterface $clock,
        private readonly ProgramProviderInterface $provider,
        private readonly CurrentParticipant $participant,
        private readonly Authenticator $auth,
        private readonly Toasts $toasts,
        private readonly MessageRepository $messages,
        private readonly PlaceLinks $placeLinks,
        private readonly Twig $twig,
    ) {}

    /** @param array<string, string> $args */
    public function __invoke(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $provider = $this->provider;
        $toasts = $this->toasts;
        $now = $this->clock->now();
        // Both provider calls can fail in the same request — kissj being down is
        // exactly when they do — so the notices accumulate and the template renders
        // them as one line.
        $notices = [];
        // only a list that was actually read can say "not registered" or "nothing yet"
        $mineRead = false;
        $toast = null;

        $read = $this->participant->read();
        $mine = $read->participant->programmes ?? [];
        if ($read->participant !== null) {
            $mineRead = true;
        } elseif ($read->gone) {
            // kissj no longer knows the device session: logged out, as on Domů, and
            // this very page renders logged out, so it says why itself
            $toast = $toasts->gone();
        } elseif ($read->unavailable) {
            // never arrived, or arrived as something that is not programme data —
            // the reader is told the same thing either way
            $notices[] = 'Osobní program se nepodařilo načíst.';
        }

        $all = [];
        $sections = [];
        // no list at all, not even a stale one: the template then says so instead of "no programme"
        $unavailable = false;
        try {
            $all = $provider->getPrograms();
            $sections = $provider->getSections();
        } catch (ProgramUnavailableException|ProgramDataException) {
            $notices[] = 'Programy se nepodařilo načíst, zkus to prosím později.';
            $unavailable = true;
        }

        // the event's blocks, so before the list is narrowed to one reader
        $hasChoice = DefaultView::hasChoice($all, $sections);
        $defaultView = DefaultView::of($this->event, $hasChoice, $now);

        // only what is offered to the reader's role and subcamp, and their own programmes;
        // a reader who is not paired, or whose participant could not be read, sees everything
        $everything = $all;
        $all = Audience::filter($all, $read->participant);
        $byId = array_column(Programme::withUniqueIds($all), null, 'id');
        if ($read->participant !== null) {
            $mine = array_map(
                static fn(Programme $held): Programme => ($byId[$held->id] ?? null)?->open === true ? $byId[$held->id] : $held,
                Audience::mine($all, $read->participant),
            );
        }

        $schedule = ScheduleBuilder::buildViewModel($sections, $all, $mine, $mineRead, $now);

        // the window decides the footer of every sheet but an open programme's; read only when
        // there is a sheet, and a window that cannot be read leaves them empty rather than guessing
        $window = null;
        if ($schedule->details !== []) {
            try {
                $window = $provider->getRegistrationWindow();
            } catch (ProgramUnavailableException|ProgramDataException) {
                $window = null;
            }
        }

        // the organisers' messages about a programme are in its sheet, for everybody
        $messages = [];
        foreach ($this->messages->visible($this->event->slug) as $message) {
            if ($message->programmeId !== null) {
                $sentAt = NotificationList::sentAt($message->sentAt);
                $messages[$message->programmeId][] = new SheetMessage(
                    when: $sentAt === null ? $message->sentAt : NotificationList::relative($sentAt, $now),
                    // the instant www/js/ui/reltime.js redraws `when` from on the device clock
                    at: $sentAt?->format(\DATE_ATOM),
                    title: $message->title,
                    body: $message->body,
                );
            }
        }
        // the places a sheet's pin can lead to, read only when Místa could show one; they
        // are an extra, so a failure leaves every place as text and says nothing
        $places = [];
        if ($schedule->details !== [] && $this->placeLinks->possible()) {
            try {
                $places = $provider->getPlaces();
            } catch (ProgramUnavailableException|ProgramDataException) {
                $places = [];
            }
        }
        // the subcamp names, read only when a sheet names subcamps; a failure shows the codes
        $subcampNames = [];
        if (array_any($schedule->details, static fn(Sheet $detail): bool => $detail->targetSubcamps !== [])) {
            try {
                $subcampNames = $provider->getSubcampNames();
            } catch (ProgramUnavailableException|ProgramDataException) {
                $subcampNames = [];
            }
        }
        $routes = RouteContext::fromRequest($request)->getRouteParser();

        // asked after the read, which may have logged the reader out
        $paired = $this->auth->isLogged();

        // Výběr: the blocks of what the reader is shown, so none for a reader offered none
        $blocks = $hasChoice ? Blocks::of(Programme::withUniqueIds($all), $sections) : [];
        $days = $schedule->days;
        if ($paired && $read->participant !== null && $window !== null && Pending::canStillPick($window, $now)) {
            $unpicked = Pending::unpicked($read->participant, Pending::blocksFor($read->participant, $everything, $sections, $now));
            $days = DayListBuilder::withGaps($days, $unpicked, $routes->urlFor('programs-choice'), $blocks);
        }
        // the free places, for Výběr and the sheets, never an old answer: a failure (or kissj
        // marked down) shows none. An auto-enrolled or open programme has no places to read
        $occupancy = [];
        if (array_any($schedule->details, static fn(Sheet $detail): bool => !$detail->preregistered && !$detail->open)) {
            try {
                $occupancy = $provider->getOccupancy();
            } catch (ProgramUnavailableException|ProgramDataException) {
                $occupancy = [];
            }
        }
        $address = ScreenMiddleware::pageAddress($request);
        $choice = ChoiceBuilder::build(
            $blocks,
            $sections,
            array_map(static fn(Programme $programme): int => $programme->id, $mine),
            $mineRead,
            $window === null || Pending::canStillPick($window, $now),
            $now,
            $occupancy,
            // the sheet's hash on this address, as a Seznam row's link has it
            static fn(Programme $programme): string => sprintf('%s#section-%d-program-%d', $address, $programme->sectionId, $programme->id),
        );
        $details = [];
        foreach ($schedule->details as $detail) {
            $details[] = $detail->completed(
                $messages[$detail->id] ?? [],
                $window === null && $paired && !$detail->open
                    ? null
                    : SheetBuilder::footer($detail, $paired, $mineRead, $window ?? new RegistrationWindow(null, null), $now, isset($byId[$detail->id]) ? SheetBuilder::swapFrom($byId[$detail->id], $mine) : []),
                $this->placeHref($detail, $places, $routes),
                SheetBuilder::audience($detail->targetSubcamps, $subcampNames),
                $detail->open ? null : ChoiceBuilder::places($occupancy[$detail->id] ?? null),
            );
        }

        // what a register, unregister or swap said, on the page or fragment it lands on; taken after
        // the reads, so a render that fails or is given up on while kissj answers leaves it
        $toast ??= $toasts->take($request);

        $page = new ProgramsPage(
            view: self::view($args, $defaultView, $hasChoice),
            defaultView: $defaultView,
            hasChoice: $hasChoice,
            eventStart: DefaultView::eventStart($this->event),
            choice: $choice,
            choiceNotice: $paired && $window !== null ? SheetBuilder::closedWindow($window, $now)?->line : null,
            pages: $schedule->pages,
            activePage: self::pageOf($request, $schedule->pages) ?? $schedule->activePage,
            overview: $schedule->overview,
            activeOverview: $schedule->activeOverview,
            days: $days,
            // The personal list is one continuous scroll over the whole event, so the
            // day its strip opens on is the day at the top of that scroll, the first,
            // and not today. The timeline still opens on today, because it pages.
            activeDay: ($days[0] ?? null)?->key,
            details: $details,
            notice: $notices === [] ? null : implode(' ', $notices),
            programmesUnavailable: $unavailable,
            isLogged: $paired,
            mineRead: $mineRead,
            toast: $toast,
        );

        return $toasts->mark($this->twig->render($response, 'programs.twig', TemplateContext::of($page)), $toast);
    }

    /**
     * The sheet's pin: Místa on the sheet's place, `?misto=<id>` for its marker or the
     * centred map and `#misto-<id>` for the scroll to the marker without a script. Only a
     * sheet that prints a location and names a place Místa can show (PlaceLinks::route())
     * has one; any other is null and Kde stays text.
     *
     * @param array<int, Place> $places keyed by id
     */
    private function placeHref(Sheet $detail, array $places, RouteParserInterface $routes): ?string
    {
        $place = $detail->placeId === null ? null : $places[$detail->placeId] ?? null;
        if ($place === null || $detail->location === null) {
            return null;
        }
        $route = $this->placeLinks->route($place);
        if ($route === null) {
            return null;
        }

        return $routes->urlFor($route) . '?misto=' . $place->id . '#misto-' . $place->id;
    }

    /**
     * The timeline page the query `den` names: a Harmonogram chip's link without JavaScript
     * (`?den=20260712`). Only an eight-digit date whose page exists counts; anything else,
     * an array included, is null and leaves today's rule (ScheduleBuilder) in charge.
     *
     * @param list<TimelinePage> $pages
     */
    private static function pageOf(ServerRequestInterface $request, array $pages): ?string
    {
        $den = $request->getQueryParams()['den'] ?? null;
        if (!\is_string($den) || preg_match('/^\d{8}$/', $den) !== 1) {
            return null;
        }
        foreach ($pages as $page) {
            if ($page->key === 'page-' . $den) {
                return $page->key;
            }
        }

        return null;
    }

    /**
     * The view the route names (ProgramsModule); the default for the screen's own route,
     * which names none, and for Výběr on an event without blocks.
     *
     * @param array<string, string> $args
     * @param 'choice'|'timeline' $default
     * @return 'overview'|'timeline'|'choice'|'list'
     */
    private static function view(array $args, string $default, bool $hasChoice): string
    {
        $view = $args['view'] ?? null;

        return match ($view) {
            'overview', 'timeline', 'list' => $view,
            'choice' => $hasChoice ? $view : $default,
            default => $default,
        };
    }
}
