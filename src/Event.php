<?php

declare(strict_types=1);

namespace SimpleSigning;

use DateTimeImmutable;

/**
 * Something that happened to a request, as the event feed lists it and a webhook delivers it. It holds ids and no names,
 * answers or addresses: read the request for those.
 */
final class Event extends Model
{
    /** `evt_…`. The same event can reach you more than once: handle each id once. */
    public readonly string $id;

    /** Such as `request.completed`. Leave a type you don't know alone: new ones are added. */
    public readonly string $type;

    /** Its place in the environment's feed; null for a test event */
    public readonly ?int $sequence;

    public readonly ?string $requestId;

    /** Your own id for the request */
    public readonly ?string $externalId;

    public readonly ?string $recipientId;

    public readonly ?string $recipientRole;

    public readonly ?DateTimeImmutable $createdAt;

    /**
     * What this type adds, such as a completed request's `signed_pdf`
     *
     * @var array<mixed>
     */
    public readonly array $details;

    /** @param array<mixed> $data */
    public function __construct(array $data)
    {
        parent::__construct($data);
        $this->id = self::id($data, 'event');
        $this->type = (string) $this->string('type');
        $this->sequence = is_int($data['sequence'] ?? null) ? $data['sequence'] : null;
        $this->requestId = self::text($data['request']['id'] ?? null);
        $this->externalId = self::text($data['request']['external_id'] ?? null);
        $this->recipientId = self::text($data['recipient']['id'] ?? null);
        $this->recipientRole = self::text($data['recipient']['role'] ?? null);
        $this->createdAt = $this->time('created_at');
        $this->details = is_array($data['data'] ?? null) ? $data['data'] : [];
    }

    private static function text(mixed $value): ?string
    {
        return is_string($value) ? $value : null;
    }
}
