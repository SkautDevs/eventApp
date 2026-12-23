<?php

declare(strict_types=1);

namespace App\Module\Home;

use App\Auth\Authenticator;
use App\Auth\CurrentParticipant;
use App\EventConfig;
use App\Module\Home\View\HomePage;
use App\Program\Audience;
use App\Program\Pending;
use App\Program\ProgramDataException;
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
use Slim\Routing\RouteContext;
use Slim\Views\Twig;

/**
 * GET / (Domů), built by HomeModel from the event's dates and by Checklist from what is
 * still open for the reader. Every provider read is best effort: a `SessionExpiredException`
 * logs the reader out and this very page carries the toast that says why, an outage only
 * leaves its part out, and a logged-out reader needs none. The participant is read once, for
 * their registration, their programmes, and the role and subcamp that pick the messages they
 * see; a reminder is one of them only while it is known to hold (Pending::holding()).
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
        private readonly Twig $twig,
    ) {}

    /** @param array<string, string> $args */
    public function __invoke(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $event = $this->event;
        $now = $this->clock->now();
        $before = HomeModel::phase($event, $now) === 'before';
        $hasPrograms = $event->isEnabled('programs');

        $read = $this->participant->read();
        $reader = $read->participant;
        // this very page renders logged out, so it says why itself
        $toast = $read->gone ? $this->toasts->gone() : null;

        // null is a read that failed, or one nobody needs
        $programmes = null;
        $sections = null;
        $window = null;
        if ($hasPrograms && $reader !== null) {
            $programmes = self::attempt($this->provider->getPrograms(...));
            $sections = self::attempt($this->provider->getSections(...));
            $window = self::attempt($this->provider->getRegistrationWindow(...));
        }

        $mine = [];
        if ($hasPrograms && $reader !== null) {
            // without the list the auto-enrolled programmes are left out, the registered ones stay
            $mine = $programmes === null ? $reader->programmes : Audience::mine($programmes, $reader);
        }

        // the notifications this reader may see, newest first
        $items = [];
        if ($event->isEnabled('info')) {
            $names = [];
            foreach ($mine as $programme) {
                $names[$programme->id] = $programme->name;
            }
            $items = NotificationList::items(
                $this->messages->visible($event->slug),
                $names,
                $now,
                $reader?->role,
                $reader?->subcamp,
                $reader === null ? [] : Pending::holding($reader, $programmes, $sections, $window, $now),
            );
        }

        // whether the programmes to pick are known: with a read missing nothing is said about them
        $known = $programmes !== null && $sections !== null && $window !== null;
        $routes = RouteContext::fromRequest($request)->getRouteParser();
        $checklist = Checklist::build(
            // asked after the read, which may have logged the reader out
            paired: $this->auth->isLogged(),
            reader: $reader,
            blocks: $known ? Pending::blocksFor($reader, $programmes, $sections, $now) : [],
            window: $window ?? new RegistrationWindow(null, null),
            now: $now,
            kissjUrl: $event->kissjUrl,
            profileUrl: $routes->urlFor('profile'),
            choiceUrl: $hasPrograms ? $routes->urlFor('programs-choice') : null,
        );
        // from the start only what is open is shown; and "everything is done" is never said
        // while the programmes could not be read
        if ($checklist !== null && $checklist->done && (!$before || ($hasPrograms && !$known))) {
            $checklist = null;
        }

        $page = new HomePage(
            links: $event->links(),
            home: HomeModel::build($event, $items, $mine, $sections ?? [], $now),
            checklist: $checklist,
            latest: $before ? $items[0] ?? null : null,
            toast: $toast,
        );

        return $this->toasts->mark($this->twig->render($response, 'homepage.twig', TemplateContext::of($page)), $toast);
    }

    /**
     * What $read returns, or null when the provider fails: the homepage renders whatever it says.
     *
     * @template T
     * @param callable(): T $read
     * @return T|null
     */
    private static function attempt(callable $read): mixed
    {
        try {
            return $read();
        } catch (ProgramUnavailableException|ProgramDataException) {
            return null;
        }
    }
}
