<?php

declare(strict_types=1);

namespace SimpleSigning;

use DateTimeImmutable;

/** One person of a request. */
final class Recipient extends Model
{
    /** `rcp_…` */
    public readonly string $id;

    public readonly string $role;

    public readonly ?string $name;

    public readonly ?string $email;

    /** `pending`, `signed` or `declined` */
    public readonly string $status;

    public readonly ?DateTimeImmutable $signedAt;

    public readonly ?DateTimeImmutable $declinedAt;

    /**
     * Where they sign, in the answer to an embedded request's sending alone. Anyone who has it can sign as this person.
     */
    public readonly ?string $signingUrl;

    /** @param array<mixed> $data */
    public function __construct(array $data)
    {
        parent::__construct($data);
        $this->id = self::id($data, 'recipient');
        $this->role = (string) $this->string('role');
        $this->name = $this->string('name');
        $this->email = $this->string('email');
        $this->status = (string) $this->string('status');
        $this->signedAt = $this->time('signed_at');
        $this->declinedAt = $this->time('declined_at');
        $this->signingUrl = $this->string('signing_url');
    }

    public function hasSigned(): bool
    {
        return $this->status === 'signed';
    }

    /** They can sign now: they haven't signed or declined, and in a signing order their turn has come. */
    public function canSign(): bool
    {
        return $this->status === 'pending' && ($this->data['turn_started'] ?? false) === true;
    }

    /** The link is left out, so that dumping a recipient never prints it. @return array<string, mixed> */
    public function __debugInfo(): array
    {
        return ['id' => $this->id, 'role' => $this->role, 'status' => $this->status];
    }
}
