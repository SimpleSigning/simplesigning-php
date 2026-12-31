<?php

declare(strict_types=1);

namespace SimpleSigning\Tests;

use DateTimeImmutable;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use SimpleSigning\Client;
use SimpleSigning\Exception\AuthenticationException;
use SimpleSigning\Exception\ConflictException;
use SimpleSigning\Exception\ValidationException;
use SimpleSigning\FileKind;
use SimpleSigning\Webhook;

/**
 * One signing from start to end against the real API, with a sandbox key in SIMPLE_SIGNING_API_KEY (and another address
 * in SIMPLE_SIGNING_BASE_URL, if you have one). `composer test-live` runs it. Nobody is mailed anything.
 */
#[Group('live')]
final class LiveTest extends TestCase
{
    private Client $client;

    protected function setUp(): void
    {
        $key = (string) getenv('SIMPLE_SIGNING_API_KEY');
        if ($key === '') {
            $this->markTestSkipped('SIMPLE_SIGNING_API_KEY is not set.');
        }
        $this->client = new Client($key, getenv('SIMPLE_SIGNING_BASE_URL') ?: Client::BASE_URL);
        $this->assertSame('sandbox', $this->client->environment, 'This test signs, so it takes a sandbox key alone.');
    }

    public function test_from_the_upload_to_the_signed_pdf(): void
    {
        $client = $this->client;
        $last = 0;
        foreach ($client->events->since() as $event) {
            $last = $event->sequence;
        }

        $document = $client->documents->uploadContents(self::pdf(), 'agreement.pdf', 'Agreement');
        $this->assertSame(1, $document->pageCount);
        $this->assertSame($document->id, $client->documents->uploadContents(self::pdf(), 'agreement.pdf', 'Agreement')->id);
        $this->assertSame($document->sha256, $client->documents->get($document->id)->sha256);

        $ours = 'php-'.bin2hex(random_bytes(6));
        $request = [...Support\Answers::toSend(), 'document' => $document->id, 'external_id' => $ours];
        $request['values']['fees'] = 'misspelled';
        $sent = $client->requests->send($request, $ours);
        $this->assertFalse($sent->replayed);
        $this->assertSame(['fees'], $sent->unknownFields);
        $signer = $sent->recipient('client');
        $this->assertNotNull($signer);
        $this->assertTrue($signer->canSign());
        $this->assertStringStartsWith('http', (string) $signer->signingUrl);

        $again = $client->requests->send($request, $ours);
        $this->assertTrue($again->replayed);
        $this->assertSame($sent->id, $again->id);
        $this->assertSame([$sent->id], array_column($client->requests->list(externalId: $ours)->requests, 'id'));

        $this->assertNotSame($signer->signingUrl, $client->requests->newSigningUrl($sent->id, $signer->id));
        $until = new DateTimeImmutable('+60 days 12:00 UTC');
        $this->assertEquals($until, $client->requests->extend($sent->id, $until)->expiresAt);

        try {
            $client->requests->download($sent->id);
            $this->fail('Nobody has signed yet.');
        } catch (ConflictException $e) {
            $this->assertSame('not_ready', $e->errorCode);
        }

        $client->requests->simulateSigning($sent->id, $signer->id, 'Dana Whitfield');
        $signed = $client->requests->download($sent->id, waitSeconds: 60);
        $form = $client->requests->download($sent->id, FileKind::Document, waitSeconds: 60);
        $this->assertStringStartsWith('%PDF', $signed->contents);
        $this->assertStringStartsWith('%PDF', $form->contents);
        $this->assertNotSame($signed->sha256, $form->sha256);

        $request = $client->requests->get($sent->id);
        $this->assertTrue($request->isCompleted());
        $this->assertTrue($request->hasSignedPdf());
        $this->assertTrue($request->recipient('client')?->hasSigned());
        $this->assertSame('2500', $request->value('fee'));

        $types = [];
        foreach ($client->events->since((int) $last) as $event) {
            if ($event->externalId === $ours) {
                $types[] = $event->type;
                $body = (string) json_encode($event->data);
                $this->assertSame($event->id, Webhook::event($body, Webhook::sign($body, 'whsec_made_up'), 'whsec_made_up')->id);
                if ($event->type === 'request.completed') {
                    $this->assertSame($signed->sha256, $event->details['signed_pdf']['sha256']);
                }
            }
        }
        $this->assertSame(['request.sent', 'recipient.turn_started', 'request.extended', 'recipient.signed', 'request.completed'], $types);

        try {
            $client->requests->void($sent->id, 'Too late.');
            $this->fail('It is completed.');
        } catch (ConflictException $e) {
            $this->assertSame('completed', $e->errorCode);
        }
    }

    public function test_voiding_declining_and_being_refused(): void
    {
        $client = $this->client;
        $request = [...Support\Answers::toSend(), 'document' => $client->documents->uploadContents(self::pdf(), 'agreement.pdf')->id];

        $this->assertSame('voided', $client->requests->void($client->requests->send($request)->id, 'The fee changed.')->status);

        $declined = $client->requests->send($request);
        $signer = $declined->recipients[0]->id;
        $this->assertSame('declined', $client->requests->simulateDecline($declined->id, $signer, 'Not agreed.')->status);
        try {
            $client->requests->newSigningUrl($declined->id, $signer);
            $this->fail('It has ended.');
        } catch (ConflictException $e) {
            $this->assertNotNull($e->errorCode);
        }

        try {
            $client->requests->send(['values' => []] + $request);
            $this->fail('The fee is required.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('values.fee', $e->errors);
        }

        $this->expectException(AuthenticationException::class);
        (new Client('ssk_sandbox_not_one_of_yours', getenv('SIMPLE_SIGNING_BASE_URL') ?: Client::BASE_URL))->events->list();
    }

    /** A one-page PDF, written out here so that the test needs no file. */
    private static function pdf(): string
    {
        $text = 'BT /F1 16 Tf 72 700 Td (Consulting agreement) Tj ET';
        $objects = [
            '<< /Type /Catalog /Pages 2 0 R >>',
            '<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
            '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 612 792] /Contents 4 0 R /Resources << /Font << /F1 5 0 R >> >> >>',
            '<< /Length '.strlen($text)." >>\nstream\n{$text}\nendstream",
            '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>',
        ];
        $pdf = "%PDF-1.4\n";
        $table = '';
        foreach ($objects as $i => $object) {
            $table .= sprintf("%010d 00000 n \n", strlen($pdf));
            $pdf .= ($i + 1)." 0 obj\n{$object}\nendobj\n";
        }

        return $pdf."xref\n0 6\n0000000000 65535 f \n{$table}trailer\n<< /Size 6 /Root 1 0 R >>\nstartxref\n".strlen($pdf)."\n%%EOF\n";
    }
}
