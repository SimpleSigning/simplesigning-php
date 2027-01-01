<?php

declare(strict_types=1);

namespace SimpleSigning\Tests;

use DateTimeImmutable;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use SimpleSigning\Client;
use SimpleSigning\Exception\ConflictException;
use SimpleSigning\Exception\ConnectionException;
use SimpleSigning\Exception\NotFoundException;
use SimpleSigning\Exception\ServerException;
use SimpleSigning\Exception\UnexpectedAnswerException;
use SimpleSigning\FileKind;
use SimpleSigning\Http\Request;
use SimpleSigning\Http\Response;
use SimpleSigning\Http\Transport;
use SimpleSigning\Tests\Support\Answers;

final class RequestsTest extends ClientTestCase
{
    public function test_it_sends_a_request_under_your_idempotency_key(): void
    {
        $this->api->answers(201, Answers::sent(['unknown_fields' => ['fees'], 'callback_secret' => 'whsec_made_up']));

        $sent = $this->client->requests->send(Answers::toSend(), 'engagement-1187');

        $this->assertSame('engagement-1187', $this->api->calls[0]->headers['Idempotency-Key']);
        $this->assertSame('Bearer '.self::KEY, $this->api->calls[0]->headers['Authorization']);
        $this->assertSame(Answers::toSend(), $this->sentBody());
        $this->assertSame(Answers::REQUEST, $sent->id);
        $this->assertSame('https://sign.example.test/s/one', $sent->recipient('client')?->signingUrl);
        $this->assertNull($sent->recipient('nobody'));
        $this->assertSame(['fees'], $sent->unknownFields);
        $this->assertSame('whsec_made_up', $sent->callbackSecret);
        $this->assertFalse($sent->replayed);
    }

    public function test_a_dropped_answer_is_asked_for_once_more_with_the_same_bytes_and_key(): void
    {
        $this->api->drops()->answers(201, Answers::sent(), ['Idempotent-Replayed' => 'true']);

        $sent = $this->client->requests->send(Answers::toSend());

        $this->assertCount(2, $this->api->calls);
        $this->assertEquals($this->api->calls[0], $this->api->calls[1]);
        $this->assertNotSame('', $this->api->calls[0]->headers['Idempotency-Key']);
        $this->assertTrue($sent->replayed);
        $this->assertSame([1.0], $this->waits);
    }

    public function test_two_sends_without_a_key_of_yours_are_two_requests(): void
    {
        $this->api->answers(201, Answers::sent())->answers(201, Answers::sent());
        $this->client->requests->send(Answers::toSend());
        $this->client->requests->send(Answers::toSend());

        $this->assertNotSame($this->api->calls[0]->headers['Idempotency-Key'], $this->api->calls[1]->headers['Idempotency-Key']);
    }

    public function test_json_you_kept_goes_out_as_it_is(): void
    {
        $json = "{\"recipients\": [ {\"role\":\"client\"} ],\n \"template\":\"a-template\"}";
        $this->api->answers(201, Answers::sent());

        $this->client->requests->send($json, 'engagement-1187');

        $this->assertSame($json, $this->api->calls[0]->body);
    }

    public function test_an_empty_object_is_sent_as_one(): void
    {
        $this->api->answers(201, Answers::sent());
        $this->client->requests->send(['template' => 'a-template', 'recipients' => [['role' => 'client']], 'values' => [], 'metadata' => []], 'k');

        $this->assertStringContainsString('"values":{},"metadata":{}', (string) $this->api->calls[0]->body);
    }

