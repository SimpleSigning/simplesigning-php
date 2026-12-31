<?php

declare(strict_types=1);

namespace SimpleSigning\Exception;

use SimpleSigning\Http\Response;

/**
 * The API refused a call. There is a class for each status you might treat in its own way; any other is this one.
 *
 * `getMessage()` names the call, the status, the API's code and the paths of what was refused, never a value, so it can
 * go into a log. The API's own sentences are in `apiMessage` and `errors`. They are written for a person, and may repeat
 * a value you sent.
 */
class ApiException extends SimpleSigningException
{
    /**
     * @param  string|null  $errorCode  the API's `code`, such as `not_ready`, where it gives one
     * @param  string  $apiMessage  the API's sentence about it
     * @param  array<string, list<string>>  $errors  what was refused, by its path (`recipients.0.email`), on a 422
     * @param  int|null  $retryAfter  the seconds the API asks you to wait, where it says so
     * @param  array<mixed>  $body  the whole answer
     */
    final public function __construct(
        string $message,
        public readonly int $status,
        public readonly ?string $errorCode,
        public readonly string $apiMessage,
        public readonly array $errors,
        public readonly ?int $retryAfter,
        public readonly array $body,
    ) {
        parent::__construct($message, $status);
    }

    /** @param string $call the method and the path, for the message */
    public static function from(string $call, Response $response): self
    {
        $body = $response->json() ?? [];
        $code = is_string($body['code'] ?? null) ? $body['code'] : null;
        $errors = [];
        foreach (is_array($body['errors'] ?? null) ? $body['errors'] : [] as $path => $problems) {
            $errors[(string) $path] = array_values(array_filter((array) $problems, is_string(...)));
        }
        $wait = $response->header('Retry-After');

        $class = match (true) {
            $response->status === 400 => BadRequestException::class,
            $response->status === 401 => AuthenticationException::class,
            $response->status === 403 => PermissionException::class,
            $response->status === 404 => NotFoundException::class,
            $response->status === 409 => ConflictException::class,
            $response->status === 422 => ValidationException::class,
            $response->status === 429 => RateLimitException::class,
            $response->status >= 500 => ServerException::class,
            default => self::class,
        };

        return new $class(
            "Simple Signing answered {$response->status} to {$call}"
                .($code === null ? '' : " ({$code})")
                .($errors === [] ? '' : ': '.implode(', ', array_keys($errors))),
            $response->status,
            $code,
            is_string($body['message'] ?? null) ? $body['message'] : '',
            $errors,
            $wait !== null && ctype_digit($wait) ? (int) $wait : null,
            $body,
        );
    }
}
