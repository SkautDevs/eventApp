<?php

declare(strict_types=1);

namespace App\Module\Admin;

use App\EventConfig;
use App\Http\FormField;
use App\Inbox\InboxMessage;
use App\Inbox\InboxRepository;
use App\Inbox\Kind;
use App\Module\Admin\View\AdminPage;
use App\Module\Admin\View\FormValues;
use App\Module\Admin\View\InboxSection;
use App\Module\Admin\View\NotifyResult;
use App\Module\Admin\View\ProgrammeGroup;
use App\Module\Admin\View\ProgrammeOption;
use App\Module\Admin\View\ReachRow;
use App\Module\Admin\View\ReminderTarget;
use App\Module\Admin\View\RoleOption;
use App\Module\Admin\View\SubcampOption;
use App\Program\Block;
use App\Program\Blocks;
use App\Program\Pending;
use App\Program\ProgramDataException;
use App\Program\ProgramProviderInterface;
use App\Program\Programme;
use App\Program\ProgramUnavailableException;
use App\Program\RoleGroup;
use App\Program\RoleLabel;
use App\Program\SubcampGroup;
use App\Push\MessageRepository;
use App\Push\SubscriptionRepository;
use App\Time\Zone;
use App\View\TemplateContext;
use Psr\Clock\ClockInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Slim\Views\Twig;

/**
 * The admin page as the admin actions render it (View\AdminPage): the send form (with a
 * fresh one-time nonce), the result a send flashed, the Dosah table, the roles, the
 * subcamps, the reminders and the programme picker grouped by day, the participants' messages for an
 * event with `inbox` (View\InboxSection), and the message log fifty to a page; and the 403
 * page of a refused POST, which hands back what was typed.
 */
final class AdminPageRenderer
{
    /** The message log's page size. */
    private const int LOG_PAGE = 50;

    /** The page size of the handled participants' messages, paged by `inbox`. */
    public const int INBOX_PAGE = 20;

    private const string PROGRAMMES_TARGET = 'pending:programmes';

    private const string PROGRAMMES_LABEL = 'Nemají vybrané programy';

    /** a deal's slug follows */
    private const string DEAL_TARGET = 'pending:deal:';

    /** the deal's name follows */
    private const string DEAL_LABEL = 'Nemají hotové: ';

    public const string SIGNATURE_ERROR = 'Podpis je povinný a smí mít nejvýš 40 znaků.';

    /**
     * roles() per request: a send and the page it re-renders ask kissj once between them.
     * Keyed by the request object, so it ends with the request in a long-lived app too.
     *
     * @var \WeakMap<ServerRequestInterface, array{roles: list<RoleGroup>|null}>
     */
    private readonly \WeakMap $roleReads;

    /**
     * subcampGroups() per request, as roles(): one subcamp read per render at most.
     *
     * @var \WeakMap<ServerRequestInterface, array{subcamps: list<SubcampGroup>|null}>
     */
    private readonly \WeakMap $subcampReads;

    /**
     * reminders() per request, as roles(): one read of the deals and of the enrolments at most.
     *
     * @var \WeakMap<ServerRequestInterface, array{reminders: list<ReminderTarget>|null}>
     */
    private readonly \WeakMap $reminderReads;

    public function __construct(
        private readonly EventConfig $event,
        private readonly AdminSession $admin,
        private readonly MessageRepository $messages,
        private readonly InboxRepository $inbox,
        private readonly SubscriptionRepository $subscriptions,
        private readonly ProgramProviderInterface $provider,
        private readonly Twig $twig,
        private readonly ClockInterface $clock,
    ) {
        $this->roleReads = new \WeakMap();
        $this->subcampReads = new \WeakMap();
        $this->reminderReads = new \WeakMap();
    }