    #[DataProvider('badKeys')]
    public function test_an_idempotency_key_the_api_would_refuse_is_refused_here(string $key): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->client->requests->send(Answers::toSend(), $key);
    }

    /** @return array<string, array{string}> */
    public static function badKeys(): array
    {
        return ['empty' => [''], 'too long' => [str_repeat('a', 256)], 'a header of its own' => ["a\r\nX-Other: b"]];
    }

    public function test_it_reads_a_request(): void
    {
        $this->api->answers(200, Answers::request([
            'status' => 'completed',
            'sealing' => ['state' => 'sealed'],
            'completed_at' => '2026-12-28T14:11:08Z',
            'files' => ['signed' => ['path' => '/v1/requests/'.Answers::REQUEST.'/files/signed', 'sha256' => str_repeat('c', 64)]],
            'recipients' => [Answers::recipient(['status' => 'signed', 'signed_at' => '2026-12-28T14:11:08Z'])],
        ]));

        $request = $this->client->requests->get(Answers::REQUEST);

        $this->assertTrue($request->isCompleted());
        $this->assertTrue($request->hasSignedPdf());
        $this->assertSame('engagement-1187', $request->externalId);
        $this->assertEquals(new DateTimeImmutable('2026-12-28T14:11:08Z'), $request->completedAt);
        $this->assertTrue($request->recipients[0]->hasSigned());
        $this->assertFalse($request->recipients[0]->canSign());
        $this->assertEquals(new DateTimeImmutable('2026-12-28T14:11:08Z'), $request->recipients[0]->signedAt);
        $this->assertSame('2500', $request->value('fee'));
        $this->assertSame(['masked' => true], $request->value('pin'));
        $this->assertNull($request->value('no_such_box'));
        $this->assertSame(['client' => '1187'], $request->data['metadata']);
    }

    public function test_a_request_that_is_still_out_has_no_signed_pdf(): void
    {
        $this->api->answers(200, Answers::request(['recipients' => [Answers::recipient(), Answers::recipient(['role' => 'witness', 'turn_started' => false])]]));

        $request = $this->client->requests->get(Answers::REQUEST);

        $this->assertFalse($request->isCompleted());
        $this->assertFalse($request->hasSignedPdf());
        $this->assertTrue($request->recipient('client')?->canSign());
        $this->assertFalse($request->recipient('witness')?->canSign());
    }

    public function test_it_finds_requests_by_your_own_id(): void
    {
        $summary = array_intersect_key(Answers::request(), array_flip(['id', 'status', 'sealing', 'title', 'external_id', 'expires_at', 'completed_at']))
            + ['template' => null, 'created_at' => '2026-12-22T15:04:05Z', 'recipients' => [Answers::recipient()]];
        $this->api->answers(200, ['data' => [$summary], 'page' => 1, 'per_page' => 25, 'total' => 1]);

        $page = $this->client->requests->list(externalId: 'engagement 1187&x', status: 'sent');

        $this->assertStringEndsWith('?external_id=engagement%201187%26x&status=sent&page=1&per_page=25', $this->api->calls[0]->url);
        $this->assertSame(1, $page->total);
        $this->assertSame(Answers::REQUEST, $page->requests[0]->id);
    }

    public function test_it_gets_a_new_signing_link(): void
    {
        $this->api->answers(200, ['recipient' => Answers::RECIPIENT, 'signing_url' => 'https://sign.example.test/s/two', 'request' => Answers::request()]);

        $this->assertSame('https://sign.example.test/s/two', $this->client->requests->newSigningUrl(Answers::REQUEST, Answers::RECIPIENT));
    }

    public function test_it_asks_where_the_signing_pages_files_are(): void
    {
        $this->api->answers(200, ['files_url' => 'https://sign.example.test/s/files/one']);

        $this->assertSame('https://sign.example.test/s/files/one', $this->client->signingPageFiles());
    }

    public function test_an_answer_without_that_address_is_not_taken_for_one(): void
    {
        $blank = new class implements Transport
        {
            public function send(Request $request): Response
            {
                return new Response(200, [], '{"files_url":""}');
            }
        };

        $this->expectException(UnexpectedAnswerException::class);
        (new Client(self::KEY, transport: $blank))->signingPageFiles();
    }

    public function test_it_voids_and_extends(): void
    {
        $this->api->answers(200, Answers::request(['status' => 'voided']))->answers(200, Answers::request(['expires_at' => '2027-02-28T23:59:59Z']));

        $this->assertSame('voided', $this->client->requests->void(Answers::REQUEST, 'The fee changed.')->status);
        $extended = $this->client->requests->extend(Answers::REQUEST, new DateTimeImmutable('2027-02-28 18:59:59 America/New_York'));

        $this->assertSame(['reason' => 'The fee changed.'], $this->sentBody());
        $this->assertSame(['expires_at' => '2027-02-28T23:59:59Z'], $this->sentBody(1));
        $this->assertEquals(new DateTimeImmutable('2027-02-28T23:59:59Z'), $extended->expiresAt);
    }

    /** A call that would do something a second time is never made a second time. */
    #[DataProvider('callsThatAreNotRepeated')]
    public function test_a_call_that_is_not_safe_to_repeat_is_made_once(callable $call): void
    {
        $this->api->drops();
        try {
            $call($this->client->requests);
            $this->fail('It should have thrown.');
        } catch (ConnectionException) {
            $this->assertCount(1, $this->api->calls);
            $this->assertSame([], $this->waits);
        }
    }

    /** @return array<string, array{callable}> */
    public static function callsThatAreNotRepeated(): array
    {
        return [
            'void' => [fn ($requests) => $requests->void(Answers::REQUEST, 'why')],
            'extend' => [fn ($requests) => $requests->extend(Answers::REQUEST, new DateTimeImmutable('+1 day'))],
            'a new link' => [fn ($requests) => $requests->newSigningUrl(Answers::REQUEST, Answers::RECIPIENT)],
            'signing in the sandbox' => [fn ($requests) => $requests->simulateSigning(Answers::REQUEST, Answers::RECIPIENT, 'Dana')],
        ];
    }

    public function test_it_signs_and_declines_in_the_sandbox(): void
    {
        $this->api->answers(200, Answers::request())->answers(200, Answers::request(['status' => 'declined']));

        $this->client->requests->simulateSigning(Answers::REQUEST, Answers::RECIPIENT, 'Dana Whitfield', ['capacity' => 'officer']);
        $this->client->requests->simulateDecline(Answers::REQUEST, Answers::RECIPIENT, 'Not agreed.');

        $this->assertSame(['action' => 'sign', 'signature' => ['method' => 'typed', 'text' => 'Dana Whitfield'], 'values' => ['capacity' => 'officer']], $this->sentBody());
        $this->assertSame(['action' => 'decline', 'reason' => 'Not agreed.'], $this->sentBody(1));
    }

    public function test_it_downloads_a_file_and_checks_its_hash(): void
    {
        $this->api->answers(200, '%PDF signed', ['x-content-sha256' => strtoupper(hash('sha256', '%PDF signed'))]);

        $file = $this->client->requests->download(Answers::REQUEST);

        $this->assertStringEndsWith('/files/signed', $this->api->calls[0]->url);
        $this->assertSame('%PDF signed', $file->contents);
        $this->assertSame(hash('sha256', '%PDF signed'), $file->sha256);
        $path = (string) tempnam(sys_get_temp_dir(), 'signed');
        $file->saveTo($path);
        $this->assertStringEqualsFile($path, '%PDF signed');
        unlink($path);
    }

    /** @param array<string, string> $headers */
    #[DataProvider('brokenFiles')]
    public function test_a_file_that_does_not_match_its_hash_is_not_given_out(array $headers): void
    {
        $this->api->answers(200, '%PDF cut sho', $headers);

        $this->expectException(UnexpectedAnswerException::class);
        $this->client->requests->download(Answers::REQUEST);
    }

    /** @return array<string, array{array<string, string>}> */
    public static function brokenFiles(): array
    {
        return ['another hash' => [['X-Content-SHA256' => hash('sha256', '%PDF cut short')]], 'no hash' => [[]]];
    }

    public function test_it_waits_for_a_file_that_is_being_made(): void
    {
        $notReady = ['message' => 'Not ready yet.', 'code' => 'not_ready'];
        $this->api->answers(409, $notReady, ['Retry-After' => '5'])->answers(409, $notReady)
            ->answers(200, '%PDF form', ['X-Content-SHA256' => hash('sha256', '%PDF form')]);

        $file = $this->client->requests->download(Answers::REQUEST, FileKind::Document, waitSeconds: 7);

        $this->assertSame('%PDF form', $file->contents);
        $this->assertStringEndsWith('/files/document', $this->api->calls[0]->url);
        $this->assertSame([5.0, 2.0], $this->waits);
    }

    public function test_the_waits_together_stay_within_what_you_said(): void
    {
        for ($i = 0; $i < 4; $i++) {
            $this->api->answers(409, ['message' => 'Not ready yet.', 'code' => 'not_ready'], ['Retry-After' => '2']);
        }
        try {
            $this->client->requests->download(Answers::REQUEST, FileKind::Document, waitSeconds: 5);
            $this->fail('It should have thrown.');
        } catch (ConflictException) {
            $this->assertSame([2.0, 2.0], $this->waits);
        }
    }

    public function test_it_waits_no_longer_than_you_said(): void
    {
        $this->api->answers(409, ['message' => 'Not ready yet.', 'code' => 'not_ready'], ['Retry-After' => '5']);
        try {
            $this->client->requests->download(Answers::REQUEST, FileKind::Document, waitSeconds: 4);
            $this->fail('It should have thrown.');
        } catch (ConflictException $e) {
            $this->assertSame('not_ready', $e->errorCode);
            $this->assertSame(5, $e->retryAfter);
            $this->assertSame([], $this->waits);
        }
    }

    public function test_a_file_whose_seal_is_held_is_not_waited_for(): void
    {
        $this->api->answers(409, ['message' => 'Held.', 'code' => 'sealing_held']);
        try {
            $this->client->requests->download(Answers::REQUEST, waitSeconds: 60);
            $this->fail('It should have thrown.');
        } catch (ConflictException $e) {
            $this->assertSame('sealing_held', $e->errorCode);
            $this->assertSame([], $this->waits);
        }
    }

    public function test_a_busy_api_is_asked_once_more_after_the_time_it_names(): void
    {
        $busy = ['message' => 'Busy.', 'code' => 'engine_busy'];
        $this->api->answers(503, $busy, ['Retry-After' => '3'])->answers(201, Answers::sent());
        $this->client->requests->send(Answers::toSend(), 'k');
        $this->assertSame([3.0], $this->waits);

        $this->api->answers(503, $busy, ['Retry-After' => '3'])->answers(503, $busy, ['Retry-After' => '4']);
        try {
            $this->client->requests->send(Answers::toSend(), 'k');
            $this->fail('It should have thrown.');
        } catch (ServerException $e) {
            $this->assertSame(4, $e->retryAfter);
            $this->assertCount(4, $this->api->calls);
        }
    }

    public function test_a_long_wait_is_yours_to_decide(): void
    {
        $this->api->answers(503, ['message' => 'Busy.', 'code' => 'engine_busy'], ['Retry-After' => '60']);

        $this->expectException(ServerException::class);
        try {
            $this->client->requests->send(Answers::toSend(), 'k');
        } finally {
            $this->assertCount(1, $this->api->calls);
        }
    }

    public function test_the_retry_can_be_turned_off(): void
    {
        $this->api->drops();

        $this->expectException(ConnectionException::class);
        try {
            $this->client(retry: false)->requests->get(Answers::REQUEST);
        } finally {
            $this->assertCount(1, $this->api->calls);
        }
    }

    public function test_a_blank_id_calls_nothing(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->client->requests->get(' ');
    }

    public function test_an_id_stays_one_part_of_the_address(): void
    {
        $this->api->answers(404, ['message' => 'Not found.']);
        try {
            $this->client->requests->get('../events?x');
        } catch (NotFoundException) {
        }
        $this->assertStringEndsWith('/v1/requests/..%2Fevents%3Fx', $this->api->calls[0]->url);
    }
}
