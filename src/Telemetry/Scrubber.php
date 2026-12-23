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
 * /zpravy, the send being POST /nastenka/zpravy), the Authorization and Cookie headers,
 * and every stack frame's vars (its arguments: a session token or a device code is one).
 * A parameter or a path counts however it is spelled: in another case, with letters
 * percent-encoded, as an array (`kod[]=`), or inside an encoded address in another value.
 * The exception message is never touched — nothing secret is put there in the first place.
 */
final class Scrubber
{
    public const string REDACTED = '<redacted>';

    public const string SUBSCRIPTION_REDACTED = '<subscription redacted>';

    public const string ADMIN_REDACTED = '<admin form redacted>';

    public const string MESSAGE_REDACTED = '<message redacted>';

    public const string LOGIN_REDACTED = '<login redacted>';

    /** The names of a secret parameter or form field, lower case. */
    private const array SECRETS = ['token', 'kod'];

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

            $path = self::path(is_string($request['url'] ?? null) ? $request['url'] : '');
            if (array_key_exists('data', $request) && str_ends_with($path, '/push/subscribe')) {
                $request['data'] = self::SUBSCRIPTION_REDACTED;
            } elseif (array_key_exists('data', $request) && str_contains($path, '/admin/')) {
                $request['data'] = self::ADMIN_REDACTED;
            } elseif (array_key_exists('data', $request) && str_ends_with($path, '/zpravy')) {
                $request['data'] = self::MESSAGE_REDACTED;
            } elseif (array_key_exists('data', $request) && str_contains($path, '/prihlaseni')) {
                $request['data'] = self::LOGIN_REDACTED;
            } elseif (array_key_exists('data', $request)) {
                $request['data'] = self::redactAll($request['data']);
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

    /** redact() on a string and on every string of an array, whose secret keys lose their whole value. */
    private static function redactAll(mixed $value): mixed
    {
        if (is_string($value)) {
            return self::redact($value);
        }
        if (!is_array($value)) {
            return $value;
        }
        foreach ($value as $name => $item) {
            $value[$name] = self::isSecret((string) $name) ? self::REDACTED : self::redactAll($item);
        }

        return $value;
    }

    /**
     * The value of every SECRETS parameter, wherever a URL or a query string carries one; an
     * encoded address with one in it goes whole.
     */
    public static function redact(string $value): string
    {
        return preg_replace_callback('~[^?&#]+~', static function (array $match): string {
            $pair = explode('=', $match[0], 2);
            if (count($pair) === 2 && self::isSecret($pair[0])) {
                return $pair[0] . '=' . self::REDACTED;
            }
            $last = count($pair) - 1;
            $decoded = rawurldecode($pair[$last]);
            if ($decoded !== $pair[$last] && self::redact($decoded) !== $decoded) {
                $pair[$last] = self::REDACTED;
            }

            return implode('=', $pair);
        }, $value) ?? self::REDACTED;
    }

    /** Whether a parameter's name, or one of the keys in its brackets, is one of SECRETS as PHP would read it. */
    private static function isSecret(string $name): bool
    {
        $keys = preg_split('~[\[\]]+~', self::decoded($name));

        return $keys === false || array_intersect(array_map(static fn(string $key): string => trim($key, " \t\n\r+"), $keys), self::SECRETS) !== [];
    }

    /** The path of `$url` as the routes see it, lower case and without a slash at the end. */
    private static function path(string $url): string
    {
        $path = parse_url($url, \PHP_URL_PATH);

        // an address parse_url() cannot read counts whole
        return rtrim(self::decoded(is_string($path) ? $path : $url), '/');
    }

    /** Lower case, with every percent-encoding undone, one inside another too. */
    private static function decoded(string $text): string
    {
        while (($plain = rawurldecode($text)) !== $text) {
            $text = $plain;
        }

        return strtolower($text);
    }
}
