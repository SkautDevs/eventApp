<?php

declare(strict_types=1);

namespace App\Push;

interface PushSenderInterface
{
    /**
     * @param string|null $url the page a tap on the notification opens; the service worker
     *                         only honours one inside the event's own scope
     * @param list<int>|null $participantIds null reaches every subscriber of the event, a list
     *                                       only the subscriptions of those participants
     * @param int|null $programme the programme a message is about, or null; it travels in
     *                            the payload so the open app can refresh that screen too
     * @param string|null $role the kissj role code a message goes to, or null; it only names
     *                          the send's target in telemetry (`push.target` `role`)
     * @param string|null $subcamp the kissj subcamp code a message goes to, or null; it only
     *                             names the send's target in telemetry (`push.target` `subcamp`)
     * @param string|null $pending what a reminder is about (`programmes` or `deal:<slug>`), or
     *                             null; it only names the send's target in telemetry
     *                             (`push.target` `pending`)
     *
     * @return SendResult recipients: the rows the send was addressed to; removed: rows
     *         found dead and deleted (a 404 or 410, an unusable key, a host off the
     *         allow-list, or the last of WebPushSender::MAX_FAILURES failures in a row — that
     *         one counts as failed, not removed); failed: neither delivered nor removed (a
     *         refusal other than 404/410, a timeout, a throw)
     */
    public function sendToEvent(
        string $event,
        string $title,
        string $body,
        ?string $icon = null,
        ?string $url = null,
        ?array $participantIds = null,
        ?int $programme = null,
        ?string $role = null,
        ?string $subcamp = null,
        ?string $pending = null,
    ): SendResult;

    /**
     * One notification to one stored subscription of the event — the welcome a browser gets
     * right after it subscribes, which proves the whole chain works before anything matters.
     * A row found dead (Rejected) has been deleted by the time this returns.
     */
    public function sendToSubscription(
        string $event,
        string $endpoint,
        string $title,
        string $body,
        ?string $icon = null,
        ?string $url = null,
    ): SendOutcome;
}
