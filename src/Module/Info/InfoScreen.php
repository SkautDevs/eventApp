<?php

declare(strict_types=1);

namespace App\Module\Info;

use App\Auth\Authenticator;
use App\Auth\CurrentParticipant;
use App\EventConfig;
use App\Inbox\Submission;
use App\Module\Inbox\FormPage;
use App\Module\Info\View\InfoPage;
use App\Program\Audience;
use App\Program\Pending;
use App\Program\ProgramDataException;
use App\Program\ProgramProviderInterface;
use App\Program\ProgramUnavailableException;
use App\Push\MessageRepository;
use App\Push\NotificationList;
use App\Toast\Toasts;
use App\View\TemplateContext;
use Psr\Clock\ClockInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Slim\Views\Twig;

/**
 * The Nástěnka screen (templates/info.twig), for ShowAction on each of its addresses and for
 * Inbox\SendAction's refused form, with every view in it and `$view` painted: Notifikace,
 * every notification the organisers sent (not hidden on the admin page) under the day it was
 * sent, newest first; Rozcestník, the event's crisis contact, the quick links (a paired
 * reader's KissJ registration, the handbook, the event's own) and the FAQ; and with `inbox`
 * Zprávy, the message form (FormPage), filled with `$values` under `$errors`.
 *
 * A message for everyone is there for every reader; a programme message appears only to a
 * paired participant whose programmes include it (the registered ones and the auto-enrolled
 * ones, Audience::mine()), under that programme's name (a failing call just leaves those out;
 * a failing programme list leaves out the auto-enrolled ones — Nástěnka logs out only on
 * `SessionExpiredException`), and in that programme's sheet on `/programy` for everyone. A
 * role message appears only to a paired participant whose role it is, under `Pro: <label>`,
 * and a subcamp message only to one in that subcamp, under `Pro: <name> subcamp` (a failing
 * call leaves those out too). A reminder appears only while it is known to hold for the
 * reader (Pending::holding()), without such a line. A
 * session kissj no longer knows logs the reader out (Profil says why), and an outage logs
 * nobody out and is not explained here, so the list simply shows what everybody sees. A
 * toast a write left (a message sent from Zprávy) is said once, on top.
 */
final class InfoScreen
{
    public function __construct(
        private readonly EventConfig $event,
        private readonly ClockInterface $clock,
        private readonly MessageRepository $messages,
        private readonly ProgramProviderInterface $provider,
        private readonly CurrentParticipant $participant,
        private readonly Authenticator $auth,
        private readonly FormPage $form,
        private readonly Toasts $toasts,
        private readonly Twig $twig,
    ) {}

    /**
     * @param 'news'|'links'|'inbox' $view the view the address names (`inbox` only with the inbox)
     * @param list<string> $errors
     */
    public function render(ServerRequestInterface $request, ResponseInterface $response, string $view, Submission $values, array $errors): ResponseInterface
    {
        $event = $this->event;
        $now = $this->clock->now();
        $messages = $this->messages->visible($event->slug);
        // a sent message's, once; taken before the participant read, which clears a waiting
        // toast when it finds the session gone (Profil, not this page, says why)
        $toast = $this->toasts->take($request);

        // programme id => its current name, for the participant's own programmes only
        $participant = $this->participant->read()->participant;
        // null is a read that failed, or one nobody needs; all three come from one list answer
        $programmes = null;
        $sections = null;
        $window = null;
        if ($participant !== null && $event->isEnabled('programs')) {
            $programmes = self::attempt($this->provider->getPrograms(...));
            $sections = self::attempt($this->provider->getSections(...));
            $window = self::attempt($this->provider->getRegistrationWindow(...));
        }
        // without the list the auto-enrolled programmes are left out, the registered ones stay
        $own = $participant === null || $programmes === null ? $participant->programmes ?? [] : Audience::mine($programmes, $participant);
        $mine = [];
        foreach ($own as $program) {
            $mine[$program->id] = $program->name;
        }
        $pending = $participant === null ? [] : Pending::holding($participant, $programmes, $sections, $window, $now);
        // after the read, so a reader it logged out gets the login card, not the form, and no
        // link to a registration
        $identity = $this->auth->identity();
        $inbox = $event->isEnabled('inbox') ? $this->form->pane($identity, $values, $errors) : null;

        $page = new InfoPage(
            // optional: an event without content/emergency.php shows no contact
            emergency: $event->emergency(),
            groups: NotificationList::groups(NotificationList::items($messages, $mine, $now, $participant?->role, $participant?->subcamp, $pending)),
            links: $event->links(),
            registrationUrl: $identity !== null ? $event->kissjUrl : null,
            faq: $event->faq(),
            toast: $toast,
            view: $view,
            inbox: $inbox,
        );

        return $this->toasts->mark($this->twig->render($response, 'info.twig', TemplateContext::of($page)), $toast);
    }

    /**
     * What $read returns, or null when the provider fails: the page stands without it.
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
