<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaFakturoid\Review;

/** One row of the review queue (`fakturoid_reviews`). */
final readonly class ReviewItem
{
    public const OPEN = 'open';
    public const RESOLVED = 'resolved';
    public const DISMISSED = 'dismissed';

    /** @param array<string, mixed> $details */
    public function __construct(
        public int $id,
        public string $connectionId,
        public string $environment,
        public string $code,
        public string $subjectKey,
        public array $details,
        public int $count,
        public string $status,
        public ?string $resolvedBy,
        public ?string $reason,
        public string $createdAt,
        public string $updatedAt,
    ) {
    }

    public function isOpen(): bool
    {
        return $this->status === self::OPEN;
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return get_object_vars($this);
    }
}