    /**
     * The admin page; a caller states the errors, the values typed and a notice, a fresh
     * form has none of them and keeps only the Podpis a send flashed.
     *
     * @param list<string> $errors
     */
    public function render(
        ServerRequestInterface $request,
        ResponseInterface $response,
        array $errors = [],
        ?FormValues $values = null,
        ?string $notice = null,
    ): ResponseInterface {
        $slug = $this->event->slug;
        $params = $request->getMethod() === 'GET' ? $request->getQueryParams() : (array) $request->getParsedBody();
        $page = max(1, FormField::int($params, 'page', 1));
        [$programmes, $unavailable] = $this->programmes();
        $roles = $this->roles($request);
        $subcamps = $this->subcampGroups($request);
        $reminders = $this->reminders($request) ?? [];
        // the names only when there is a subcamp to name, a row or a refused target
        $names = ($subcamps ?? []) !== [] || str_starts_with($values->target ?? '', 'subcamp:') ? $this->subcampNames() : [];

        // the result of a send is flashed by the POST and shown once, on the GET it redirects to
        $flash = $request->getMethod() === 'GET' ? $this->admin->takeResult() : null;
        $result = $flash['result'] ?? null;

        $nonce = $this->admin->issueNonce();
        $values ??= new FormValues('', '', '', $flash === null ? '' : FormField::text($flash, 'signature'));

        $view = new AdminPage(
            csrf: $this->admin->csrf(),
            nonce: $nonce,
            notice: $notice,
            result: is_array($result) ? NotifyResult::fromArray($result) : null,
            errors: $errors,
            values: $values,
            reach: $this->reach($roles, $subcamps ?? [], $names, $reminders),
            roles: self::roleOptions($roles ?? [], $values->target),
            subcamps: $this->subcampOptions($subcamps ?? [], $names, $values->target),
            reminders: self::reminderOptions($reminders, $values->target),
            groups: self::programmeOptions($programmes, $this->clock->now()->setTimezone(Zone::prague())),
            hasOpenProgramme: array_any($programmes, static fn(Programme $programme): bool => $programme->open),
            programmesUnavailable: $unavailable,
            log: $this->messages->page($slug, $page, self::LOG_PAGE),
            page: $page,
            hasOlder: $this->messages->count($slug) > $page * self::LOG_PAGE,
            inbox: $this->event->isEnabled('inbox') ? $this->inboxSection($params) : null,
        );

        return $this->twig->render($response, 'admin-notify.twig', TemplateContext::of($view));
    }

    /**
     * A refused POST (the day is up, or the CSRF token no longer matches) says so in words
     * and hands back what was typed, because Back cannot: the admin page is no-store, and
     * its GET is refused for the same reason. The hide/show forms and the inbox's forms carry
     * no text to return.
     */
    public function refused(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $body = (array) $request->getParsedBody();
        $echo = [];
        foreach (['title', 'body'] as $field) {
            if (is_string($body[$field] ?? null) && trim($body[$field]) !== '') {
                $echo[$field] = $body[$field];
            }
        }

        return $this->twig->render($response->withStatus(403), 'admin-expired.twig', ['message' => $echo]);
    }

    /**
     * The event's programmes for the picker; a provider outage leaves only "everyone".
     *
     * @return array{0: list<Programme>, 1: bool} the programmes, and whether they could not be read
     */
    public function programmes(): array
    {
        try {
            return [$this->provider->getPrograms(), false];
        } catch (ProgramUnavailableException|ProgramDataException) {
            return [[], true];
        }
    }

    /**
     * The event's roles for Komu and the Dosah table; never cached across requests, so the
     * page always counts kissj's current lists, but read once per request: the page a role
     * send re-renders after kissj failed reuses that failure instead of waiting for another
     * timeout. An outage leaves no roles and the reach of `Všem` unknown.
     *
     * @return list<RoleGroup>|null null when the roles could not be read
     */
    public function roles(ServerRequestInterface $request): ?array
    {
        if (!isset($this->roleReads[$request])) {
            try {
                $roles = $this->provider->getRoles();
            } catch (ProgramUnavailableException|ProgramDataException) {
                $roles = null;
            }
            $this->roleReads[$request] = ['roles' => $roles];
        }

        return $this->roleReads[$request]['roles'];
    }

