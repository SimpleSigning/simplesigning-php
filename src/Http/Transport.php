<?php

declare(strict_types=1);

namespace SimpleSigning\Http;

use SimpleSigning\Exception\ConnectionException;

/**
 * What makes the calls. The package brings one that uses PHP's curl extension; write your own to send them through your
 * framework's HTTP client, or to answer them in your tests.
 *
 * It must not follow a redirect, and it returns every answer, whatever its status.
 */
interface Transport
{
    /** @throws ConnectionException when no whole answer came back */
    public function send(Request $request): Response;
}
