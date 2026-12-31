<?php

declare(strict_types=1);

namespace SimpleSigning\Tests\Support;

use PHPUnit\Framework\Assert;
use SimpleSigning\Exception\ConnectionException;
use SimpleSigning\Http\Request;
use SimpleSigning\Http\Response;
use SimpleSigning\Http\Transport;

/**
 * Answers calls with what a test lined up, and fails the test when the call, or the answer lined up for it, isn't what
 * the API's description says.
 */
final class DescribedApi implements Transport
{
    public const BASE = 'https://api.example.test';

    /** @var list<Request> */
    public array $calls = [];

    /** @var list<string> the operationIds that were called */
    public static array $operations = [];

    /** @var list<Response|ConnectionException> */
    private array $answers = [];

    public function __construct(private readonly OpenApi $api = new OpenApi) {}

    /** @param array<string, string> $headers */
    public function answers(int $status, mixed $body, array $headers = []): self
    {
        $this->answers[] = new Response($status, $headers, is_string($body) ? $body : (string) json_encode($body, JSON_THROW_ON_ERROR));

        return $this;
    }

    public function drops(): self
    {
        $this->answers[] = new ConnectionException('Simple Signing could not be reached: made up');

        return $this;
    }

    public function send(Request $request): Response
    {
        $this->calls[] = $request;
        Assert::assertStringStartsWith(self::BASE.'/v1/', $request->url);
        $url = parse_url(substr($request->url, strlen(self::BASE)));
        [$template, $operation] = $this->api->operation($request->method, $url['path']);
        self::$operations[] = $operation['operationId'];
        $call = "{$request->method} {$template}";

        parse_str($url['query'] ?? '', $query);
        $this->checkParameters($call, $operation['parameters'], $query, $request->headers);
        $this->checkBody($call, $operation, $request);

        $answer = array_shift($this->answers);
        Assert::assertNotNull($answer, "{$call}: no answer was lined up for it");
        if ($answer instanceof ConnectionException) {
            throw $answer;
        }
        $this->checkAnswer($call, $operation, $answer);

        return $answer;
    }

    /**
     * @param  list<array<string, mixed>>  $parameters
     * @param  array<string, mixed>  $query
     * @param  array<string, string>  $headers
     */
    private function checkParameters(string $call, array $parameters, array $query, array $headers): void
    {
        $known = ['query' => [], 'header' => []];
        foreach ($parameters as $parameter) {
            $known[$parameter['in']][$parameter['name']] = $parameter['schema'];
        }
        foreach ($query as $name => $value) {
            Assert::assertArrayHasKey($name, $known['query'], "{$call} has no parameter {$name}");
            $type = $this->api->resolve($known['query'][$name])['type'] ?? null;
            $value = $type === 'integer' && is_string($value) && ctype_digit($value) ? (int) $value : $value;
            Assert::assertSame([], $this->api->problems($value, $known['query'][$name], "{$call}?{$name}"));
        }
        foreach (array_diff_key($headers, array_flip(['Authorization', 'Accept', 'User-Agent', 'Content-Type'])) as $name => $value) {
            Assert::assertArrayHasKey($name, $known['header'], "{$call} has no header {$name}");
            Assert::assertSame([], $this->api->problems($value, $known['header'][$name], "{$call} {$name}"));
        }
    }

    /** @param array<string, mixed> $operation */
    private function checkBody(string $call, array $operation, Request $request): void
    {
        $content = $operation['requestBody']['content'] ?? null;
        if ($content === null) {
            Assert::assertNull($request->body, "{$call} takes no body");

            return;
        }
        $type = explode(';', $request->headers['Content-Type'] ?? '')[0];
        Assert::assertArrayHasKey($type, $content, "{$call} takes no {$type}");
        $body = $type === 'application/json'
            ? json_decode((string) $request->body, flags: JSON_THROW_ON_ERROR)
            : self::parts($request);
        Assert::assertSame([], $this->api->problems($body, $content[$type]['schema'], $call));
        Assert::assertSame([], $this->api->unknownNames($body, $content[$type]['schema']), "{$call} has no such name");
    }

    /** @param array<string, mixed> $operation */
    private function checkAnswer(string $call, array $operation, Response $answer): void
    {
        // Any call can meet a 500: the guide lists it, and the description doesn't.
        if ($answer->status >= 500 && ! isset($operation['responses'][$answer->status])) {
            return;
        }
        Assert::assertArrayHasKey($answer->status, $operation['responses'], "{$call} never answers {$answer->status}");
        $schema = $this->api->resolve($operation['responses'][$answer->status])['content']['application/json']['schema'] ?? null;
        if ($schema !== null) {
            Assert::assertSame([], $this->api->problems(json_decode($answer->body), $schema, "{$call} {$answer->status}"));
        }
    }

    /** What a multipart body holds, by the names of its parts, read the way a server reads it. */
    private static function parts(Request $request): object
    {
        Assert::assertSame(1, preg_match('/boundary=(\S+)$/', $request->headers['Content-Type'], $m));
        $pieces = explode("--{$m[1]}", (string) $request->body);
        Assert::assertSame('', array_shift($pieces));
        Assert::assertSame("--\r\n", array_pop($pieces));
        $parts = [];
        foreach ($pieces as $piece) {
            [$head, $value] = explode("\r\n\r\n", $piece, 2);
            Assert::assertSame(1, preg_match('/ name="([^"]+)"/', $head, $name));
            $parts[$name[1]] = substr($value, 0, -2);
        }

        return (object) $parts;
    }
}
