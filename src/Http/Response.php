<?php

declare(strict_types=1);

namespace SimpleSigning\Http;

final class Response
{
    /** @var array<string, string> by lower-case name */
    private readonly array $headers;

    /** @param array<string, string> $headers */
    public function __construct(
        public readonly int $status,
        array $headers,
        public readonly string $body,
    ) {
        $this->headers = array_change_key_case($headers, CASE_LOWER);
    }

    public function header(string $name): ?string
    {
        return $this->headers[strtolower($name)] ?? null;
    }

    /** The JSON object or list in the body, or null when it holds anything else. @return array<mixed>|null */
    public function json(): ?array
    {
        $value = json_decode($this->body, true);

        return is_array($value) ? $value : null;
    }
}
