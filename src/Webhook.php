<?php

declare(strict_types=1);

namespace SimpleSigning;

use InvalidArgumentException;
use JsonException;
use SimpleSigning\Exception\UnexpectedAnswerException;
use SimpleSigning\Exception\WebhookVerificationException;

/** Checks that a webhook is from Simple Signing. */
final class Webhook
{
    /** The header that carries the signature. */
    public const HEADER = 'Simple-Signing-Signature';

    /** How old a delivery may be, in seconds, so that a captured one can't be sent to you again. */
    public const TOLERANCE = 300;

    /**
     * The event in a delivery, once its signature has been checked.
     *
     * @param  string  $payload  the raw body, exactly as it arrived: `file_get_contents('php://input')`
     * @param  string|null  $header  the `Simple-Signing-Signature` header
     * @param  string|list<string>  $secret  the endpoint's secret, `whsec_…`, or the request's own `callback_secret`; both of an endpoint's while you change it
     * @param  int|null  $now  the time to compare with, for your tests
     *
     * @throws WebhookVerificationException
     */
    public static function event(#[\SensitiveParameter] string $payload, ?string $header, #[\SensitiveParameter] string|array $secret, int $tolerance = self::TOLERANCE, ?int $now = null): Event
    {
        $secrets = (array) $secret;
        // `getenv()` gives false for a setting that was taken away.
        if ($secrets === [] || array_filter($secrets, fn (mixed $one) => ! is_string($one) || $one === '') !== []) {
            // Anyone can sign with a blank secret.
            throw new InvalidArgumentException('The webhook secret is blank.');
        }
        if (! preg_match('/^t=(\d{1,12})((?:,v1=[0-9a-f]{64})+)$/D', (string) $header, $m)) {
            throw new WebhookVerificationException('The webhook has no signature that can be read.');
        }
        $matches = false;
        foreach ($secrets as $one) {
            $expected = hash_hmac('sha256', "{$m[1]}.{$payload}", $one);
            // Two of them while the secret is being changed: either may be the one this secret made.
            foreach (explode(',v1=', substr($m[2], 4)) as $signature) {
                $matches = hash_equals($expected, $signature) || $matches;
            }
        }
        if (! $matches) {
            throw new WebhookVerificationException("The webhook's signature doesn't match.");
        }
        if (abs(($now ?? time()) - (int) $m[1]) > $tolerance) {
            throw new WebhookVerificationException('The webhook is too old, or this server\'s clock is wrong.');
        }

        try {
            $data = json_decode($payload, true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            $data = null;
        }

        return is_array($data) ? new Event($data) : throw new UnexpectedAnswerException('The webhook\'s body is not a JSON object.');
    }

    /** The header for a body, as Simple Signing makes it: to test your own receiver. */
    public static function sign(#[\SensitiveParameter] string $payload, #[\SensitiveParameter] string $secret, ?int $at = null): string
    {
        $at ??= time();

        return "t={$at},v1=".hash_hmac('sha256', "{$at}.{$payload}", $secret);
    }
}
