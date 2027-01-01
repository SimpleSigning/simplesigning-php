# Simple Signing for PHP

[Simple Signing](https://simplesigning.com) is an electronic signature service with an API. Your program sends a PDF, the
people you name sign it on a page of their own, by email or inside your site, and you get back the signed PDF, sealed
against changes, with a certificate that says who signed and when.

This is its official PHP package: send a template or a PDF of your own, follow it, and download the result, in a few lines.
It works in any PHP project, with or without a framework. It needs PHP 8.3 or later with the curl extension, and brings no
other packages.

- [The API's guide](https://simplesigning.com/developers), with every piece of a request explained
- [The reference](https://simplesigning.com/developers/reference), with every call

## Install

```bash
composer config repositories.simplesigning vcs https://github.com/SimpleSigning/simplesigning-php
composer require simplesigning/simplesigning-php
```

The first line tells Composer where the package is, since it isn't on Packagist yet.

You need an API key. The guide says [how to get one](https://simplesigning.com/developers). Start with a sandbox key,
`ssk_sandbox_…`: it signs nothing for real, and its PDFs are marked as tests. Keep the key on your server, never in a web
page or in your code.

## Send your first request

Make a template on the site first: upload your PDF, place the boxes on it, and publish it. "Use in your code" there lists
the template's key and the key of every box. Your program then sends only who signs and what goes in the boxes:

<!-- example: send -->
```php
$client = new SimpleSigning\Client(getenv('SIMPLE_SIGNING_API_KEY'));

$sent = $client->requests->send([
    'template' => 'consulting-agreement',
    'external_id' => 'engagement-1187',
    'recipients' => [
        ['role' => 'client', 'name' => 'Dana Whitfield', 'email' => 'dana@example.org'],
    ],
    'values' => [
        'company' => 'Whitfield Bakery',
        'fee' => '2500',
    ],
], idempotencyKey: 'engagement-1187');

$signingUrl = $sent->recipient('client')->signingUrl;
```

Send the person to `$signingUrl`, or [show it in your own page](https://simplesigning.com/developers). Anyone who has the
link can sign as them, so don't store it or log it. To have Simple Signing mail everyone their link instead, add
`'delivery' => 'email'`.

**The idempotency key** is an id of your own for this sending. The same call again with the same key never sends twice,
even after a crash. It answers with the request, and `$sent->replayed` says so. The body has to be the same to the byte,
so if yours can change between two tries, build its JSON once, store it, and give `send()` that string.

Each time, it also answers with new signing links, and **the links from before end at once**, even for somebody who is
signing right then. So repeat it to finish a sending that was interrupted, never to show the page again: that's
[below](#a-new-signing-link).

**Read `$sent->unknownFields`.** It lists the ids in your `values` that no box has: a misspelled one prints nothing.

## Send a PDF without a template

For a document you send only once, place the boxes in your code:

<!-- example: document -->
```php
$document = $client->documents->upload('agreement.pdf');

$sent = $client->requests->send([
    'document' => $document->id,
    'title' => 'Consulting agreement',
    'external_id' => 'engagement-1187',
    'units' => 'top_left_points',
    'roles' => [
        ['id' => 'client', 'label' => 'Client', 'signs' => 'by_link'],
    ],
    'recipients' => [
        ['role' => 'client', 'name' => 'Dana Whitfield', 'email' => 'dana@example.org'],
    ],
    'fields' => [
        [
            'id' => 'client_signature', 'type' => 'signature', 'role' => 'client', 'required' => true,
            'page' => 0, 'rect' => [72, 642, 240, 30], 'label' => 'Client signature',
        ],
    ],
], idempotencyKey: 'engagement-1187');
```

`rect` is where the box goes: left, top, width and height in points, 72 to the inch, from the page's top-left corner.
`page` counts from 0.

## A new signing link

When the person comes back later, ask for a new link. The one before ends at once, so ask only when they're there.

<!-- example: link -->
```php
$request = $client->requests->get($requestId);

if ($request->recipient('client')->canSign()) {
    $signingUrl = $client->requests->newSigningUrl($request->id, $request->recipient('client')->id);
}
```

## Open the signing page faster

When you show the signing page in a frame on your site, the browser can fetch its files before the person gets there.
Put this address in a hidden frame on the page before. It holds nothing about a request or a person, and it's the same for
everybody, so keep it for a day:

<!-- example: files -->
```php
$filesUrl = $client->signingPageFiles();
```

## Hear when it's signed

A signed PDF is ready some seconds after the last signature. Two ways tell you so, and both give the same events.

**A webhook** calls your server. Add your address in the dashboard, or with a call, and keep the secret it answers with:

<!-- example: endpoint -->
```php
$endpoint = $client->call('POST', '/v1/webhook-endpoints', body: [
    'url' => 'https://example.com/hooks/signing',
    'events' => ['request.completed', 'recipient.declined'],
]);

$secret = $endpoint['secret']; // shown only now
```

At that address, check each delivery before you act on it:

<!-- example: webhook -->
```php
use SimpleSigning\Exception\WebhookVerificationException;
use SimpleSigning\Webhook;

try {
    $event = Webhook::event(
        file_get_contents('php://input'),
        $_SERVER['HTTP_SIMPLE_SIGNING_SIGNATURE'] ?? null,
        getenv('SIMPLE_SIGNING_WEBHOOK_SECRET'),
    );
} catch (WebhookVerificationException) {
    http_response_code(400);
    exit;
}

if ($event->type === 'request.completed') {
    // Put $event->requestId in your queue, and download the file from there.
}

http_response_code(204);
```

Give it the raw body, not JSON your framework has read and written again. Answer within 10 seconds and do the work
afterwards. The same event can come twice, so handle each `$event->id` once. Leave a type you don't know alone.

**The event feed** works from anywhere, your own computer included. Keep the `sequence` of the last event you handled:

<!-- example: events -->
```php
foreach ($client->events->since($lastSequence) as $event) {
    if ($event->type === 'request.completed') {
        echo "{$event->externalId} is signed\n";
    }
    $lastSequence = $event->sequence;
}
```

## Download the signed PDF

<!-- example: download -->
```php
use SimpleSigning\FileKind;

$client->requests->download($requestId)->saveTo('signed.pdf');

$client->requests->download($requestId, FileKind::Document, waitSeconds: 30)->saveTo('form.pdf');
```

The first is the signed document with its certificate of completion: who signed, when, and from where. Keep it as your
evidence. The second is the signed document alone, to pass on to somebody who shouldn't get the signers' email addresses
and devices. It's made when it's first asked for, so give it some seconds. Each is checked against its SHA-256.

## More time, or an end

<!-- example: void -->
```php
$client->requests->extend($requestId, new DateTimeImmutable('+30 days'));

$client->requests->void($requestId, 'The fee changed; a new agreement follows.');
```

## Find a request

<!-- example: list -->
```php
$page = $client->requests->list(externalId: 'engagement-1187');

foreach ($page->requests as $request) {
    echo "{$request->id} {$request->status}\n";
}
```

## Try it with nobody at a browser

In the sandbox your program can sign for a recipient, so a test of yours can go from start to end:

<!-- example: simulate -->
```php
$client->requests->simulateSigning($requestId, $recipientId, signature: 'Dana Whitfield');
```

## Errors

Everything this package throws about a call is a `SimpleSigning\Exception\SimpleSigningException`.

| Exception | When |
|---|---|
| `ValidationException` | 422: something in the body is wrong, and nothing was sent. `errors` names each by its path |
| `ConflictException` | 409: refused in the state it's in. `errorCode` says why: `not_ready`, `completed`, `not_open` |
| `AuthenticationException` | 401: the key is missing, wrong or revoked |
| `PermissionException` | 403: the key may not make this call |
| `NotFoundException` | 404: no such thing in the key's environment |
| `RateLimitException` | 429: too many calls. Wait `retryAfter` seconds |
| `BadRequestException` | 400: the body wasn't JSON |
| `ServerException` | 500 and up: try again later |
| `ConnectionException` | no answer came: the call may have worked or not |
| `UnexpectedAnswerException` | an answer that can't be right, such as a file that doesn't match its SHA-256 |
| `WebhookVerificationException` | a webhook that isn't from Simple Signing, was changed, or is too old |

All but the last three are an `ApiException`, with `status`, `errorCode`, `apiMessage`, `errors`, `retryAfter` and `body`.

<!-- example: errors -->
```php
use SimpleSigning\Exception\ConflictException;
use SimpleSigning\Exception\ValidationException;

try {
    $client->requests->send($request, 'engagement-1187');
} catch (ValidationException $e) {
    foreach ($e->errors as $path => $problems) {
        echo "{$path}: {$problems[0]}\n"; // values.fee: Required: Monthly fee.
    }
} catch (ConflictException $e) {
    echo $e->errorCode;
}
```

`getMessage()` is safe to log: it names the call, the status and the paths, never the key or a value. `apiMessage` and
`errors` are sentences for a person, and can repeat a value you sent.

**What is tried again.** After no answer or a 5xx, a call is made once more, but only one that is safe to repeat:
reading, uploading, and sending a request, which goes out under the same idempotency key. Voiding, extending, a new
link and signing in the sandbox are made once. When one of those ends in a `ConnectionException`, read the request to see
where it stands. `new Client($key, retry: false)` turns the second try off.

## Settings

<!-- example: settings -->
```php
$client = new SimpleSigning\Client(
    getenv('SIMPLE_SIGNING_API_KEY'),
    timeout: 60,       // seconds for a whole call
    connectTimeout: 5, // seconds of it for connecting
);

$client->environment; // sandbox, staging or live: the key says which
```

To send the calls through your framework's HTTP client, or to answer them yourself in your tests, implement
`SimpleSigning\Http\Transport`, one method, and give it as `transport:`.

## Every other call

The package has a method for what most programs need. `call()` makes any other, with the same key and errors:

<!-- example: call -->
```php
$templates = $client->call('GET', '/v1/templates');
```

Every answer has its whole JSON in `data`, so a property the package doesn't name is there too: `$request->data['metadata']`.

## Working on this package

```bash
composer install
composer test
```

The tests hold every call and answer against the API's own description, in `tests/openapi`. `composer test-live` signs a
document from start to end with the sandbox key in `SIMPLE_SIGNING_API_KEY`.

## License

[MIT](LICENSE)
