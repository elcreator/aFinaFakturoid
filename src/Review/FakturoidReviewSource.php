<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaFakturoid\Review;

use Carbon\Carbon;
use Elcreator\aFina\Review\ReviewException;
use Elcreator\aFina\Review\ReviewItem as InboxItem;
use Elcreator\aFina\Review\ReviewSource;
use Elcreator\aFinaFakturoid\Support\Lang;

/**
 * The package's review queue in aFina's Reviews tab, digest and health (aFina 0.1.19). Resolve and Dismiss go
 * through ReviewActions, as `fakturoid:reviews` does; for POSSIBLE_DUPLICATE_REFUND, Resolve is "both refunds are
 * real" (the refund is corrected) and Dismiss "a duplicate" (nothing is corrected).
 */
final class FakturoidReviewSource implements ReviewSource
{
    /**
     * @param \Closure(): ReviewQueue $queue
     * @param \Closure(): ReviewActions $actions
     */
    public function __construct(private readonly \Closure $queue, private readonly \Closure $actions)
    {
    }

    public function key(): string
    {
        return 'fakturoid';
    }

    public function label(): string
    {
        return Lang::key('reviews_label');
    }

    public function openCount(?\DateTimeInterface $since = null): int
    {
        return ($this->queue)()->openCount($since);
    }

    public function open(int $page, array $filters = []): array
    {
        $code = isset($filters['code']) && $filters['code'] !== '' ? (string) $filters['code'] : null;

        if ($code !== null && preg_match('~^[A-Z][A-Z0-9_]{2,63}$~', $code) !== 1) {
            return [];
        }

        return array_map(self::item(...), ($this->queue)()->openPage((max(1, $page) - 1) * self::PAGE_SIZE, self::PAGE_SIZE, $code));
    }

    public function resolve(string $id, string $actor, string $reason): void
    {
        ($this->actions)()->resolve(self::id($id), $actor, $reason);
    }

    public function dismiss(string $id, string $actor, string $reason): void
    {
        ($this->actions)()->dismiss(self::id($id), $actor, $reason);
    }

    /** The inbox's view of an item: a title and remedy from lang/en, details flattened to safe scalars. */
    public static function item(ReviewItem $item): InboxItem
    {
        $code = strtolower($item->code);
        $details = ['connection_id' => $item->connectionId] + ($item->count > 1 ? ['count' => $item->count] : []);

        foreach (ReviewQueue::safeDetails($item->details) as $key => $value) {
            $details[$key] = is_array($value) ? implode(', ', array_map(static fn ($v) => is_bool($v) ? ($v ? 'true' : 'false') : (string) $v, $value)) : $value;
        }

        return new InboxItem(
            (string) $item->id,
            $item->code,
            $item->subjectKey,
            Carbon::parse($item->createdAt),
            Lang::has("error_{$code}") ? Lang::get("error_{$code}") : Lang::get('review_title', ['code' => $item->code]),
            Lang::has("remedy_{$code}") ? Lang::get("remedy_{$code}") : Lang::get('review_remedy'),
            $details,
        );
    }

    private static function id(string $id): int
    {
        if (preg_match('~^[1-9]\d{0,17}$~', $id) !== 1) {
            throw new ReviewException(Lang::get('review_not_open', ['id' => '-']));
        }

        return (int) $id;
    }
}
