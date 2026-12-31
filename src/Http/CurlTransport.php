<?php

declare(strict_types=1);

namespace SimpleSigning\Http;

use SimpleSigning\Exception\ConnectionException;

final class CurlTransport implements Transport
{
    public function send(#[\SensitiveParameter] Request $request): Response
    {
        $headers = [];
        $curl = curl_init();
        curl_setopt_array($curl, [
            CURLOPT_URL => $request->url,
            CURLOPT_CUSTOMREQUEST => $request->method,
            // "Expect" empty: without it curl waits up to a second before sending a large body.
            CURLOPT_HTTPHEADER => [
                ...array_map(fn ($name, $value) => "{$name}: {$value}", array_keys($request->headers), $request->headers),
                'Expect:',
            ],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT_MS => (int) round($request->connectTimeout * 1000),
            CURLOPT_TIMEOUT_MS => (int) round($request->timeout * 1000),
            CURLOPT_HEADERFUNCTION => function ($curl, string $line) use (&$headers): int {
                if (str_starts_with($line, 'HTTP/')) {
                    // A new answer begins: what came before was a proxy's, or a "100 Continue".
                    $headers = [];
                } elseif (str_contains($line, ':')) {
                    [$name, $value] = explode(':', $line, 2);
                    $headers[strtolower(trim($name))] = trim($value);
                }

                return strlen($line);
            },
        ]);
        if ($request->body !== null) {
            curl_setopt($curl, CURLOPT_POSTFIELDS, $request->body);
        }

        $body = curl_exec($curl);
        if (! is_string($body)) {
            throw new ConnectionException('Simple Signing could not be reached: '.curl_error($curl), curl_errno($curl));
        }

        return new Response((int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE), $headers, $body);
    }
}
