<?php

declare(strict_types=1);

namespace SimpleSigning;

/** A page of the event feed, the oldest event first. */
final class EventPage extends Model
{
    /** @var list<Event> */
    public readonly array $events;

    /** What to ask for next time: `events->list(after: $page->next)` */
    public readonly int $next;

    public readonly bool $hasMore;

    /** @param array<mixed> $data */
    public function __construct(array $data)
    {
        parent::__construct($data);
        $this->events = array_map(
            fn (array $event) => new Event($event),
            array_values(array_filter((array) ($data['data'] ?? []), is_array(...))),
        );
        $this->next = (int) ($data['next'] ?? 0);
        $this->hasMore = ($data['has_more'] ?? false) === true;
    }
}
