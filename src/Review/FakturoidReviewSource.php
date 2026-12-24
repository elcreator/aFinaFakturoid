<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaFakturoid\Review;

use Carbon\Carbon;
use Elcreator\aFina\Review\ResolvesWithAction;
use Elcreator\aFina\Review\ResolvesWithActionInputs;
use Elcreator\aFina\Review\ReviewAction;
use Elcreator\aFina\Review\ReviewException;
use Elcreator\aFina\Review\ReviewItem as InboxItem;
use Elcreator\aFina\Review\ReviewSources;
use Elcreator\aFina\Security\Permissions;
use Elcreator\aFinaFakturoid\Support\Lang;

/**
 * The package's review queue in aFina's Reviews tab, digest and health (aFina 0.1.19). Resolve and Dismiss go
 * through ReviewActions, as `fakturoid:reviews` does; for POSSIBLE_DUPLICATE_REFUND, Resolve is "both refunds are
 * real" (the refund is corrected) and Dismiss "a duplicate" (nothing is corrected).
 *
 * An item with decisions (ReviewActions::decisions()) offers them as actions only (aFina review actions), with a
 * warning where one sends or records money, so an operator never picks one through a generic button.
 */
class FakturoidReviewSource implements ResolvesWithAction
{
    /**
     * @param \Closure(): ReviewQueue $queue
     * @param \Closure(): ReviewActions $actions
     */
    public function __construct(private readonly \Closure $queue, protected readonly \Closure $actions)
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

        $actions = ($this->actions)();

        return array_map(static fn (ReviewItem $item) => self::item($item, $actions->decisions($item)),
            ($this->queue)()->openPage((max(1, $page) - 1) * self::PAGE_SIZE, self::PAGE_SIZE, $code));
    }

    public function find(string $id): ?InboxItem
    {
        $item = preg_match('~^[1-9]\d{0,17}$~', $id) === 1 ? ($this->queue)()->find((int) $id) : null;

        return $item !== null && $item->isOpen() ? self::item($item, ($this->actions)()->decisions($item)) : null;
    }

    public function resolveWith(string $id, string $action, string $actor, string $reason): void
    {
        ($this->actions)()->decide(self::id($id), $action, $actor, $reason, false);
    }

    public function resolve(string $id, string $actor, string $reason): void
    {
        ($this->actions)()->resolve(self::id($id), $actor, $reason);
    }

    public function dismiss(string $id, string $actor, string $reason): void
    {
        ($this->actions)()->dismiss(self::id($id), $actor, $reason);
    }

    /**
     * The inbox's view of an item: a title and remedy from lang/en, details flattened to safe scalars, and the
     * decisions it offers (ReviewActions::decisions()) as actions that alone close it.
     *
     * @param list<string> $decisions
     */
    public static function item(ReviewItem $item, array $decisions = []): InboxItem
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
            array_map(static fn (string $key) => new ReviewAction($key, Lang::get(self::actionKey($code, $key)),
                Lang::has(self::actionKey($code, $key) . '_confirm') ? Lang::get(self::actionKey($code, $key) . '_confirm') : '', ...self::inputs($key), ...self::guards($key)), $decisions),
            $decisions === [] ? InboxItem::CLOSABLE_ANY : InboxItem::CLOSABLE_ACTIONS_ONLY,
        );
    }

    /**
     * The fields of an action, on an aFina that takes them (ResolvesWithActionInputs): `allocate` asks for the amount
     * per line and, once the proposal was shown, its confirmation code; `record_external` for the Fakturoid document.
     *
     * @return array<string, mixed> named arguments of ReviewAction
     */
    private static function inputs(string $action): array
    {
        if (!in_array($action, [ReviewActions::ALLOCATE, ReviewActions::RECORD_EXTERNAL], true) || !interface_exists(ResolvesWithActionInputs::class)) {
            return [];
        }

        if ($action === ReviewActions::RECORD_EXTERNAL) {
            return ['inputs' => [['key' => ReviewActions::INPUT_DOCUMENT, 'type' => 'text', 'label' => Lang::get('review_input_document'), 'required' => true,
                'help' => Lang::get('review_input_document_help'), 'max_length' => 19]]];
        }

        return ['inputs' => [
            ['key' => ReviewActions::INPUT_ALLOCATION, 'type' => 'text', 'label' => Lang::get('review_input_allocation'), 'required' => true,
                'help' => Lang::get('review_input_allocation_help'), 'max_length' => 500],
            ['key' => ReviewActions::INPUT_CONFIRMATION, 'type' => 'text', 'label' => Lang::get('review_input_confirmation'),
                'help' => Lang::get('review_input_confirmation_help'), 'max_length' => 12],
        ]];
    }

    /**
     * Who may take an action, as far as this aFina can tell it (`permission` from 0.1.81, `peopleOnly` from 0.1.86): the
     * outcome of a correction needs the refund permission and a person.
     *
     * @return array<string, mixed> named arguments of ReviewAction
     */
    private static function guards(string $action): array
    {
        if (!in_array($action, ReviewActions::CORRECTION_OUTCOMES, true)) {
            return [];
        }

        return (property_exists(ReviewAction::class, 'permission') ? ['permission' => Permissions::REFUND] : [])
            + (defined(ReviewSources::class . '::FEATURES') && in_array('people_only', ReviewSources::FEATURES, true) ? ['peopleOnly' => true] : []);
    }

    /** The label key of an action: one of its own for the code when the same action reads otherwise elsewhere. */
    public static function actionKey(string $code, string $action): string
    {
        return Lang::has("review_action_{$code}_{$action}") ? "review_action_{$code}_{$action}" : "review_action_{$action}";
    }

    protected static function id(string $id): int
    {
        if (preg_match('~^[1-9]\d{0,17}$~', $id) !== 1) {
            throw new ReviewException(Lang::get('review_not_open', ['id' => '-']));
        }

        return (int) $id;
    }
}
