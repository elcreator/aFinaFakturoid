<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaFakturoid\Invoice;

use Carbon\Carbon;
use Elcreator\aFina\Commerce\OrderSnapshot;
use Elcreator\aFina\Connections\Connection;
use Elcreator\aFinaFakturoid\Inbound\DocumentStates;
use Elcreator\aFinaFakturoid\Support\Locks;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\DB;

/**
 * The package's intents to create a Fakturoid document (table `fakturoid_issue_intents`), one per connection and
 * operation key, recorded before the operation runs:
 *
 * - the custom_id is fixed by the first attempt, so a later attempt and the recovery of a lost one look up the value
 *   that was sent, whatever the order or the settings say by then;
 * - right before each POST, claim() records what is sent (variable symbol, total, terms) under the order's named
 *   lock, after a guard that refuses what may not exist next to it (rule 4: an invoice next to a proforma); an
 *   attempt that did not leave puts the previous values back (restore());
 * - issued() binds the Fakturoid document;
 * - hold() keeps a difference of the order from what was sent under its review, accept() the difference a person
 *   accepted by closing that review.
 *
 * No lock is held while a request is in flight.
 */
final class IssueIntents
{
    public const TABLE = 'fakturoid_issue_intents';

    public const PENDING = 'pending';
    public const ISSUED = 'issued';

    public function __construct(private readonly ?string $db = null)
    {
    }

