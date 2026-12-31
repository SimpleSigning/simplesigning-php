<?php

declare(strict_types=1);

namespace SimpleSigning;

/** A page of requests, the newest first. Each has less in it than `requests->get()` answers. */
final class RequestPage extends Model
{
    /** @var list<SigningRequest> */
    public readonly array $requests;

    public readonly int $page;

    public readonly int $perPage;

    /** How many there are on all pages together */
    public readonly int $total;

    /** @param array<mixed> $data */
    public function __construct(array $data)
    {
        parent::__construct($data);
        $this->requests = array_map(
            fn (array $request) => new SigningRequest($request),
            array_values(array_filter((array) ($data['data'] ?? []), is_array(...))),
        );
        $this->page = (int) ($data['page'] ?? 1);
        $this->perPage = (int) ($data['per_page'] ?? 0);
        $this->total = (int) ($data['total'] ?? 0);
    }
}
