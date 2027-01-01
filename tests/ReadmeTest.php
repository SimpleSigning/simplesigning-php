<?php

declare(strict_types=1);

namespace SimpleSigning\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use SimpleSigning\Event;
use SimpleSigning\Tests\Support\Answers;
use SimpleSigning\Webhook;

/** Runs the README's examples as they stand there, against the API's description. */
final class ReadmeTest extends ClientTestCase
{
    public function test_every_php_example_has_a_name_and_a_test(): void
    {
        $readme = (string) file_get_contents(__DIR__.'/../README.md');
        $this->assertSame(substr_count($readme, "```php\n"), count(self::examples()));
        $this->assertEqualsCanonicalizing([...array_keys(self::calls()), 'webhook', 'settings'], array_keys(self::examples()));
    }

    /** @param list<array{int, mixed, 2?: array<string, string>}> $answers @param list<string> $calls */
    #[DataProvider('calls')]
    public function test_an_example_makes_the_calls_it_says(string $name, array $answers, array $calls, string $prints = ''): void
    {
        foreach ($answers as $answer) {
            $this->api->answers(...$answer);
        }
        $folder = sys_get_temp_dir().'/readme-'.bin2hex(random_bytes(6));
        mkdir($folder);
        file_put_contents("{$folder}/agreement.pdf", '%PDF made up');
        $here = (string) getcwd();
        chdir($folder);
        ob_start();
        try {
            $variables = $this->runExample($name);
        } finally {
            $printed = (string) ob_get_clean();
            chdir($here);
            $files = array_diff((array) scandir($folder), ['.', '..', 'agreement.pdf']);
            array_map(fn ($file) => unlink("{$folder}/{$file}"), [...$files, 'agreement.pdf']);
            rmdir($folder);
        }

        $this->assertSame($calls, array_map(
            fn ($call) => $call->method.' '.parse_url($call->url, PHP_URL_PATH),
            $this->api->calls,
        ));
        $this->assertSame($prints, $printed);
        match ($name) {
            'send' => $this->assertSame('https://sign.example.test/s/one', $variables['signingUrl']),
            'link' => $this->assertSame('https://sign.example.test/s/two', $variables['signingUrl']),
            'files' => $this->assertSame('https://sign.example.test/s/files/one', $variables['filesUrl']),
            'endpoint' => $this->assertSame('whsec_made_up', $variables['secret']),
            'events' => $this->assertSame(9, $variables['lastSequence']),
            'download' => $this->assertSame(['form.pdf', 'signed.pdf'], array_values($files)),
            default => null,
        };
    }

    /** @return array<string, array{0: string, 1: list<mixed>, 2: list<string>, 3?: string}> */
    public static function calls(): array
    {
        $request = '/v1/requests/'.Answers::REQUEST;
        $recipient = $request.'/recipients/'.Answers::RECIPIENT;
        $file = ['X-Content-SHA256' => hash('sha256', '%PDF')];
        $page = ['data' => [Answers::event(8, 'recipient.signed'), Answers::event(9)], 'next' => '9', 'has_more' => false];
        $list = ['data' => [Answers::request(['template' => null, 'created_at' => null])], 'page' => 1, 'per_page' => 25, 'total' => 1];
        $endpoint = [
            'id' => 'whep_1', 'url' => 'https://example.com/hooks/signing', 'events' => ['request.completed', 'recipient.declined'],
            'created_at' => '2026-12-22T15:04:05Z', 'paused_at' => null, 'paused_reason' => null, 'failing' => false,
            'last_delivery' => null, 'previous_secret_expires_at' => null, 'secret' => 'whsec_made_up',
        ];

        return [
            'send' => ['send', [[201, Answers::sent()]], ['POST /v1/requests']],
            'document' => ['document', [[201, Answers::document()], [201, Answers::sent()]], ['POST /v1/documents', 'POST /v1/requests']],
            'link' => ['link', [[200, Answers::request()], [200, ['recipient' => Answers::RECIPIENT, 'signing_url' => 'https://sign.example.test/s/two', 'request' => Answers::request()]]], ["GET {$request}", "POST {$recipient}/signing-url"]],
            'files' => ['files', [[200, ['files_url' => 'https://sign.example.test/s/files/one']]], ['GET /v1/signing-page']],
            'endpoint' => ['endpoint', [[201, $endpoint]], ['POST /v1/webhook-endpoints']],
            'events' => ['events', [[200, $page]], ['GET /v1/events'], "engagement-1187 is signed\n"],
            'download' => ['download', [[200, '%PDF', $file], [200, '%PDF', $file]], ["GET {$request}/files/signed", "GET {$request}/files/document"]],
            'void' => ['void', [[200, Answers::request()], [200, Answers::request()]], ["POST {$request}/extend", "POST {$request}/void"]],
            'list' => ['list', [[200, $list]], ['GET /v1/requests'], Answers::REQUEST." sent\n"],
            'simulate' => ['simulate', [[200, Answers::request()]], ["POST {$recipient}/simulate"]],
            'errors' => ['errors', [[422, ['message' => 'Required: Monthly fee.', 'errors' => ['values.fee' => ['Required: Monthly fee.']]]]], ['POST /v1/requests'], "values.fee: Required: Monthly fee.\n"],
            'call' => ['call', [[200, ['data' => [], 'page' => 1, 'per_page' => 25, 'total' => 0]]], ['GET /v1/templates']],
        ];
    }

    public function test_the_webhook_example_verifies_a_delivery(): void
    {
        $body = (string) json_encode(Answers::event(1));
        $example = str_replace("file_get_contents('php://input')", '$body', self::examples()['webhook']);
        putenv('SIMPLE_SIGNING_WEBHOOK_SECRET=whsec_made_up');
        $_SERVER['HTTP_SIMPLE_SIGNING_SIGNATURE'] = Webhook::sign($body, 'whsec_made_up');
        try {
            eval($example);
        } finally {
            unset($_SERVER['HTTP_SIMPLE_SIGNING_SIGNATURE']);
            putenv('SIMPLE_SIGNING_WEBHOOK_SECRET');
        }
        /** @var Event $event */
        $this->assertSame('request.completed', $event->type);
    }

    public function test_the_settings_example_makes_a_client(): void
    {
        putenv('SIMPLE_SIGNING_API_KEY='.self::KEY);
        eval(self::examples()['settings']);
        putenv('SIMPLE_SIGNING_API_KEY');
        $this->assertSame('sandbox', $client->environment);
    }

    /** @return array<string, mixed> the variables it left */
    private function runExample(string $name): array
    {
        $client = $this->client;
        $requestId = Answers::REQUEST;
        $recipientId = Answers::RECIPIENT;
        $lastSequence = 7;
        $request = Answers::toSend();
        // The one that makes its own client gets this one.
        eval(preg_replace('/^\$client = new .*;$/m', '', self::examples()[$name]));

        return get_defined_vars();
    }

    /** @return array<string, string> */
    private static function examples(): array
    {
        preg_match_all('/<!-- example: (\w+) -->\n```php\n(.*?)```/s', (string) file_get_contents(__DIR__.'/../README.md'), $m);

        return array_combine($m[1], $m[2]);
    }
}
