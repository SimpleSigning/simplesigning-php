<?php

declare(strict_types=1);

namespace SimpleSigning\Tests;

use InvalidArgumentException;
use SimpleSigning\Tests\Support\Answers;

final class DocumentsAndEventsTest extends ClientTestCase
{
    public function test_it_uploads_a_pdf_byte_for_byte(): void
    {
        // Line breaks and a trailing one: what a careless multipart body would lose.
        $pdf = "%PDF-1.7\r\n\x00\xff--\r\n\r\n%%EOF\r\n";
        $path = sys_get_temp_dir().'/a "quoted" name.pdf';
        file_put_contents($path, $pdf);
        $this->api->answers(201, Answers::document());

        $document = $this->client->documents->upload($path, 'Work agreement');
        unlink($path);

        $body = (string) $this->api->calls[0]->body;
        $this->assertStringContainsString("filename=\"a %22quoted%22 name.pdf\"\r\nContent-Type: application/pdf\r\n\r\n{$pdf}\r\n--", $body);
        $this->assertStringContainsString("name=\"name\"\r\n\r\nWork agreement\r\n", $body);
        $this->assertSame(Answers::DOCUMENT, $document->id);
        $this->assertSame(1, $document->pageCount);
        $this->assertSame(hash('sha256', '%PDF made up'), $document->sha256);
    }

    public function test_an_upload_is_repeated_once_since_the_same_bytes_are_the_same_document(): void
    {
        $this->api->drops()->answers(200, Answers::document());

        $this->client->documents->uploadContents('%PDF made up', 'agreement.pdf');

        $this->assertSame($this->api->calls[0]->body, $this->api->calls[1]->body);
    }

    public function test_a_file_that_is_not_there_is_said_before_any_call(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('/no/such.pdf');
        $this->client->documents->upload('/no/such.pdf');
    }

    public function test_it_reads_a_document(): void
    {
        $this->api->answers(200, Answers::document());
        $this->assertSame('agreement.pdf', $this->client->documents->get(Answers::DOCUMENT)->name);
    }

    public function test_it_reads_every_event_since_the_last_one_over_as_many_pages_as_it_takes(): void
    {
        $this->api
            ->answers(200, ['data' => [Answers::event(8, 'recipient.signed'), Answers::event(9)], 'next' => '9', 'has_more' => true])
            ->answers(200, ['data' => [Answers::event(10, 'request.voided')], 'next' => '10', 'has_more' => false]);

        $events = iterator_to_array($this->client->events->since(7), false);

        $this->assertSame([8, 9, 10], array_map(fn ($event) => $event->sequence, $events));
        $this->assertStringEndsWith('/v1/events?after=7&limit=200', $this->api->calls[0]->url);
        $this->assertStringEndsWith('/v1/events?after=9&limit=200', $this->api->calls[1]->url);
        $this->assertSame('client', $events[0]->recipientRole);
        $this->assertSame(Answers::RECIPIENT, $events[0]->recipientId);
        $this->assertSame(Answers::REQUEST, $events[1]->requestId);
        $this->assertSame('engagement-1187', $events[1]->externalId);
        $this->assertSame(175636, $events[1]->details['signed_pdf']['bytes']);
        $this->assertSame('2026-12-28T14:11:13.917', $events[1]->createdAt?->format('Y-m-d\TH:i:s.v'));
    }

    public function test_a_page_that_does_not_move_on_ends_the_reading(): void
    {
        $this->api->answers(200, ['data' => [], 'next' => '7', 'has_more' => true]);

        $this->assertSame([], iterator_to_array($this->client->events->since(7), false));
        $this->assertCount(1, $this->api->calls);
    }
}
