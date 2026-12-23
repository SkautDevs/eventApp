<?php

declare(strict_types=1);

namespace App\Module\Admin;

use App\EventConfig;
use App\Http\FormField;
use App\Module\Admin\View\FormValues;
use App\Program\ProgramDataException;
use App\Program\ProgramProviderInterface;
use App\Program\Programme;
use App\Program\ProgramUnavailableException;
use App\Program\RoleGroup;
use App\Program\RoleLabel;
use App\Program\SubcampGroup;
use App\Push\MessageRepository;
use App\Push\PushSenderInterface;
use App\Push\SubscriptionRepository;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Log\LoggerInterface;
use Slim\Routing\RouteContext;

/**
 * POST /admin/notify: sends a notification to everyone, to one role's participants (the
 * target `role:<code>`), to one subcamp's (`subcamp:<code>`), to those a reminder holds for
 * (`pending:programmes`, `pending:deal:<slug>`) or to one programme's registered participants.
 * The form is validated, the target's participants are read, and only then is the form's
 * one-time nonce used up, so a double tap or a re-send after a 504 sends nothing (409, the
 * text handed back); a role, a subcamp or a reminder there is not is refused (422), and so is
 * a send to one while kissj cannot list them (502). The three take one path (AUDIENCES). The
 * result is flashed for the GET the 303 lands on (Post/Redirect/Get: a refresh must not send
 * it again).
 *
 * Every send needs a Podpis (log only, never in the notification) and is written to the
 * `messages` log (`App\Push\MessageRepository`, same database) **before** it is sent —
 * `begin()` stores it with NULL counts and `finish()` fills `sent`, `removed`, `failed` and
 * `unreached` (the target's participants with no subscription, null for everyone) when the send
 * returns, so a send that dies half-way still leaves the message on Informace, with `–` for
 * the counts in the admin log; the result line adds `nedoručeno: N` when anything failed and
 * `adresátů bez notifikací: N` for every send but one to everyone.
 */
final class SendAction
{
    /**
     * The targets that name a group of kissj's participants by a code (a reminder's is
     * `programmes` or `deal:<slug>`, as the message log stores it): the target's prefix
     * is the kind and `:`, and each kind says what a 502 (kissj could not list the groups)
     * and a 422 (the code is not among them) read.
     */
    private const array AUDIENCES = [
        'role' => [
            'unavailable' => 'Nepodařilo se načíst účastníky role z KissJ, nic nebylo odesláno.',
            'unknown' => 'Vybraná role neexistuje.',
        ],
        'subcamp' => [
            'unavailable' => 'Nepodařilo se načíst účastníky subcampu z KissJ, nic nebylo odesláno.',
            'unknown' => 'Vybraný subcamp neexistuje.',
        ],
        'pending' => [
            'unavailable' => 'Nepodařilo se načíst účastníky z KissJ, nic nebylo odesláno.',
            'unknown' => 'Vybrané připomenutí neexistuje.',
        ],
    ];

    public function __construct(
        private readonly EventConfig $event,
        private readonly AdminSession $admin,
        private readonly AdminPageRenderer $page,
        private readonly ProgramProviderInterface $provider,
        private readonly MessageRepository $messages,
        private readonly SubscriptionRepository $subscriptions,
        private readonly PushSenderInterface $sender,
        private readonly LoggerInterface $logger,
    ) {}

