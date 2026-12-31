<?php

declare(strict_types=1);

namespace SimpleSigning;

/** An uploaded PDF. */
final class Document extends Model
{
    /** `doc_…`, what a request names as its `document` */
    public readonly string $id;

    public readonly string $name;

    public readonly string $sha256;

    public readonly int $pageCount;

    /** @param array<mixed> $data */
    public function __construct(array $data)
    {
        parent::__construct($data);
        $this->id = self::id($data, 'document');
        $this->name = (string) $this->string('name');
        $this->sha256 = (string) $this->string('sha256');
        $this->pageCount = (int) ($data['page_count'] ?? 0);
    }
}
