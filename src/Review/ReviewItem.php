<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaFakturoid\Review;

use Carbon\Carbon;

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
        /** The moments of the two texts above, which are in local time: whole seconds since 1970 UTC. */
        public ?int $createdTs = null,
        public ?int $updatedTs = null,
        /** The time zone the item is told in (IANA); of its decision once closed. Null: not known. */
        public ?string $dayZone = null,
        public ?string $dayZoneFrom = null,
    ) {
    }

    public function raised(): Carbon
    {
        return $this->createdTs === null ? Carbon::parse($this->createdAt) : Carbon::createFromTimestamp($this->createdTs, date_default_timezone_get());
    }

    /** When it was last raised again, or closed. */
    public function changed(): Carbon
    {
        return $this->updatedTs === null ? Carbon::parse($this->updatedAt) : Carbon::createFromTimestamp($this->updatedTs, date_default_timezone_get());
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