    /** @param array<string, string> $args */
    public function __invoke(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $body = (array) $request->getParsedBody();
        if (!$this->admin->isOpen() || !$this->admin->csrfMatches($body['csrf'] ?? null)) {
            return $this->page->refused($request, $response);
        }
        $values = new FormValues(
            target: self::target($body),
            title: trim(FormField::text($body, 'title')),
            body: trim(FormField::text($body, 'body')),
            signature: trim(FormField::text($body, 'signature')),
        );

        $programmesById = [];
        foreach ($this->page->programmes()[0] as $programme) {
            $programmesById[$programme->id] = $programme;
        }
        $errors = self::validate($values, $programmesById);
        if ($errors !== []) {
            return $this->page->render($request, $response->withStatus(422), errors: $errors, values: $values);
        }

        $event = $this->event;
        $base = RouteContext::fromRequest($request)->getBasePath();
        $audience = self::audience($values->target);
        $role = $audience !== null && $audience[0] === 'role' ? $audience[1] : null;
        $subcamp = $audience !== null && $audience[0] === 'subcamp' ? $audience[1] : null;
        $pending = $audience !== null && $audience[0] === 'pending' ? $audience[1] : null;
        $programme = $audience === null ? $programmesById[$values->target] ?? null : null;
        $participantIds = null;
        // a reminder's label, which only the read that found it knows
        $reminder = '';
        if ($audience !== null) {
            [$kind, $code] = $audience;
            $groups = $this->groups($request, $kind);
            if ($groups === null) {
                return $this->page->render(
                    $request,
                    $response->withStatus(502),
                    errors: [self::AUDIENCES[$kind]['unavailable']],
                    values: $values,
                );
            }
            [$reminder, $participantIds] = $groups[$code] ?? ['', null];
            if ($participantIds === null) {
                return $this->page->render(
                    $request,
                    $response->withStatus(422),
                    errors: [self::AUDIENCES[$kind]['unknown']],
                    values: $values,
                );
            }
        } elseif ($programme !== null) {
            try {
                $participantIds = $this->provider->getParticipantIdsForProgramme($programme->id);
            } catch (ProgramUnavailableException|ProgramDataException) {
                return $this->page->render(
                    $request,
                    $response->withStatus(502),
                    errors: ['Nepodařilo se načíst přihlášené z KissJ, nic nebylo odesláno.'],
                    values: $values,
                );
            }
        }

        // Consumed only now, right before the send: a form refused above keeps its nonce,
        // so only a real send attempt uses one up.
        $given = $body['nonce'] ?? null;
        if (!is_string($given) || !$this->admin->consumeNonce($given)) {
            // The form was sent already (a double tap, a retry after a timeout) or is from
            // before the session: nothing goes out, and the text comes back for a deliberate re-send.
            return $this->page->render(
                $request,
                $response->withStatus(409),
                values: $values,
                notice: 'Tento formulář už byl jednou odeslán, nebo je zastaralý, a tentokrát se nic neodeslalo. '
                    . 'Pokud zpráva v seznamu níže chybí, lze ji odeslat znovu.',
            );
        }

        // Logged before the send, so a send that dies half-way still leaves the message on
        // Informace; the counts follow when it returns. An exception is not caught: it ends in the
        // error page, and the log shows the message without counts.
        $messageId = $this->messages->begin(
            event: $event->slug,
            programmeId: $programme?->id,
            role: $role,
            subcamp: $subcamp,
            pending: $pending,
            targetLabel: match (true) {
                $role !== null => RoleLabel::of($role),
                $subcamp !== null => $this->page->subcampLabel($subcamp),
                $pending !== null => $reminder,
                $programme !== null => $programme->name,
                default => 'Všem',
            },
            title: $values->title,
            body: $values->body,
            signature: $values->signature,
        );

        $result = $this->sender->sendToEvent(
            event: $event->slug,
            title: $values->title,
            body: $values->body,
            icon: $event->assets->notificationIcon,
            url: $programme === null
                ? $base . '/informace'
                : sprintf('%s/programy#section-%d-program-%d', $base, $programme->sectionId, $programme->id),
            participantIds: $participantIds,
            programme: $programme?->id,
            role: $role,
            subcamp: $subcamp,
            pending: $pending,
        );
        $unreached = $participantIds === null
            ? null
            : count(array_diff($participantIds, $this->subscriptions->subscribedParticipantIds($event->slug)));
        $this->messages->finish($event->slug, $messageId, $result->sent, $result->removed, $result->failed, $unreached);
        // a record on stdout even with Sentry off; no participant id, no title, no body
        $this->logger->info('push.sent', [
            'event' => $event->slug,
            'sent' => $result->sent,
            'removed' => $result->removed,
            'failed' => $result->failed,
            'programme' => $programme?->id,
            'role' => $role,
            'subcamp' => $subcamp,
            'pending' => $pending === null ? null : $reminder,
        ]);

        // Post/Redirect/Get: a refresh of the result must not send the message again. The
        // next message usually comes from the same person, so only Podpis is kept.
        $this->admin->flashResult(
            ['sent' => $result->sent, 'removed' => $result->removed, 'failed' => $result->failed, 'unreached' => $unreached],
            $values->signature,
        );

        return $response
            ->withHeader('Location', RouteContext::fromRequest($request)->getRouteParser()->urlFor('admin-notify'))
            ->withStatus(303);
    }

    /**
     * @param array<int, Programme> $programmesById
     * @return list<string> one Czech line per problem
     */
    private static function validate(FormValues $values, array $programmesById): array
    {
        $errors = [];
        if ($values->title === '' || mb_strlen($values->title) > 60) {
            $errors[] = 'Titulek je povinný a smí mít nejvýš 60 znaků.';
        }
        if ($values->body === '' || mb_strlen($values->body) > 500) {
            $errors[] = 'Zpráva je povinná a smí mít nejvýš 500 znaků.';
        }
        if (!AdminPageRenderer::signatureValid($values->signature)) {
            $errors[] = AdminPageRenderer::SIGNATURE_ERROR;
        }
        // a role, a subcamp or a reminder target is checked against kissj's lists once the fields are valid
        if ($values->target !== '' && self::audience($values->target) === null && !isset($programmesById[$values->target])) {
            $errors[] = 'Vybraný program neexistuje.';
        }

        return $errors;
    }

    /**
     * The target as typed, trimmed but for a reminder's: a deal's slug is kissj's text, and may
     * end in a space.
     *
     * @param array<mixed> $body
     */
    private static function target(array $body): string
    {
        $target = FormField::text($body, 'target');

        return str_starts_with($target, 'pending:') ? $target : trim($target);
    }

    /**
     * The kind and the code of a `role:<code>`, `subcamp:<code>` or `pending:<what>` target (the
     * code '' for a bare prefix), null for any other target.
     *
     * @return array{'role'|'subcamp'|'pending', string}|null
     */
    private static function audience(string $target): ?array
    {
        foreach (array_keys(self::AUDIENCES) as $kind) {
            if (str_starts_with($target, $kind . ':')) {
                return [$kind, substr($target, strlen($kind) + 1)];
            }
        }

        return null;
    }

    /**
     * kissj's groups of one kind for this request (AdminPageRenderer reads each once per
     * request), each code with its label ('' where the caller names it from the code) and its
     * participant ids; null when they could not be read.
     *
     * @param 'role'|'subcamp'|'pending' $kind
     * @return array<string, array{string, list<int>}>|null
     */
    private function groups(ServerRequestInterface $request, string $kind): ?array
    {
        $read = match ($kind) {
            'role' => $this->page->roles($request),
            'subcamp' => $this->page->subcampGroups($request),
            'pending' => $this->page->reminders($request),
        };
        if ($read === null) {
            return null;
        }
        $byCode = [];
        foreach ($read as $group) {
            [$code, $label] = match (true) {
                $group instanceof RoleGroup => [$group->role, ''],
                $group instanceof SubcampGroup => [$group->subcamp, ''],
                default => [substr($group->value, strlen('pending:')), $group->label],
            };
            $byCode[$code] = [$label, $group->participantIds];
        }

        return $byCode;
    }
}