    /** Records the intent unless it exists, outside any transaction, and answers it. */
    public function open(Connection $connection, OrderSnapshot $order, string $documentType, string $operationKey, string $customId, ?string $trigger = null, ?string $actor = null): IssueIntent
    {
        $now = Carbon::now();
        $this->db()->table(self::TABLE)->insertOrIgnore([
            'connection_id' => $connection->id(),
            'environment' => $connection->environment(),
            'order_source' => $order->source,
            'order_local_id' => $order->localId,
            'document_type' => $documentType,
            'operation_key' => $operationKey,
            'custom_id' => $customId,
            'status' => self::PENDING,
            'trigger' => $trigger === null ? null : substr($trigger, 0, 16),
            'actor' => $actor === null ? null : substr($actor, 0, 64),
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        return $this->find($connection->id(), $operationKey) ?? throw new \RuntimeException('The issue intent was not stored.');
    }

    public function reload(IssueIntent $intent): IssueIntent
    {
        $row = $this->db()->table(self::TABLE)->where('id', $intent->id)->first();

        return $row === null ? $intent : IssueIntent::fromRow($row);
    }

    /** @param list<string> $fields the difference held (for people), `$fingerprint` its identity, under review `$reviewId` */
    public function hold(IssueIntent $intent, array $fields, string $fingerprint, int $reviewId): void
    {
        $this->db()->table(self::TABLE)->where('id', $intent->id)->update(['changed_fields' => mb_strcut(implode(',', $fields), 0, 191, 'UTF-8'),
            'held_fingerprint' => $fingerprint, 'hold_review_id' => $reviewId, 'updated_at' => Carbon::now()]);
    }

    /** A closed review accepted the difference `$fingerprint`: the gate does not raise it again. */
    public function accept(IssueIntent $intent, string $fingerprint): void
    {
        $this->db()->table(self::TABLE)->where('id', $intent->id)->update(['accepted_fingerprint' => $fingerprint, 'updated_at' => Carbon::now()]);
    }

    public function find(string $connectionId, string $operationKey): ?IssueIntent
    {
        $row = $this->db()->table(self::TABLE)->where('connection_id', $connectionId)->where('operation_key', $operationKey)->first();

        return $row === null ? null : IssueIntent::fromRow($row);
    }

    /** The operation key the document was issued under; null for one the package did not issue. */
    public function keyOf(string $connectionId, int $documentId): ?string
    {
        $key = $this->db()->table(self::TABLE)->where('connection_id', $connectionId)->where('document_id', $documentId)->value('operation_key');

        return $key === null ? null : (string) $key;
    }

    /** Whether a document of the type may exist for the order: an intent of it was sent, or issued. */
    public function mayExist(string $connectionId, string $orderSource, string $orderLocalId, string $documentType, ?ConnectionInterface $db = null): bool
    {
        return ($db ?? $this->db())->table(self::TABLE)->where('connection_id', $connectionId)->where('order_source', $orderSource)
            ->where('order_local_id', $orderLocalId)->where('document_type', $documentType)
            ->where(static fn ($q) => $q->where('status', self::ISSUED)->orWhereNotNull('sent_at'))->exists();
    }

    public function installed(): bool
    {
        return $this->db()->getSchemaBuilder()->hasTable(self::TABLE);
    }

    /**
     * The order's intents to create an invoice, proforma or final invoice, in any connection, whatever became of them.
     *
     * @return list<IssueIntent>
     */
    public function createdFor(string $environment, string $orderSource, string $orderLocalId): array
    {
        return $this->db()->table(self::TABLE)->where('order_local_id', $orderLocalId)->where('order_source', $orderSource)->where('environment', $environment)
            ->whereIn('document_type', [InvoiceIssuer::INVOICE, InvoiceIssuer::PROFORMA, InvoiceIssuer::FINAL])
            ->orderBy('id')->get()->map(static fn (object $row) => IssueIntent::fromRow($row))->all();
    }

    /** Whether another intent of the order and type than `$intent` may exist (sent or issued): one correction per invoice. */
    public function othersMayExist(IssueIntent $intent, ?ConnectionInterface $db = null): bool
    {
        return ($db ?? $this->db())->table(self::TABLE)->where('connection_id', $intent->connectionId)->where('order_source', $intent->orderSource)
            ->where('order_local_id', $intent->orderLocalId)->where('document_type', $intent->documentType)->where('id', '!=', $intent->id)
            ->where(static fn ($q) => $q->where('status', self::ISSUED)->orWhereNotNull('sent_at'))->exists();
    }

    /**
     * Intents of the order, in any connection, whose document may exist in Fakturoid (sent or issued); a null source
     * matches the order id in any shop (an order the shop no longer knows).
     *
     * @return list<IssueIntent>
     */
    public function mayExistFor(?string $orderSource, string $orderLocalId, string $documentType): array
    {
        return $this->mayExistQuery($orderLocalId, $documentType)->when($orderSource !== null, static fn ($q) => $q->where('order_source', $orderSource))
            ->orderBy('id')->get()->map(static fn (object $row) => IssueIntent::fromRow($row))->all();
    }

    /**
     * The distinct shops and connections (`[order_source, connection_id]`) with an intent that may exist for the order
     * id, other than `$exceptSource`; at most `$limit`, so a caller can tell one from several without reading them all.
     *
     * @return list<array{0: string, 1: string}>
     */
    public function mayExistOwners(string $orderLocalId, string $documentType, ?string $exceptSource, int $limit): array
    {
        return $this->mayExistQuery($orderLocalId, $documentType)->when($exceptSource !== null, static fn ($q) => $q->where('order_source', '!=', $exceptSource))
            ->select(['order_source', 'connection_id'])->distinct()->orderBy('order_source')->orderBy('connection_id')->limit($limit)->get()
            ->map(static fn (object $row) => [(string) $row->order_source, (string) $row->connection_id])->all();
    }

    private function mayExistQuery(string $orderLocalId, string $documentType): \Illuminate\Database\Query\Builder
    {
        return $this->db()->table(self::TABLE)->where('order_local_id', $orderLocalId)->where('document_type', $documentType)
            ->where(static fn ($q) => $q->where('status', self::ISSUED)->orWhereNotNull('sent_at'));
    }

    /** The document was proven absent in Fakturoid after the send window: nothing of the intent may exist any more. */
    public function forget(IssueIntent $intent): void
    {
        $this->db()->table(self::TABLE)->where('id', $intent->id)->where('status', self::PENDING)->update(['sent_at' => null, 'updated_at' => Carbon::now()]);
    }

    /**
     * Records what the attempt is about to send, under the order's lock and, with a variable symbol, its lock too.
     * `$guard` runs first under those locks and throws to stop the send. Answers the values restore() puts back.
     *
     * @param array{variable_symbol?: ?string, total_minor?: ?int, currency?: ?string, terms?: array<string, mixed>} $values
     * @param \Closure(ConnectionInterface): void $guard
     * @return array<string, mixed>
     */
    public function claim(IssueIntent $intent, array $values, \Closure $guard, \DateTimeInterface $now): array
    {
        return $this->db()->transaction(function (ConnectionInterface $db) use ($intent, $values, $guard, $now): array {
            Locks::hold($db, self::orderLock($intent->connectionId, $intent->orderSource, $intent->orderLocalId));
            $symbol = $values['variable_symbol'] ?? null;

            if ($symbol !== null) {
                Locks::hold($db, self::symbolLock($intent->connectionId, $symbol));
            }

            $guard($db);
            $row = $db->table(self::TABLE)->where('id', $intent->id)->first() ?? throw new \RuntimeException('The issue intent is gone.');
            $previous = ['variable_symbol' => $row->variable_symbol, 'total_minor' => $row->total_minor, 'currency' => $row->currency, 'terms' => $row->terms,
                'sent_at' => $row->sent_at, 'first_sent_at' => $row->first_sent_at];
            $at = Carbon::instance(\DateTime::createFromInterface($now));

            $db->table(self::TABLE)->where('id', $intent->id)->update([
                'variable_symbol' => $symbol,
                'total_minor' => $values['total_minor'] ?? null,
                'currency' => $values['currency'] ?? null,
                'terms' => json_encode($values['terms'] ?? [], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
                'sent_at' => $at,
                'first_sent_at' => $row->first_sent_at ?? $at,
                'updated_at' => Carbon::now(),
            ]);

            return $previous;
        });
    }

    /** The attempt did not leave: what it claimed is given back, so it binds and blocks nothing. */
    public function restore(IssueIntent $intent, array $previous): void
    {
        $this->db()->table(self::TABLE)->where('id', $intent->id)->where('status', self::PENDING)
            ->update($previous + ['updated_at' => Carbon::now()]);
    }

    /**
     * Merges `$values` into the intent's terms (null removes a key), keeping what claim() stored; answers the intent
     * as stored now.
     *
     * @param array<string, mixed> $values
     */
    public function mergeTerms(IssueIntent $intent, array $values): IssueIntent
    {
        $row = $this->db()->table(self::TABLE)->where('id', $intent->id)->first();
        $terms = is_string($row?->terms) ? json_decode($row->terms, true) : null;
        $terms = array_filter(array_merge(is_array($terms) ? $terms : [], $values), static fn ($v) => $v !== null);
        $this->db()->table(self::TABLE)->where('id', $intent->id)->update(['terms' => json_encode($terms, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
            'updated_at' => Carbon::now()]);

        return $this->reload($intent);
    }

    /**
     * Intents of a document type whose terms name `$key`, oldest first (a final invoice parked on reviews, FK08).
     *
     * @return list<IssueIntent>
     */
    public function withTerm(string $documentType, string $key, int $afterId, int $limit): array
    {
        return array_map(static fn (object $row) => IssueIntent::fromRow($row), $this->db()->table(self::TABLE)->where('document_type', $documentType)
            ->where('terms', 'like', '%' . json_encode($key) . '%')->where('id', '>', $afterId)->orderBy('id')->limit($limit)->get()->all());
    }

    public function issued(IssueIntent $intent, int $documentId, ?string $variableSymbol): void
    {
        $this->db()->table(self::TABLE)->where('id', $intent->id)->update([
            'status' => self::ISSUED,
            'document_id' => $documentId,
            'issued_variable_symbol' => $variableSymbol === null ? null : substr($variableSymbol, 0, 32),
            'updated_at' => Carbon::now(),
        ]);
    }

    /**
     * Other intents of the connection holding the variable symbol: sent and not settled yet, or issued as a document
     * Fakturoid has not reported paid, cancelled or removed. Read under the symbol's lock (claim()), so an intent
     * about to be sent elsewhere is seen even before Fakturoid's search knows its document.
     *
     * @return list<int> the intents' ids
     */
    public function holding(ConnectionInterface $db, string $connectionId, string $symbol, int $exceptId, DocumentStates $states): array
    {
        $rows = $db->table(self::TABLE)->where('connection_id', $connectionId)->where('id', '!=', $exceptId)
            ->where(static fn ($q) => $q->where('variable_symbol', $symbol)->orWhere('issued_variable_symbol', $symbol))
            ->where(static fn ($q) => $q->where('status', self::ISSUED)->orWhereNotNull('sent_at'))->limit(50)->get();
        $held = [];

        foreach ($rows as $row) {
            $state = $row->document_id === null ? null : $states->find($connectionId, (int) $row->document_id);

            if ($state === null || !in_array($state['status'] ?? null, DocumentStates::SETTLED, true)) {
                $held[] = (int) $row->id;
            }
        }

        return $held;
    }

    public static function orderLock(string $connectionId, string $orderSource, string $orderLocalId): string
    {
        return 'afinafakturoid:order-doc:' . $connectionId . ':' . rawurlencode($orderSource) . ':' . rawurlencode($orderLocalId);
    }

    public static function symbolLock(string $connectionId, string $symbol): string
    {
        return 'afinafakturoid:vs:' . $connectionId . ':' . $symbol;
    }

    private function db(): ConnectionInterface
    {
        return DB::connection($this->db);
    }
}
