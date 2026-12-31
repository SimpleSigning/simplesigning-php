<?php

declare(strict_types=1);

namespace SimpleSigning\Api;

use DateTimeInterface;
use DateTimeZone;
use InvalidArgumentException;
use SimpleSigning\Client;
use SimpleSigning\DownloadedFile;
use SimpleSigning\Exception\ConflictException;
use SimpleSigning\Exception\UnexpectedAnswerException;
use SimpleSigning\FileKind;
use SimpleSigning\RequestPage;
use SimpleSigning\SentRequest;
use SimpleSigning\SigningRequest;

/** What you send for signature. */
final class Requests
{
    /** @internal */
    public function __construct(private readonly Client $client) {}

    /**
     * Sends a document, or a template, to the people who sign it.
     *
     * Give an idempotency key of your own, such as your record's id: then the same call again, after an error or a
     * restart, never sends twice. The body has to be the same to the byte, so when you build it anew each time, keep the
     * JSON you sent and give that. Without a key, only this call's own retry is safe.
     *
     * @param  array<string, mixed>|string  $request  as the API's guide shows it, or its JSON
     */
    public function send(#[\SensitiveParameter] array|string $request, ?string $idempotencyKey = null): SentRequest
    {
        $key = $idempotencyKey ?? 'php-'.bin2hex(random_bytes(16));
        if ($key === '' || strlen($key) > 255 || preg_match('/[\x00-\x1f\x7f]/', $key)) {
            throw new InvalidArgumentException('An idempotency key has 1 to 255 characters and no line breaks.');
        }
        $response = $this->client->send(
            'POST',
            '/v1/requests',
            body: is_string($request) ? $request : Client::json($request),
            headers: ['Content-Type' => 'application/json', 'Idempotency-Key' => $key],
            repeatable: true,
        );

        return new SentRequest(
            Client::decoded($response, 'POST /v1/requests'),
            $response->header('Idempotent-Replayed') === 'true',
        );
    }

    public function get(string $id): SigningRequest
    {
        return new SigningRequest($this->client->call('GET', '/v1/requests/'.Client::id($id)));
    }

    /**
     * The requests of the key's environment, the newest first.
     *
     * @param  string|null  $externalId  only those sent with exactly this id of yours
     * @param  string|null  $status  only `sent`, `completed`, `declined`, `voided` or `expired` ones
     */
    public function list(?string $externalId = null, ?string $status = null, int $page = 1, int $perPage = 25): RequestPage
    {
        return new RequestPage($this->client->call('GET', '/v1/requests', [
            'external_id' => $externalId,
            'status' => $status,
            'page' => $page,
            'per_page' => $perPage,
        ]));
    }

    /**
     * A new signing link for one person of an embedded request. It ends the one before at once, wherever that is open,
     * so ask for one only when this person is in front of you.
     *
     * @throws ConflictException `not_open` when they have signed already, or the request has ended
     */
    public function newSigningUrl(string $id, string $recipientId): string
    {
        $answer = $this->client->call('POST', $this->path($id, 'recipients/'.Client::id($recipientId).'/signing-url'));

        return is_string($answer['signing_url'] ?? null) && $answer['signing_url'] !== ''
            ? $answer['signing_url']
            : throw new UnexpectedAnswerException("Simple Signing's answer has no signing link");
    }

    /**
     * Ends a request that is still out. It can't be undone.
     *
     * @param  string  $reason  1 to 500 characters; a request sent by email mails it to the signers
     *
     * @throws ConflictException when it had ended already: `completed`, `declined`, `expired` or `voided`
     */
    public function void(string $id, #[\SensitiveParameter] string $reason): SigningRequest
    {
        return new SigningRequest($this->client->call('POST', $this->path($id, 'void'), body: ['reason' => $reason]));
    }

    /** Gives a request that is still out more time, up to a year from now. */
    public function extend(string $id, DateTimeInterface $expiresAt): SigningRequest
    {
        $utc = \DateTimeImmutable::createFromInterface($expiresAt)->setTimezone(new DateTimeZone('UTC'));

        return new SigningRequest($this->client->call('POST', $this->path($id, 'extend'), body: [
            'expires_at' => $utc->format('Y-m-d\TH:i:s\Z'),
        ]));
    }

    /**
     * Downloads a file of the request, and checks it against its SHA-256.
     *
     * `Document` and `Certificate` are made when they are first asked for, usually within seconds: give `waitSeconds`
     * to ask again until the file is there. `Signed` is there once everyone has signed and `request.completed` has come.
     *
     * @param  int  $waitSeconds  how long to wait in all while the file isn't ready; 0 to ask once
     *
     * @throws ConflictException `not_ready` when it isn't there yet, `sealing_held` when we have to fix something first
     */
    public function download(string $id, FileKind $kind = FileKind::Signed, int $waitSeconds = 0): DownloadedFile
    {
        $path = $this->path($id, 'files/'.$kind->value);
        while (true) {
            try {
                $response = $this->client->send('GET', $path, headers: ['Accept' => 'application/pdf, application/json']);
                break;
            } catch (ConflictException $e) {
                $pause = max(1, $e->retryAfter ?? 2);
                if ($e->errorCode !== 'not_ready' || $pause > $waitSeconds) {
                    throw $e;
                }
                $this->client->pause($pause);
                $waitSeconds -= $pause;
            }
        }

        $sha256 = hash('sha256', $response->body);
        if (! hash_equals(strtolower((string) $response->header('X-Content-SHA256')), $sha256)) {
            throw new UnexpectedAnswerException("The file from GET {$path} doesn't match the SHA-256 sent with it");
        }

        return new DownloadedFile($response->body, $sha256);
    }

    /**
     * Signs for a recipient, in the sandbox alone: to try your program from start to end with nobody at a browser.
     *
     * @param  array<string, mixed>  $values  the answers to their own boxes, by the box's id
     */
    public function simulateSigning(string $id, string $recipientId, #[\SensitiveParameter] string $signature, #[\SensitiveParameter] array $values = []): SigningRequest
    {
        return $this->simulate($id, $recipientId, [
            'action' => 'sign',
            'signature' => ['method' => 'typed', 'text' => $signature],
            ...($values === [] ? [] : ['values' => $values]),
        ]);
    }

    /** Declines for a recipient, in the sandbox alone. */
    public function simulateDecline(string $id, string $recipientId, #[\SensitiveParameter] string $reason): SigningRequest
    {
        return $this->simulate($id, $recipientId, ['action' => 'decline', 'reason' => $reason]);
    }

    /** @param array<string, mixed> $body */
    private function simulate(string $id, string $recipientId, #[\SensitiveParameter] array $body): SigningRequest
    {
        return new SigningRequest($this->client->call(
            'POST',
            $this->path($id, 'recipients/'.Client::id($recipientId).'/simulate'),
            body: $body,
        ));
    }

    private function path(string $id, string $rest): string
    {
        return '/v1/requests/'.Client::id($id).'/'.$rest;
    }
}
