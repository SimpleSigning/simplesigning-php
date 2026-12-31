<?php

declare(strict_types=1);

namespace SimpleSigning\Tests;

use PHPUnit\Framework\TestCase;
use SimpleSigning\Client;
use SimpleSigning\Tests\Support\DescribedApi;

abstract class ClientTestCase extends TestCase
{
    protected const KEY = 'ssk_sandbox_made_up';

    protected DescribedApi $api;

    protected Client $client;

    /** @var list<float> how long the client waited, each time */
    protected array $waits = [];

    protected function setUp(): void
    {
        $this->api = new DescribedApi;
        $this->client = $this->client();
    }

    protected function client(bool $retry = true): Client
    {
        return new Client(self::KEY, DescribedApi::BASE.'/', retry: $retry, transport: $this->api, sleep: function (float $seconds): void {
            $this->waits[] = $seconds;
        });
    }

    /** @return array<string, mixed> */
    protected function sentBody(int $call = 0): array
    {
        return json_decode((string) $this->api->calls[$call]->body, true, flags: JSON_THROW_ON_ERROR);
    }
}
