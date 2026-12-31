<?php

declare(strict_types=1);

namespace SimpleSigning;

use DateTimeImmutable;
use SimpleSigning\Exception\UnexpectedAnswerException;
use Throwable;

/**
 * What the answers have in common: a property for what most programs read, and `data` with all of it, as the API's
 * reference describes it.
 */
abstract class Model
{
    /** @param array<mixed> $data the whole answer */
    public function __construct(public readonly array $data) {}

    /** @param array<mixed> $data */
    protected static function id(array $data, string $what): string
    {
        return is_string($data['id'] ?? null) && $data['id'] !== ''
            ? $data['id']
            : throw new UnexpectedAnswerException("Simple Signing's answer has no id for the {$what}");
    }

    protected function string(string $name): ?string
    {
        return is_string($this->data[$name] ?? null) ? $this->data[$name] : null;
    }

    protected function time(string $name): ?DateTimeImmutable
    {
        $value = $this->string($name);
        try {
            return $value === null ? null : new DateTimeImmutable($value);
        } catch (Throwable) {
            return null;
        }
    }
}
