<?php

declare(strict_types=1);

namespace SimpleSigning\Http;

/** One call as it goes out: every byte of it, so sending it twice sends the same. */
final class Request
{
    /** @param array<string, string> $headers */
    public function __construct(
        public readonly string $method,
        public readonly string $url,
        #[\SensitiveParameter] public readonly array $headers,
        #[\SensitiveParameter] public readonly ?string $body,
        public readonly float $connectTimeout,
        public readonly float $timeout,
    ) {}

    /** The key is left out, so that dumping a request never prints it. @return array<string, mixed> */
    public function __debugInfo(): array
    {
        return ['method' => $this->method, 'url' => $this->url, 'bytes' => strlen((string) $this->body)];
    }
}
