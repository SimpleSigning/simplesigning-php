<?php

declare(strict_types=1);

namespace SimpleSigning;

use RuntimeException;

/** A downloaded PDF, whose bytes match the SHA-256 the API sent with it. */
final class DownloadedFile
{
    public function __construct(
        public readonly string $contents,
        public readonly string $sha256,
    ) {}

    public function saveTo(string $path): void
    {
        if (@file_put_contents($path, $this->contents) !== strlen($this->contents)) {
            throw new RuntimeException("The file could not be written to {$path}");
        }
    }

    /** @return array<string, mixed> */
    public function __debugInfo(): array
    {
        return ['bytes' => strlen($this->contents), 'sha256' => $this->sha256];
    }
}
