<?php

declare(strict_types=1);

namespace SimpleSigning\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use SimpleSigning\Client;
use SimpleSigning\Exception\ApiException;
use SimpleSigning\Exception\AuthenticationException;
use SimpleSigning\Exception\BadRequestException;
use SimpleSigning\Exception\ConflictException;
use SimpleSigning\Exception\ConnectionException;
use SimpleSigning\Exception\NotFoundException;
use SimpleSigning\Exception\PermissionException;
use SimpleSigning\Exception\RateLimitException;
use SimpleSigning\Exception\ServerException;
use SimpleSigning\Exception\ValidationException;
use SimpleSigning\Tests\Support\Answers;
use SimpleSigning\Tests\Support\OpenApi;

final class ErrorsTest extends ClientTestCase
{
    /** @param class-string<ApiException> $class */
    #[DataProvider('statuses')]
    public function test_each_status_has_an_exception_of_its_own(int $status, string $class): void
    {
        $refusal = ['message' => 'No.', 'code' => 'a_code', ...($status === 403 ? ['scopes' => ['send']] : []), ...($status === 422 ? ['errors' => ['reason' => ['No.']]] : [])];
        $this->api->answers($status, $refusal, ['Retry-After' => '7']);
        try {
            $this->client->requests->void(Answers::REQUEST, 'why');
            $this->fail('It should have thrown.');
        } catch (ApiException $e) {
            $this->assertInstanceOf($class, $e);
            $this->assertSame($status, $e->status);
            $this->assertSame('a_code', $e->errorCode);
            $this->assertSame('No.', $e->apiMessage);
            $this->assertSame(7, $e->retryAfter);
            $this->assertSame($refusal, $e->body);
        }
    }

    /** @return array<int, array{int, class-string<ApiException>}> */
    public static function statuses(): array
    {
        return [
            400 => [400, BadRequestException::class],
            401 => [401, AuthenticationException::class],
            403 => [403, PermissionException::class],
            404 => [404, NotFoundException::class],
            409 => [409, ConflictException::class],
            422 => [422, ValidationException::class],
            429 => [429, RateLimitException::class],
            500 => [500, ServerException::class],
            503 => [503, ServerException::class],
        ];
    }

    /** PHP keeps the arguments of the calls in an exception unless its settings say otherwise, and error reporters send them. */
    #[DataProvider('callsWithSomethingPrivate')]
    public function test_a_trace_holds_nothing_you_sent(callable $call): void
    {
        $before = ini_set('zend.exception_ignore_args', '0');
        try {
            $this->api->drops();
            $call($this->client(retry: false));
            $this->fail('It should have thrown.');
        } catch (ConnectionException $e) {
            $sent = 0;
            foreach ($e->getTrace() as $step) {
                if (str_starts_with($step['class'] ?? '', 'SimpleSigning\\Client') || str_starts_with($step['class'] ?? '', 'SimpleSigning\\Api')) {
                    $sent++;
                    $this->assertStringNotContainsString('private', (string) json_encode($step['args'] ?? [], JSON_PARTIAL_OUTPUT_ON_ERROR), $step['function']);
                }
            }
            $this->assertGreaterThan(1, $sent);
        } finally {
            ini_set('zend.exception_ignore_args', (string) $before);
        }
    }

    public function test_neither_does_one_about_what_cannot_be_sent(): void
    {
        $before = ini_set('zend.exception_ignore_args', '0');
        try {
            Client::json(['title' => 'private', 'message' => "\xB1"]);
            $this->fail('It should have thrown.');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('UTF-8', $e->getMessage());
            foreach ($e->getTrace() as $step) {
                $this->assertStringNotContainsString('private', print_r($step['function'] === 'json' ? $step['args'] : [], true));
            }
            $this->assertNull($e->getPrevious());
        } finally {
            ini_set('zend.exception_ignore_args', (string) $before);
        }
    }

    /** @return array<string, array{callable(Client): mixed}> */
    public static function callsWithSomethingPrivate(): array
    {
        $request = Answers::toSend();
        $request['title'] = 'private';

        return [
            'send' => [fn (Client $c) => $c->requests->send($request, 'key')],
            'send its JSON' => [fn (Client $c) => $c->requests->send((string) json_encode($request), 'key')],
            'void' => [fn (Client $c) => $c->requests->void(Answers::REQUEST, 'private')],
            'sign' => [fn (Client $c) => $c->requests->simulateSigning(Answers::REQUEST, Answers::RECIPIENT, signature: 'private', values: ['a' => 'private'])],
            'decline' => [fn (Client $c) => $c->requests->simulateDecline(Answers::REQUEST, Answers::RECIPIENT, 'private')],
            'upload' => [fn (Client $c) => $c->documents->uploadContents('%PDF-private', 'a.pdf')],
            'any call' => [fn (Client $c) => $c->call('POST', '/v1/webhook-endpoints', body: ['url' => 'https://private.example', 'events' => ['request.completed']])],
        ];
    }

