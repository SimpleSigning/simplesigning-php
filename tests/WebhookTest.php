<?php

declare(strict_types=1);

namespace SimpleSigning\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SimpleSigning\Exception\UnexpectedAnswerException;
use SimpleSigning\Exception\WebhookVerificationException;
use SimpleSigning\Webhook;

/** The worked example is the API guide's own. */
final class WebhookTest extends TestCase
{
    private const SECRET = 'whsec_0123456789abcdef0123456789abcdef0123456789abcdef';

    private const AT = 1766400000;

    private const BODY = '{"id":"evt_01kd2v8x9q3m4n5p6r7s8t9v0w","type":"request.completed","sequence":42,"environment":"sandbox","created_at":"2025-12-22T10:40:00.000Z","request":{"id":"req_01kd2v6c7d8e9f0g1h2j3k4m5n","status":"completed","external_id":"engagement-1187","metadata":null},"recipient":null,"chain_head":"5e0b6f6a2d1c","data":{"signed_pdf":{"sha256":"9f86d081884c7d659a2feaa0c55ad015a3bf4f1b2b0b822cd15d6c15b0f00a08","bytes":175636}}}';

    private const HEADER = 't=1766400000,v1=8e12010a71068ec2a9baf865da80c5540160ec7c61737bf124672142ed47beb0';

    public function test_the_guides_example_is_verified_and_read(): void
    {
        $event = Webhook::event(self::BODY, self::HEADER, self::SECRET, now: self::AT + 300);

        $this->assertSame('request.completed', $event->type);
        $this->assertSame('req_01kd2v6c7d8e9f0g1h2j3k4m5n', $event->requestId);
        $this->assertSame(42, $event->sequence);
        $this->assertSame(self::HEADER, Webhook::sign(self::BODY, self::SECRET, self::AT));
    }

    #[DataProvider('forged')]
    public function test_anything_else_is_refused(string $body, ?string $header, string $secret, int $now): void
    {
        $this->expectException(WebhookVerificationException::class);
        Webhook::event($body, $header, $secret, now: $now);
    }

    /** @return array<string, array{string, ?string, string, int}> */
    public static function forged(): array
    {
        return [
            'a changed body' => [str_replace('completed', 'cancelled', self::BODY), self::HEADER, self::SECRET, self::AT],
            'another secret' => [self::BODY, self::HEADER, 'whsec_other', self::AT],
            'another time' => [self::BODY, str_replace('1766400000', '1766400001', self::HEADER), self::SECRET, self::AT],
            'too old' => [self::BODY, self::HEADER, self::SECRET, self::AT + 301],
            'from the future' => [self::BODY, self::HEADER, self::SECRET, self::AT - 301],
            'no header' => [self::BODY, null, self::SECRET, self::AT],
            'an empty header' => [self::BODY, '', self::SECRET, self::AT],
            'no signature in it' => [self::BODY, 't=1766400000', self::SECRET, self::AT],
            'a line break after it' => [self::BODY, self::HEADER."\n", self::SECRET, self::AT],
        ];
    }

    public function test_while_a_secret_is_changed_either_one_verifies(): void
    {
        $new = Webhook::sign(self::BODY, 'whsec_new', self::AT);
        $both = $new.','.explode(',', self::HEADER)[1];

        foreach (['whsec_new', self::SECRET] as $secret) {
            $this->assertSame(42, Webhook::event(self::BODY, $both, $secret, now: self::AT)->sequence);
        }
    }

    public function test_your_side_can_take_both_secrets_too(): void
    {
        foreach (['whsec_new', self::SECRET] as $secret) {
            $header = Webhook::sign(self::BODY, $secret, self::AT);
            $this->assertSame(42, Webhook::event(self::BODY, $header, ['whsec_new', self::SECRET], now: self::AT)->sequence);
        }

        $this->expectException(WebhookVerificationException::class);
        Webhook::event(self::BODY, Webhook::sign(self::BODY, 'whsec_other', self::AT), ['whsec_new', self::SECRET], now: self::AT);
    }

    /** @param string|list<string> $secret */
    #[DataProvider('blankSecrets')]
    public function test_a_blank_secret_is_never_taken(string|array $secret): void
    {
        $this->expectException(InvalidArgumentException::class);
        Webhook::event(self::BODY, Webhook::sign(self::BODY, '', self::AT), $secret, now: self::AT);
    }

    /** @return array<string, array{string|list<string>}> */
    public static function blankSecrets(): array
    {
        return ['blank' => [''], 'one of two' => [[self::SECRET, '']], 'a setting that is gone' => [[self::SECRET, getenv('SIMPLE_SIGNING_NO_SUCH_SETTING')]], 'none' => [[]]];
    }

    public function test_a_test_event_has_no_request(): void
    {
        $body = '{"id":"evt_1","type":"webhook.test","sequence":null,"environment":"sandbox","created_at":"2026-12-22T15:04:05.123Z","request":null,"recipient":null,"chain_head":null,"data":{}}';
        $event = Webhook::event($body, Webhook::sign($body, self::SECRET), self::SECRET);

        $this->assertNull($event->requestId);
        $this->assertNull($event->sequence);
        $this->assertSame([], $event->details);
    }

    public function test_a_signed_body_that_is_no_event_is_not_read_as_one(): void
    {
        $this->expectException(UnexpectedAnswerException::class);
        Webhook::event('[]', Webhook::sign('[]', self::SECRET), self::SECRET);
    }
}