    /**
     * The event's subcamp groups for Komu and the Dosah table, read as roles() reads the
     * roles: never cached across requests, once per request. An outage, or a kissj before
     * contract 4.2 (its 404), leaves no subcamps, and the page says nothing of them.
     *
     * @return list<SubcampGroup>|null null when the subcamps could not be read
     */
    public function subcampGroups(ServerRequestInterface $request): ?array
    {
        if (!isset($this->subcampReads[$request])) {
            try {
                $subcamps = $this->provider->getSubcampGroups();
            } catch (ProgramUnavailableException|ProgramDataException) {
                $subcamps = null;
            }
            $this->subcampReads[$request] = ['subcamps' => $subcamps];
        }

        return $this->subcampReads[$request]['subcamps'];
    }

    /**
     * The reminders for Komu and the Dosah table, each with the participants it holds for: those
     * with programmes to pick, on an event with a required block and only while its registration
     * window is ahead or open (Pending::canStillPick()), and those with a deal unfinished, one
     * target per deal, one that everybody has finished included. Read as roles() reads the roles:
     * never cached across requests, once per request. The enrolments are not asked for when
     * nobody could pick.
     *
     * @return list<ReminderTarget>|null null when a read failed: then none is offered
     */
    public function reminders(ServerRequestInterface $request): ?array
    {
        if (!isset($this->reminderReads[$request])) {
            try {
                $reminders = [...$this->programmeReminder(), ...$this->dealReminders()];
            } catch (ProgramUnavailableException|ProgramDataException) {
                $reminders = null;
            }
            $this->reminderReads[$request] = ['reminders' => $reminders];
        }

        return $this->reminderReads[$request]['reminders'];
    }

    /**
     * @return list<ReminderTarget> one or none
     * @throws ProgramUnavailableException|ProgramDataException when the provider fails
     */
    private function programmeReminder(): array
    {
        $now = $this->clock->now();
        if (!$this->event->isEnabled('programs') || !Pending::canStillPick($this->provider->getRegistrationWindow(), $now)) {
            return [];
        }
        $programmes = $this->provider->getPrograms();
        $sections = $this->provider->getSections();
        if (!array_any(Blocks::of($programmes, $sections), static fn(Block $block): bool => $block->required)) {
            return [];
        }

        return [new ReminderTarget(
            self::PROGRAMMES_TARGET,
            self::PROGRAMMES_LABEL,
            Pending::participantsMissingProgrammes($this->provider->getEnrolments(), $programmes, $sections, $now),
        )];
    }

    /**
     * @return list<ReminderTarget> in kissj's order
     * @throws ProgramUnavailableException|ProgramDataException when the provider fails
     */
    private function dealReminders(): array
    {
        $reminders = [];
        foreach ($this->provider->getPendingDeals() as $deal) {
            $reminders[] = new ReminderTarget(self::DEAL_TARGET . $deal->slug, self::DEAL_LABEL . $deal->name, $deal->participantIds);
        }

        return $reminders;
    }

    /**
     * The reminders for Komu. A refused reminder keeps its target, as a refused role send does
     * (roleOptions()), under its label as far as the value tells it: a deal by its slug, and
     * what names no reminder at all as typed.
     *
     * @param list<ReminderTarget> $reminders
     * @return list<ReminderTarget>
     */
    private static function reminderOptions(array $reminders, string $target): array
    {
        if (!str_starts_with($target, 'pending:') || in_array($target, array_column($reminders, 'value'), true)) {
            return $reminders;
        }
        $label = match (true) {
            $target === self::PROGRAMMES_TARGET => self::PROGRAMMES_LABEL,
            str_starts_with($target, self::DEAL_TARGET) && $target !== self::DEAL_TARGET => self::DEAL_LABEL . substr($target, strlen(self::DEAL_TARGET)),
            default => $target,
        };

        return [...$reminders, new ReminderTarget($target, $label, [])];
    }

