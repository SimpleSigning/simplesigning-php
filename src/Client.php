<?php

declare(strict_types=1);

namespace SimpleSigning;

use Closure;
use InvalidArgumentException;
use SimpleSigning\Api\Documents;
use SimpleSigning\Api\Events;
use SimpleSigning\Api\Requests;
use SimpleSigning\Exception\ApiException;
use SimpleSigning\Exception\ConnectionException;
use SimpleSigning\Exception\UnexpectedAnswerException;
use SimpleSigning\Http\CurlTransport;
use SimpleSigning\Http\Request;
use SimpleSigning\Http\Response;
use SimpleSigning\Http\Transport;

/**
 * The Simple Signing API with one key.
 *
 *     $client = new SimpleSigning\Client(getenv('SIMPLE_SIGNING_API_KEY'));
 *     $document = $client->documents->upload('agreement.pdf');
 */
final class Client
{
    public const VERSION = '0.1.0';

    public const BASE_URL = 'https://api.simplesigning.com';

    /** The longest the API may ask us to wait before the one retry. Longer, and the refusal is thrown at once. */
    private const LONGEST_PAUSE = 10;

    public readonly Documents $documents;

    public readonly Requests $requests;

    public readonly Events $events;

    /** `sandbox`, `staging` or `live`, as the key's prefix says. */
    public readonly string $environment;

    private readonly string $apiKey;

    private readonly string $baseUrl;

    private readonly Transport $transport;

    /** @var Closure(float): void */
    private readonly Closure $sleep;

    /**
     * @param  string  $apiKey  `ssk_sandbox_…`, `ssk_staging_…` or `ssk_live_…`
     * @param  float  $timeout  how many seconds a whole call may take
     * @param  float  $connectTimeout  how many of them connecting may take
     * @param  bool  $retry  whether a call that is safe to repeat is made once more after no answer or a 5xx
     * @param  Transport|null  $transport  what makes the calls; PHP's curl extension when left out
     * @param  (Closure(float): void)|null  $sleep  what waits between two tries, in seconds; for your tests
     */
    public function __construct(
        #[\SensitiveParameter] string $apiKey,
        string $baseUrl = self::BASE_URL,
        private readonly float $timeout = 60,
        private readonly float $connectTimeout = 5,
        private readonly bool $retry = true,
        ?Transport $transport = null,
        ?Closure $sleep = null,
    ) {
        if (! preg_match('/^ssk_(sandbox|staging|live)_[\x21-\x7e]+$/D', $apiKey, $m)) {
            throw new InvalidArgumentException('That is not a Simple Signing API key: one begins with ssk_sandbox_, ssk_staging_ or ssk_live_.');
        }
        $this->apiKey = $apiKey;
        $this->environment = $m[1];
        $this->baseUrl = rtrim($baseUrl, '/');
        $this->transport = $transport ?? new CurlTransport;
        $this->sleep = $sleep ?? static function (float $seconds): void {
            usleep((int) round($seconds * 1_000_000));
        };
        $this->documents = new Documents($this);
        $this->requests = new Requests($this);
        $this->events = new Events($this);
    }

