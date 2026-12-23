<?php

declare(strict_types=1);

namespace App\Telemetry;

use Sentry\Breadcrumb;
use Sentry\Event;

/**
 * Takes this app's secrets out of every event before it leaves: the admin token in a
 * URL (old links still carry it), the one-time login token of /prihlaseni (`kod` in its URL,
 * the whole body of its POST), a token in a form body, a whole push
 * subscribe body (endpoint and keys together are the credential to push to a device),
 * a whole admin form (the message, its Podpis and the CSRF token), a whole participant's
 * message to the organisers (its text and contact: any body sent to a path that ends in
 * /zpravy, the send being POST /informace/zpravy), the Authorization and Cookie headers,
 * and every stack frame's vars (its arguments: a session token or a device code is one).
 * The exception message is never touched — nothing secret is put there in the first place.
 */
final class Scrubber
{
    public const string REDACTED = '<redacted>';

    public const string SUBSCRIPTION_REDACTED = '<subscription redacted>';

    public const string ADMIN_REDACTED = '<admin form redacted>';

    public const string MESSAGE_REDACTED = '<message redacted>';

    public const string LOGIN_REDACTED = '<login redacted>';

    private const array BODY_FIELDS = ['token'];

    private const array HEADERS = ['authorization', 'cookie'];

    public static function scrub(Event $event): Event
    {
        $transaction = $event->getTransaction();
        if ($transaction !== null) {
            $event->setTransaction(self::redact($transaction));
        }

        $request = $event->getRequest();
        if ($request !== []) {
            foreach (['url', 'query_string'] as $key) {
                if (is_string($request[$key] ?? null)) {
                    $request[$key] = self::redact($request[$key]);
                }
            }

            $path = is_string($request['url'] ?? null) ? (string) parse_url($request['url'], \PHP_URL_PATH) : '';
            if (array_key_exists('data', $request) && str_ends_with($path, '/push/subscribe')) {
                $request['data'] = self::SUBSCRIPTION_REDACTED;
            } elseif (array_key_exists('data', $request) && str_contains($path, '/admin/')) {
                $request['data'] = self::ADMIN_REDACTED;
            } elseif (array_key_exists('data', $request) && str_ends_with(rtrim($path, '/'), '/zpravy')) {
                $request['data'] = self::MESSAGE_REDACTED;
            } elseif (array_key_exists('data', $request) && str_ends_with(rtrim($path, '/'), '/prihlaseni')) {
                $request['data'] = self::LOGIN_REDACTED;
            } elseif (is_array($request['data'] ?? null)) {
                foreach (self::BODY_FIELDS as $field) {
                    if (array_key_exists($field, $request['data'])) {
                        $request['data'][$field] = self::REDACTED;
                    }
                }
            } elseif (is_string($request['data'] ?? null)) {
                $request['data'] = preg_replace('~(^|&)(token)=[^&]*~', '$1$2=' . self::REDACTED, $request['data']) ?? self::REDACTED;
            }

            if (is_array($request['headers'] ?? null)) {
                foreach (array_keys($request['headers']) as $name) {
                    if (in_array(strtolower((string) $name), self::HEADERS, true)) {
                        $request['headers'][$name] = self::REDACTED;
                    } else {
                        // a Referer is a URL too
                        $request['headers'][$name] = self::redactAll($request['headers'][$name]);
                    }
                }
            }

            $event->setRequest($request);
        }

        $http = $event->getContexts()['http'] ?? null;
        if (is_array($http) && is_string($http['url'] ?? null)) {
            $http['url'] = self::redact($http['url']);
            $event->setContext('http', $http);
        }

        $event->setBreadcrumb(array_map(static function (Breadcrumb $breadcrumb): Breadcrumb {
            $message = $breadcrumb->getMessage();
            $scrubbed = $message === null ? $breadcrumb : $breadcrumb->withMessage(self::redact($message));
            foreach ($breadcrumb->getMetadata() as $name => $value) {
                $scrubbed = $scrubbed->withMetadata($name, self::redactAll($value));
            }

            return $scrubbed;
        }, $event->getBreadcrumbs()));

        $message = $event->getMessage();
        if ($message !== null) {
            $formatted = $event->getMessageFormatted();
            $event->setMessage(
                self::redact($message),
                // the SDK types the parameters as strings
                array_map(self::redact(...), $event->getMessageParams()),
                $formatted === null ? null : self::redact($formatted),
            );
        }

        // a frame's vars are its arguments, and a token or a device code is one
        $stacktraces = [$event->getStacktrace()];
        foreach ($event->getExceptions() as $exception) {
            $stacktraces[] = $exception->getStacktrace();
        }
        foreach ($stacktraces as $stacktrace) {
            foreach ($stacktrace?->getFrames() ?? [] as $frame) {
                $frame->setVars([]);
            }
        }

        return $event;
    }

    /** redact() on a string, and on every string of an array. */
    private static function redactAll(mixed $value): mixed
    {
        return match (true) {
            is_string($value) => self::redact($value),
            is_array($value) => array_map(self::redactAll(...), $value),
            default => $value,
        };
    }

    /** The `token` and `kod` query parameters, wherever a URL or a query string carries them. */
    public static function redact(string $value): string
    {
        return preg_replace('~(^|[?&])(token|kod)=[^&#]*~', '${1}${2}=' . self::REDACTED, $value) ?? self::REDACTED;
    }
}
