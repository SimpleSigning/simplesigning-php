<?php

declare(strict_types=1);

namespace SimpleSigning;

/** The answer to sending: the request, with what is shown only this once. */
final class SentRequest extends SigningRequest
{
    /**
     * The ids in your `values` that no box has. Nothing was printed for them, so a misspelled one left its box blank.
     *
     * @var list<string>
     */
    public readonly array $unknownFields;

    /** What signs the deliveries to this request's own `callback_url`. Keep it: no other call shows it. */
    public readonly ?string $callbackSecret;

    /**
     * @param  array<mixed>  $data
     * @param  bool  $replayed  the request had been sent before with this idempotency key, and nothing was sent now
     */
    public function __construct(array $data, public readonly bool $replayed = false)
    {
        parent::__construct($data);
        $this->unknownFields = array_values(array_filter((array) ($data['unknown_fields'] ?? []), is_string(...)));
        $this->callbackSecret = $this->string('callback_secret');
    }

    /** The secret and the links are left out, so that dumping an answer never prints them. @return array<string, mixed> */
    public function __debugInfo(): array
    {
        return ['id' => $this->id, 'status' => $this->status, 'replayed' => $this->replayed, 'unknownFields' => $this->unknownFields];
    }
}
