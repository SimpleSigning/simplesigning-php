<?php

declare(strict_types=1);

namespace SimpleSigning\Tests\Support;

/** Answers in the API's shapes, with made-up people. */
final class Answers
{
    public const REQUEST = 'req_01kd28v6gnabp6ps3w8jqbwtsy';

    public const RECIPIENT = 'rcp_01kd2rb7rs39whe00849r8216x';

    public const DOCUMENT = 'doc_01kd2v6c7d8e9f0g1h2j3k4m5n';

    /** @param array<string, mixed> $with @return array<string, mixed> */
    public static function request(array $with = []): array
    {
        return [
            'id' => self::REQUEST,
            'status' => 'sent',
            'sealing' => null,
            'environment' => 'sandbox',
            'delivery' => 'embedded',
            'title' => 'Consulting agreement',
            'external_id' => 'engagement-1187',
            'metadata' => ['client' => '1187'],
            'expires_at' => '2027-01-21T15:04:05Z',
            'completed_at' => null,
            'chain_head' => str_repeat('a', 64),
            'files' => ['signed' => null],
            'recipients' => [self::recipient()],
            'values' => [
                ['field' => 'fee', 'value' => '2500', 'set_by' => 'sender'],
                ['field' => 'pin', 'value' => ['masked' => true], 'set_by' => 'sender'],
            ],
            ...$with,
        ];
    }

    /** @param array<string, mixed> $with @return array<string, mixed> */
    public static function recipient(array $with = []): array
    {
        return [
            'id' => self::RECIPIENT,
            'role' => 'client',
            'role_label' => 'Client',
            'order' => 1,
            'turn_started' => true,
            'name' => 'Dana Whitfield',
            'email' => 'dana@example.org',
            'status' => 'pending',
            'signed_at' => null,
            'declined_at' => null,
            ...$with,
        ];
    }

    /** @param array<string, mixed> $with @return array<string, mixed> */
    public static function sent(array $with = []): array
    {
        return self::request([
            'recipients' => [self::recipient(['signing_url' => 'https://sign.example.test/s/one'])],
            'unknown_fields' => [],
            ...$with,
        ]);
    }

    /** @return array<string, mixed> */
    public static function document(): array
    {
        return [
            'id' => self::DOCUMENT,
            'name' => 'agreement.pdf',
            'title' => 'agreement',
            'sha256' => hash('sha256', '%PDF made up'),
            'bytes' => 12,
            'catalog' => false,
            'page_count' => 1,
            'pages' => [['width' => 612, 'height' => 792]],
            'form_fields' => [],
            'parts' => null,
            'created_at' => '2026-12-22T15:04:05Z',
        ];
    }

    /** @return array<string, mixed> */
    public static function event(int $sequence, string $type = 'request.completed'): array
    {
        return [
            'id' => "evt_{$sequence}",
            'type' => $type,
            'sequence' => $sequence,
            'environment' => 'sandbox',
            'created_at' => '2026-12-28T14:11:13.917Z',
            'request' => ['id' => self::REQUEST, 'status' => 'completed', 'external_id' => 'engagement-1187', 'metadata' => null],
            'recipient' => $type === 'recipient.signed' ? ['id' => self::RECIPIENT, 'role' => 'client'] : null,
            'chain_head' => str_repeat('b', 64),
            'data' => $type === 'request.completed'
                ? ['signed_pdf' => ['sha256' => str_repeat('c', 64), 'bytes' => 175636]]
                : (object) [],
        ];
    }

    /** @return array<string, mixed> a request as the guide's quickstart sends it */
    public static function toSend(): array
    {
        return [
            'document' => self::DOCUMENT,
            'title' => 'Consulting agreement',
            'delivery' => 'embedded',
            'external_id' => 'engagement-1187',
            'units' => 'top_left_points',
            'recipients' => [['role' => 'client', 'name' => 'Dana Whitfield', 'email' => 'dana@example.org']],
            'roles' => [['id' => 'client', 'label' => 'Client', 'signs' => 'by_link']],
            'fields' => [
                ['id' => 'client_signature', 'type' => 'signature', 'role' => 'client', 'required' => true,
                    'page' => 0, 'rect' => [72, 642, 240, 30], 'label' => 'Client signature'],
                ['id' => 'fee', 'type' => 'text', 'role' => 'sender', 'required' => true, 'read_only' => true,
                    'page' => 0, 'rect' => [72, 216, 160, 16], 'label' => 'Monthly fee',
                    'format' => ['kind' => 'number', 'prefix' => '$', 'group' => ',', 'decimals' => 2]],
            ],
            'values' => ['fee' => '2500'],
        ];
    }
}
