<?php

declare(strict_types=1);

namespace SimpleSigning\Api;

use InvalidArgumentException;
use SimpleSigning\Client;
use SimpleSigning\Document;

/** The PDFs you send for signature. */
final class Documents
{
    /** @internal */
    public function __construct(private readonly Client $client) {}

    /**
     * Uploads a PDF. The same bytes again answer with the same document, so nothing is stored twice.
     *
     * @param  string|null  $name  what to call it; the file's own name when left out
     */
    public function upload(string $path, ?string $name = null): Document
    {
        $contents = is_file($path) ? @file_get_contents($path) : false;

        return $contents === false
            ? throw new InvalidArgumentException("The PDF can't be read: {$path}")
            : $this->uploadContents($contents, basename($path), $name);
    }

    /** Uploads a PDF you have in memory. */
    public function uploadContents(#[\SensitiveParameter] string $contents, string $filename, ?string $name = null): Document
    {
        do {
            $boundary = 'simplesigning-'.bin2hex(random_bytes(16));
        } while (str_contains($contents, $boundary));

        $body = '';
        if ($name !== null) {
            $body .= "--{$boundary}\r\nContent-Disposition: form-data; name=\"name\"\r\n\r\n{$name}\r\n";
        }
        $filename = str_replace(['"', "\r", "\n"], ['%22', '%0D', '%0A'], $filename);
        $body .= "--{$boundary}\r\nContent-Disposition: form-data; name=\"file\"; filename=\"{$filename}\"\r\n"
            ."Content-Type: application/pdf\r\n\r\n{$contents}\r\n--{$boundary}--\r\n";

        $response = $this->client->send('POST', '/v1/documents', body: $body, headers: [
            'Content-Type' => "multipart/form-data; boundary={$boundary}",
        ], repeatable: true);

        return new Document(Client::decoded($response, 'POST /v1/documents'));
    }

    public function get(string $id): Document
    {
        return new Document($this->client->call('GET', '/v1/documents/'.Client::id($id)));
    }
}