    /**
     * Any call of the API, for those this package has no method for: `$client->call('GET', '/v1/templates')`.
     *
     * Only a GET is made again after no answer or a 5xx, unless you say that this one is safe to repeat.
     *
     * @param  array<string, scalar|null>  $query  a null is left out
     * @param  array<string, mixed>|null  $body  sent as JSON
     * @return array<mixed> the answer, empty for a 204
     */
    public function call(string $method, string $path, array $query = [], #[\SensitiveParameter] ?array $body = null, bool $repeatable = false): array
    {
        $response = $this->send(
            $method,
            $path,
            $query,
            $body === null ? null : self::json($body),
            $body === null ? [] : ['Content-Type' => 'application/json'],
            $repeatable,
        );

        return $response->status === 204 ? [] : self::decoded($response, "{$method} {$path}");
    }

    /**
     * The address of an empty page that has a browser fetch the signing page's files early. Open it in a hidden frame
     * while the person is still on your own page, and the signing page opens faster. It is the same for everybody in the
     * key's environment: keep it for a day instead of asking each time.
     */
    public function signingPageFiles(): string
    {
        $answer = $this->call('GET', '/v1/signing-page');

        return is_string($answer['files_url'] ?? null) && $answer['files_url'] !== ''
            ? $answer['files_url']
            : throw new UnexpectedAnswerException("Simple Signing's answer has no address of the signing page's files");
    }

    /**
     * @internal
     *
     * @param  array<string, scalar|null>  $query
     * @param  array<string, string>  $headers
     *
     * @throws ApiException
     * @throws ConnectionException
     */
    public function send(string $method, string $path, array $query = [], #[\SensitiveParameter] ?string $body = null, array $headers = [], bool $repeatable = false): Response
    {
        $query = array_map(
            fn ($value) => is_bool($value) ? ($value ? 'true' : 'false') : $value,
            array_filter($query, fn ($value) => $value !== null),
        );
        $request = new Request(
            $method,
            $this->baseUrl.$path.($query === [] ? '' : '?'.http_build_query($query, '', '&', PHP_QUERY_RFC3986)),
            [
                'Authorization' => "Bearer {$this->apiKey}",
                'Accept' => 'application/json',
                'User-Agent' => 'simplesigning-php/'.self::VERSION.' PHP/'.PHP_VERSION,
                ...$headers,
            ],
            $body,
            $this->connectTimeout,
            $this->timeout,
        );

        $again = $this->retry && ($repeatable || $method === 'GET');
        try {
            $response = $this->transport->send($request);
        } catch (ConnectionException $e) {
            if (! $again) {
                throw $e;
            }
            $response = null;
        }
        if ($again && ($response === null || $response->status >= 500)) {
            $wait = $response?->header('Retry-After');
            $wait = $wait !== null && ctype_digit($wait) ? (int) $wait : 1;
            if ($response === null || $wait <= self::LONGEST_PAUSE) {
                $this->pause($wait);
                $response = $this->transport->send($request);
            }
        }

        // The query stays out of the message: a search can hold a person's name.
        return $response->status >= 200 && $response->status < 300
            ? $response
            : throw ApiException::from("{$method} {$path}", $response);
    }

    /** @internal */
    public function pause(float $seconds): void
    {
        ($this->sleep)($seconds);
    }

    /** @internal @return array<mixed> */
    public static function decoded(Response $response, string $call): array
    {
        return $response->json()
            ?? throw new UnexpectedAnswerException("Simple Signing's answer to {$call} is not JSON (status {$response->status})");
    }

    /** @internal @param array<mixed> $body */
    public static function json(#[\SensitiveParameter] array $body): string
    {
        // PHP writes an empty array as a list; these are objects whether or not they hold anything.
        foreach (['values', 'value_images', 'metadata', 'defaults', 'reminders', 'redirect_urls'] as $object) {
            if (($body[$object] ?? null) === []) {
                $body[$object] = (object) [];
            }
        }

        $json = json_encode((object) $body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        // Not JSON_THROW_ON_ERROR: that exception's trace holds the whole body.
        return $json !== false ? $json : throw new InvalidArgumentException("What you gave can't be sent as JSON: ".json_last_error_msg());
    }

    /** @internal An id in a path. A blank one would name another call. */
    public static function id(string $id): string
    {
        return trim($id) === '' ? throw new InvalidArgumentException('An id is blank.') : rawurlencode($id);
    }

    /** The key is left out, so that dumping a client never prints it. @return array<string, mixed> */
    public function __debugInfo(): array
    {
        return ['environment' => $this->environment, 'baseUrl' => $this->baseUrl];
    }
}
