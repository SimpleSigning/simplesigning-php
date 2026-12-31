<?php

declare(strict_types=1);

namespace SimpleSigning;

use DateTimeImmutable;

/** A request as it stands: who has signed, and whether the signed PDF is there. */
class SigningRequest extends Model
{
    /** `req_…` */
    public readonly string $id;

    /** `sent`, `completed`, `declined`, `voided` or `expired` */
    public readonly string $status;

    public readonly string $title;

    /** Your own id for it */
    public readonly ?string $externalId;

    public readonly ?DateTimeImmutable $expiresAt;

    public readonly ?DateTimeImmutable $completedAt;

    /** @var list<Recipient> */
    public readonly array $recipients;

    /** @param array<mixed> $data */
    public function __construct(array $data)
    {
        parent::__construct($data);
        $this->id = self::id($data, 'request');
        $this->status = (string) $this->string('status');
        $this->title = (string) $this->string('title');
        $this->externalId = $this->string('external_id');
        $this->expiresAt = $this->time('expires_at');
        $this->completedAt = $this->time('completed_at');
        $this->recipients = array_map(
            fn (array $recipient) => new Recipient($recipient),
            array_values(array_filter((array) ($data['recipients'] ?? []), is_array(...))),
        );
    }

    /** The first person in this role, or null when the request has none. */
    public function recipient(string $role): ?Recipient
    {
        foreach ($this->recipients as $recipient) {
            if ($recipient->role === $role) {
                return $recipient;
            }
        }

        return null;
    }

    /** Everyone has signed. The signed PDF follows seconds later: `hasSignedPdf()`. */
    public function isCompleted(): bool
    {
        return $this->status === 'completed';
    }

    /** The signed PDF is sealed and can be downloaded. */
    public function hasSignedPdf(): bool
    {
        return ! empty($this->data['files']['signed']);
    }

    /**
     * What stands in a box, or null when it holds nothing. A secret box answers `['masked' => true]`.
     */
    public function value(string $field): mixed
    {
        foreach ((array) ($this->data['values'] ?? []) as $value) {
            if (is_array($value) && ($value['field'] ?? null) === $field) {
                return $value['value'] ?? null;
            }
        }

        return null;
    }
}