    /**
     * `<name> subcamp`, as Dosah, Komu and the message log name a subcamp: the name from
     * the programme list (contract 4.3), or the code when the list does not name it or
     * cannot be read.
     *
     * @param array<string, string>|null $names getSubcampNames(); null reads them
     */
    public function subcampLabel(string $code, ?array $names = null): string
    {
        $names ??= $this->subcampNames();

        return ($names[$code] ?? $code) . ' subcamp';
    }

    /**
     * The subcamp names, best effort: a failure names every subcamp by its code.
     *
     * @return array<string, string>
     */
    private function subcampNames(): array
    {
        try {
            return $this->provider->getSubcampNames();
        } catch (ProgramUnavailableException|ProgramDataException) {
            return [];
        }
    }

    /**
     * The subcamps for Komu, in kissj's order, after the roles. A refused subcamp send keeps
     * its target, as a refused role send does (roleOptions()): a subcamp kissj could not
     * list just now is offered after them and stays selected.
     *
     * @param list<SubcampGroup> $subcamps
     * @param array<string, string> $names
     * @return list<SubcampOption>
     */
    private function subcampOptions(array $subcamps, array $names, string $target): array
    {
        $options = [];
        foreach ($subcamps as $group) {
            $options[] = new SubcampOption('subcamp:' . $group->subcamp, $this->subcampLabel($group->subcamp, $names));
        }
        if (str_starts_with($target, 'subcamp:') && !in_array($target, array_column($options, 'value'), true)) {
            $code = substr($target, strlen('subcamp:'));
            // a bare `subcamp:` has no label of its own: it shows as typed
            $options[] = new SubcampOption($target, $code === '' ? $target : $this->subcampLabel($code, $names));
        }

        return $options;
    }

    /**
     * The roles for Komu, in kissj's order. A refused role send keeps its target: a role
     * kissj could not list just now (an outage, or a role gone since the page was opened)
     * is offered after them and stays selected, so a retry cannot fall back to `Všem` and
     * reach every subscriber. A fresh form, with no role typed, offers only kissj's roles.
     *
     * @param list<RoleGroup> $roles
     * @return list<RoleOption>
     */
    private static function roleOptions(array $roles, string $target): array
    {
        $options = [];
        foreach ($roles as $group) {
            $options[] = new RoleOption('role:' . $group->role, RoleLabel::of($group->role));
        }
        if (str_starts_with($target, 'role:') && !in_array($target, array_column($options, 'value'), true)) {
            $code = substr($target, strlen('role:'));
            // a bare `role:` has no label of its own: it shows as typed
            $options[] = new RoleOption($target, $code === '' ? $target : RoleLabel::of($code));
        }

        return $options;
    }

    /**
     * The Dosah table: `Všem` first, then each role in kissj's order, then each subcamp in
     * kissj's order, then each reminder. A role's, a subcamp's or a reminder's participants are its ids and its
     * subscribed ones those of them with a subscription; `Všem` has the sum over the roles
     * (unknown without roles; the rest is not added, it is the same participants again),
     * every participant with a subscription, and the subscriptions saved by no logged-in
     * participant.
     *
     * @param list<RoleGroup>|null $roles
     * @param list<SubcampGroup> $subcamps
     * @param array<string, string> $names
     * @param list<ReminderTarget> $reminders
     * @return list<ReachRow>
     */
    private function reach(?array $roles, array $subcamps, array $names, array $reminders): array
    {
        $slug = $this->event->slug;
        $subscribed = $this->subscriptions->subscribedParticipantIds($slug);
        $rows = [];
        $participants = 0;
        foreach ($roles ?? [] as $group) {
            $participants += count($group->participantIds);
            $rows[] = new ReachRow(
                RoleLabel::of($group->role),
                count($group->participantIds),
                count(array_intersect($group->participantIds, $subscribed)),
                0,
            );
        }
        $everyone = new ReachRow(
            'Všem',
            $rows === [] ? null : $participants,
            count($subscribed),
            $this->subscriptions->countUnpaired($slug),
        );

        $subcampRows = [];
        foreach ($subcamps as $group) {
            $subcampRows[] = new ReachRow(
                $this->subcampLabel($group->subcamp, $names),
                count($group->participantIds),
                count(array_intersect($group->participantIds, $subscribed)),
                0,
            );
        }

        $reminderRows = [];
        foreach ($reminders as $reminder) {
            $reminderRows[] = new ReachRow(
                $reminder->label,
                count($reminder->participantIds),
                count(array_intersect($reminder->participantIds, $subscribed)),
                0,
            );
        }

        return [$everyone, ...$rows, ...$subcampRows, ...$reminderRows];
    }

