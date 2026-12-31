<?php

declare(strict_types=1);

namespace SimpleSigning\Api;

use Generator;
use SimpleSigning\Client;
use SimpleSigning\Event;
use SimpleSigning\EventPage;

/** What happened to your requests, in order and without gaps. It works from anywhere, your own computer included. */
final class Events
{
    /** @internal */
    public function __construct(private readonly Client $client) {}

    /**
     * One page of events.
     *
     * @param  int  $after  the `sequence` of the last event you handled, 0 for the start
     * @param  int  $limit  how many, up to 200
     */
    public function list(int $after = 0, int $limit = 100): EventPage
    {
        return new EventPage($this->client->call('GET', '/v1/events', ['after' => $after, 'limit' => $limit]));
    }

    /**
     * Every event since the last one you handled, however many pages that takes. Keep each one's `sequence` once you
     * have handled it, and start from there the next time.
     *
     * @return Generator<int, Event>
     */
    public function since(int $after = 0): Generator
    {
        do {
            $page = $this->list($after, 200);
            yield from $page->events;
            // A page that doesn't move on would be asked for forever.
            $more = $page->hasMore && $page->next > $after;
            $after = $page->next;
        } while ($more);
    }
}
