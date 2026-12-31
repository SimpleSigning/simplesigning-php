<?php

declare(strict_types=1);

namespace SimpleSigning\Tests;

use PHPUnit\Framework\TestCase;
use SimpleSigning\Client;
use SimpleSigning\Exception\ApiException;
use SimpleSigning\Exception\ConflictException;
use SimpleSigning\Exception\ConnectionException;
use SimpleSigning\Exception\UnexpectedAnswerException;
use SimpleSigning\Http\CurlTransport;
use SimpleSigning\Http\Request;
use SimpleSigning\Http\Response;
use SimpleSigning\Http\Transport;

/** The transport the package brings, against a real web server on this computer. */
final class TransportTest extends TestCase
{
    private static string $url;

    /** @var resource */
    private static $server;

    public static function setUpBeforeClass(): void
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        assert($socket !== false);
        $address = (string) stream_socket_get_name($socket, false);
        fclose($socket);

        $server = proc_open(
            [PHP_BINARY, '-S', $address, __DIR__.'/Support/server.php'],
            [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
            $pipes,
        );
        assert(is_resource($server));
        self::$server = $server;
        self::$url = "http://{$address}";
        for ($i = 0; $i < 100 && ! @fsockopen('127.0.0.1', (int) substr((string) strrchr($address, ':'), 1)); $i++) {
            usleep(50_000);
        }
    }

    public static function tearDownAfterClass(): void
    {
        proc_terminate(self::$server);
        proc_close(self::$server);
    }

    public function test_a_call_arrives_as_it_was_made(): void
    {
        $response = $this->send('/v1/requests?external_id=a%20b', 'POST', '{"title":"Año"}');
        $got = (array) $response->json();

        $this->assertSame(200, $response->status);
        $this->assertSame('abc', $response->header('x-content-sha256'));
        $this->assertSame('POST', $got['method']);
        $this->assertSame('/v1/requests?external_id=a%20b', $got['uri']);
        $this->assertSame('{"title":"Año"}', $got['body']);
        $this->assertSame('Bearer made up', $got['headers']['authorization']);
        $this->assertSame('application/json', $got['headers']['content-type']);
        $this->assertArrayNotHasKey('expect', $got['headers']);
    }

    public function test_an_uploaded_pdf_arrives_whole(): void
    {
        $pdf = "%PDF-1.7\r\n".random_bytes(300_000)."\r\n--\r\n%%EOF\r\n";
        $curl = new class implements Transport
        {
            public ?Response $answer = null;

            public function send(Request $request): Response
            {
                return $this->answer = (new CurlTransport)->send($request);
            }
        };
        try {
            (new Client('ssk_sandbox_made_up', self::$url, transport: $curl))->documents->uploadContents($pdf, 'an agreement.pdf', 'Work agreement');
            $this->fail('What this server answers is no document.');
        } catch (UnexpectedAnswerException) {
        }

        $got = (array) $curl->answer?->json();
        $this->assertSame(['name' => 'an agreement.pdf', 'sha256' => hash('sha256', $pdf)], $got['file']);
        $this->assertSame(['name' => 'Work agreement'], $got['form']);
    }

    public function test_a_refusal_comes_back_with_its_status_and_headers(): void
    {
        $response = $this->send('/refused');
        $this->assertSame(409, $response->status);
        $this->assertSame('5', $response->header('Retry-After'));
        $this->assertSame(ConflictException::class, ApiException::from('GET /refused', $response)::class);
    }

    public function test_a_redirect_is_not_followed_so_the_key_goes_nowhere_else(): void
    {
        $this->assertSame(302, $this->send('/moved')->status);
    }

    public function test_a_slow_answer_ends_at_the_timeout(): void
    {
        $start = microtime(true);
        try {
            $this->send('/slow', timeout: 0.3);
            $this->fail('It should have thrown.');
        } catch (ConnectionException) {
            $this->assertLessThan(2, microtime(true) - $start);
        }
    }

    public function test_half_an_answer_is_none(): void
    {
        $this->expectException(ConnectionException::class);
        $this->send('/cut-short');
    }

    public function test_nobody_there_is_a_connection_exception(): void
    {
        $this->expectException(ConnectionException::class);
        (new CurlTransport)->send(new Request('GET', 'http://127.0.0.1:1/', [], null, 1, 1));
    }

    private function send(string $path, string $method = 'GET', ?string $body = null, float $timeout = 5): Response
    {
        return (new CurlTransport)->send(new Request(
            $method,
            self::$url.$path,
            ['Authorization' => 'Bearer made up', ...($body === null ? [] : ['Content-Type' => 'application/json'])],
            $body,
            1,
            $timeout,
        ));
    }
}