    /** Podpis: required, at most 40 characters. */
    public static function signatureValid(string $signature): bool
    {
        return $signature !== '' && mb_strlen($signature) <= 40;
    }

    /**
     * The participants' messages: every unhandled one by kind, and the page of handled ones
     * that `inbox` names (at most the last page there is), which starts open when the
     * parameter was given.
     *
     * @param array<mixed> $params the request's query, or a re-rendered form's fields
     */
    private function inboxSection(array $params): InboxSection
    {
        $slug = $this->event->slug;
        $unhandled = $this->inbox->unhandled($slug);
        $handledCount = $this->inbox->countHandled($slug);
        // an action keeps `inbox`, so deleting or returning the last message of the last page
        // would land on a page past the end: the last page that exists is shown instead
        $lastPage = max(1, intdiv($handledCount + self::INBOX_PAGE - 1, self::INBOX_PAGE));
        $page = min(max(1, FormField::int($params, 'inbox', 1)), $lastPage);
        $ofKind = static fn(Kind $kind): array => array_values(
            array_filter($unhandled, static fn(InboxMessage $message): bool => $message->kind === $kind),
        );

        return new InboxSection(
            help: $ofKind(Kind::Help),
            ideas: $ofKind(Kind::Idea),
            unhandled: count($unhandled),
            handled: $this->inbox->handledPage($slug, $page, self::INBOX_PAGE),
            handledCount: $handledCount,
            handledPage: $page,
            hasOlderHandled: $handledCount > $page * self::INBOX_PAGE,
            open: array_key_exists('inbox', $params),
        );
    }

    /**
     * One group per calendar day, programmes in start order — compared as the stored
     * `Y-m-d H:i:s` strings, so a programme without a start ('') comes first, and listed
     * under $now's day at $now's time. The group carries its first programme's start so
     * the template can name the day with the dateToCzechDayName filter. The place follows
     * a dash when there is one, untrimmed, and `(bez zápisu)` ends an open programme's label.
     *
     * @param list<Programme> $programs
     * @return list<ProgrammeGroup>
     */
    private static function programmeOptions(array $programs, \DateTimeImmutable $now): array
    {
        $order = static fn(Programme $programme): array => [$programme->start?->format('Y-m-d H:i:s') ?? '', $programme->id];
        usort($programs, static fn(Programme $a, Programme $b): int => $order($a) <=> $order($b));

        $starts = [];
        $options = [];
        foreach ($programs as $programme) {
            $start = $programme->start ?? $now;
            $day = $start->format('Y-m-d');
            $starts[$day] ??= $start;
            $options[$day][] = new ProgrammeOption(
                $programme->id,
                $start->format('H:i') . ' ' . $programme->name
                    . ($programme->location !== null ? ' – ' . $programme->location : '')
                    . ($programme->open ? ' (bez zápisu)' : ''),
            );
        }

        $groups = [];
        foreach ($starts as $day => $start) {
            $groups[] = new ProgrammeGroup($start, $start->format('j. n.'), $options[$day]);
        }

        return $groups;
    }
}