    public function test_every_refusal_in_the_description_has_one(): void
    {
        $described = [];
        foreach ((new OpenApi)->file['paths'] as $operations) {
            foreach (array_intersect_key($operations, array_flip(['get', 'post', 'put', 'patch', 'delete'])) as $operation) {
                $described += array_filter($operation['responses'], fn ($status) => $status >= 300, ARRAY_FILTER_USE_KEY);
            }
        }
        $this->assertSame([], array_diff(array_keys($described), array_keys(self::statuses())));
    }

    public function test_the_message_can_be_logged_and_the_values_are_kept_apart(): void
    {
        $this->api->answers(422, [
            'message' => 'twelve isn’t a number. (and 1 more error)',
            'errors' => ['values.fee' => ['twelve isn’t a number.'], 'recipients.0.email' => ['dana@ isn’t an email address.']],
        ]);
        try {
            $this->client->requests->send(['values' => ['fee' => 'twelve']] + Answers::toSend(), 'k');
            $this->fail('It should have thrown.');
        } catch (ValidationException $e) {
            $this->assertSame('Simple Signing answered 422 to POST /v1/requests: values.fee, recipients.0.email', $e->getMessage());
            $this->assertSame(['twelve isn’t a number.'], $e->errors['values.fee']);
            $this->assertCount(1, $this->api->calls);
        }
    }

    public function test_a_search_stays_out_of_the_message(): void
    {
        $this->api->answers(401, ['message' => 'No API key.']);
        try {
            $this->client->requests->list(externalId: 'Dana Whitfield');
            $this->fail('It should have thrown.');
        } catch (AuthenticationException $e) {
            $this->assertStringNotContainsString('Dana', $e->getMessage());
        }
    }

    public function test_an_error_page_of_something_in_between_is_an_exception_too(): void
    {
        $this->api->answers(502, '<html>Bad gateway</html>')->answers(502, '<html>Bad gateway</html>');

        $this->expectException(ServerException::class);
        $this->expectExceptionMessage('Simple Signing answered 502 to GET /v1/requests/'.Answers::REQUEST);
        $this->client->requests->get(Answers::REQUEST);
    }

    #[DataProvider('notKeys')]
    public function test_what_is_not_a_key_is_refused_without_repeating_it(string $key): void
    {
        try {
            new Client($key);
            $this->fail('It should have thrown.');
        } catch (InvalidArgumentException $e) {
            $this->assertStringNotContainsString('hunter2', $e->getMessage());
        }
    }

    /** @return list<array{string}> */
    public static function notKeys(): array
    {
        return [[''], ['hunter2'], ['ssk_other_hunter2'], ["ssk_live_hunter2\r\nX-Other: 1"], ["ssk_live_hunter2\n"], ['ssk_live_']];
    }

    public function test_the_key_says_its_environment_and_is_never_dumped(): void
    {
        $client = new Client('ssk_live_hunter2');
        $this->assertSame('live', $client->environment);
        ob_start();
        var_dump($client);
        $this->assertStringNotContainsString('hunter2', (string) ob_get_clean());
        $this->assertStringNotContainsString('hunter2', print_r($client, true));

        $this->api->answers(200, Answers::request());
        $this->client->requests->get(Answers::REQUEST);
        $this->assertStringNotContainsString(self::KEY, print_r($this->api->calls, true));
    }

    public function test_a_signing_link_and_a_secret_are_never_dumped(): void
    {
        $this->api->answers(201, Answers::sent(['callback_secret' => 'whsec_made_up']));
        $sent = $this->client->requests->send(Answers::toSend(), 'k');
        ob_start();
        var_dump($sent, $sent->recipient('client'), $sent->recipients);
        $dumped = ob_get_clean().print_r($sent, true).print_r($sent->recipients, true);

        $this->assertStringContainsString(Answers::RECIPIENT, $dumped);
        $this->assertStringNotContainsString('sign.example.test', $dumped);
        $this->assertStringNotContainsString('whsec_made_up', $dumped);
    }

    public function test_any_other_call_goes_through_the_same_way(): void
    {
        $this->api->answers(204, '');
        $this->assertSame([], $this->client->call('DELETE', '/v1/webhook-endpoints/whep_1'));

        $this->api->answers(404, ['message' => 'Not found.']);
        $this->expectException(NotFoundException::class);
        $this->client->call('GET', '/v1/templates/none');
    }
}
