<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaFakturoid\Advances;

use Carbon\Carbon;
use Elcreator\aFina\Commerce\OrderSnapshot;
use Elcreator\aFina\Connections\Connection;
use Elcreator\aFinaFakturoid\Documents\DocumentRecorder;
use Elcreator\aFinaFakturoid\Exceptions\FakturoidException;
use Elcreator\aFinaFakturoid\Exceptions\NotOurOrder;
use Elcreator\aFinaFakturoid\Exceptions\OrderRefused;
use Elcreator\aFinaFakturoid\Exceptions\ReviewRequired;
use Elcreator\aFinaFakturoid\Exceptions\WaitingFor;
use Elcreator\aFinaFakturoid\Export\OrderReferences;
use Elcreator\aFinaFakturoid\Http\FakturoidClient;
use Elcreator\aFinaFakturoid\Invoice\InvoiceIssuer;
use Elcreator\aFinaFakturoid\Invoice\IssuedInvoice;
use Elcreator\aFinaFakturoid\Invoice\IssueIntent;
use Elcreator\aFinaFakturoid\Invoice\IssueIntents;
use Elcreator\aFinaFakturoid\Issuers\OrderClaims;
use Elcreator\aFinaFakturoid\Orders\OrderReader;
use Elcreator\aFinaFakturoid\Proforma\AdvanceScenario;
use Elcreator\aFinaFakturoid\Proforma\ProformaExporter;
use Elcreator\aFinaFakturoid\Review\ReviewQueue;
use Elcreator\aFinaFakturoid\Subjects\SubjectResolver;
use Elcreator\aFinaFakturoid\Support\CustomIds;
use Elcreator\aFinaFakturoid\Support\Dates;
use Elcreator\aFinaFakturoid\Support\Decimal;
use Elcreator\aFinaFakturoid\Support\Settings;
use Illuminate\Database\ConnectionInterface;

/**
 * The final invoice that settles a proforma's tax documents (spec §11.4, A.36), for a proforma issued under the
 * scenario `tax_document` only (`final_on_payment` has Fakturoid's paid final invoice, `manual` a person's):
 *
 * - **Triggers** (`advance.final_trigger`): `on_status`, an order update to `invoice.supply_statuses` (the date of
 *   taxable supply is the event's day); `manual`, `fakturoid:final-invoice` with `--supplied-on` (required, never
 *   today by default; LB-CZ-VAT-21); `on_full_payment`, the job `fakturoid.final` once the proforma is paid (the last payment's day).
 * - **Recovery first.** A sent create is only ever looked up by its custom_id (`…:final`) before anything else is
 *   sent; one found is recorded.
 * - **Checks.** The proforma's hold gate (an open hold waits on its review); a fresh read of the proforma: every
 *   payment's money is in the shop (its row captured, the package's own or a bank capture) and has its tax document,
 *   and the set equals the rows; otherwise the delivery waits (AWAITING_ADVANCE_DOCUMENTS on the order, woken when a
 *   tax document is recorded). Payments above the proforma's total are POSSIBLE_DUPLICATE_PAYMENT.
 * - **No second invoice.** A tax document already settled (`related_id`, A.36) names its final invoice, which is
 *   adopted; under the order's lock no invoice may exist (reference or sent intent).
 * - **The order claimed** for Fakturoid in aFina (OrderClaims) before anything is written; an issued one is adopted
 *   without it.
 * - **Payload.** The order as an invoice (`final_invoice`), `tax_document_ids` from the fresh read and `related_id`
 *   the proforma; recorded as the order's invoice in K44. `paid_advances` other than the sent set is the review
 *   FINAL_INVOICE_ADVANCES_MISMATCH (the invoice stays issued).
 */
final class FinalInvoices
{
    public const ON_STATUS = 'on_status';
    public const MANUAL = 'manual';
    public const ON_FULL_PAYMENT = 'on_full_payment';
    public const TRIGGERS = [self::ON_STATUS, self::MANUAL, self::ON_FULL_PAYMENT];

    public const ADVANCES_MISMATCH = 'FINAL_INVOICE_ADVANCES_MISMATCH';

    /** @param \Closure(Connection, object, array<string, mixed>, string): ?bool|null $dayWaits CaptureRecorder::dayWaits() */
    public function __construct(
        private readonly OrderReferences $references,
        private readonly ProformaExporter $proformas,
        private readonly InvoiceIssuer $issuer,
        private readonly IssueIntents $intents,
        private readonly Advances $advances,
        private readonly DocumentRecorder $documents,
        private readonly ReviewQueue $reviews,
        private readonly OrderReader $orders,
        private readonly Settings $settings,
        private readonly OrderClaims $claims = new OrderClaims(),
        private readonly ?\Closure $dayWaits = null,
    ) {
    }

    public static function trigger(Connection $connection, Settings $settings): string
    {
        $trigger = (string) $settings->get($connection, 'advance.final_trigger', self::ON_STATUS);

        return in_array($trigger, self::TRIGGERS, true) ? $trigger : self::MANUAL;
    }

    public static function operationKey(Connection $connection, OrderSnapshot $order): string
    {
        return self::operationKeyOf($connection->id(), $order->source, $order->localId);
    }

    public static function operationKeyOf(string $connectionId, string $orderSource, string $orderLocalId): string
    {
        return InvoiceIssuer::key('afinafakturoid/' . $connectionId . '/final_invoice.create/order-' . $orderSource . '-' . $orderLocalId);
    }

    /** Whether the order's proforma of this connection was issued under the scenario `tax_document`. */
    public function applies(Connection $connection, OrderSnapshot $order): bool
    {
        $terms = (array) ($this->references->proforma($connection, $order)?->metadata['proforma'] ?? []);

        return $this->references->issuedProforma($connection, $order) !== null && AdvanceScenario::fromTerms($terms)?->scenario === AdvanceScenario::TAX_DOCUMENT;
    }

    /**
     * @param string|null $suppliedOn the date of taxable supply, `Y-m-d`; required
     * @return array<string, mixed>
     * @throws WaitingFor|ReviewRequired|OrderRefused|NotOurOrder|FakturoidException
     */
    public function settle(Connection $connection, OrderSnapshot $order, FakturoidClient $client, string $trigger, ?string $suppliedOn, ?string $actor = null): array
    {
        $proforma = $this->references->issuedProforma($connection, $order);

        if ($proforma === null || !$this->applies($connection, $order)) {
            return ['skipped' => 'no_tax_document_proforma'];
        }

        $intent = $this->intents->find($connection->id(), self::operationKey($connection, $order));

        if (($invoice = $this->references->invoice($connection, $order)) !== null) {
            // Recorded, but the comparison of paid_advances did not finish: it runs now, from a fresh read.
            if ($intent !== null && (int) ($intent->terms['final_invoice_id'] ?? 0) > 0 && !isset($intent->terms['advances_checked_at'])) {
                return ['final_invoice_id' => (int) $intent->terms['final_invoice_id'], 'number' => $invoice->number, 'proforma_id' => $proforma->id, 'rechecked' => true]
                    + $this->compare($connection, $order, $client, $intent);
            }

            return ['skipped' => 'invoiced', 'invoice_id' => $invoice->id, 'number' => $invoice->number];
        }

        $site = (string) $this->settings->get(null, 'site', 'default');

        // Recovery first: a create that may have reached Fakturoid is only looked up, never sent again blindly.
        if ($intent !== null && $intent->mayExist()) {
            $found = $this->issuer->documents($client, $intent->customId, InvoiceIssuer::FINAL);

            if (count($found) === 1) {
                $kept = $this->issuer->kept($connection, $client, $intent);
                $emailDue = $kept !== null && $kept->emailDue && !$kept->adopted;
                $this->intents->issued($intent, (int) $found[0]['id'], null);

                return $this->record($connection, $order, $client, IssuedInvoice::fromApi($found[0], $order->currency, !$emailDue, $emailDue)->withMail($kept?->mailOrigin() ?? IssuedInvoice::OWN), $proforma->id, self::sentIds($intent->terms), true, $intent);
            }
        }

        if (!Dates::valid($suppliedOn)) {
            throw new OrderRefused(OrderRefused::TAXABLE_DATE_UNKNOWN, "The date of taxable supply of the final invoice of order {$order->localId} is not known; it is never taken from today.");
        }

        $hold = $this->proformas->holdFor($connection, $order, $client, $this->orders);

        if ($hold !== null) {
            throw new WaitingFor(WaitingFor::AWAITING_REVIEW, "The proforma of order {$order->localId} is held (" . implode(', ', $hold['fields']) . '); the final invoice is issued once the review item is closed.',
                [ReviewQueue::subject($hold['review_id'])]);
        }

        $taxDocuments = $this->taxDocuments($connection, $order, $client, $proforma);
        $first = (array) $client->get("invoices/{$taxDocuments[0]}.json")->data;
        $settledBy = (int) ($first['related_id'] ?? 0);

        // A tax document is settled by one final invoice only: the one Fakturoid names is the order's.
        if ($settledBy > 0) {
            $existing = (array) $client->get("invoices/{$settledBy}.json")->data;

            if (($existing['document_type'] ?? null) === InvoiceIssuer::FINAL) {
                $intent ??= $this->intents->open($connection, $order, InvoiceIssuer::FINAL, self::operationKey($connection, $order), CustomIds::finalInvoice($site, $order), $trigger, $actor);
                $this->intents->issued($intent, (int) $existing['id'], null);

                return $this->record($connection, $order, $client, IssuedInvoice::fromApi($existing, $order->currency, true), $proforma->id, $taxDocuments, true, $intent);
            }
        }

        $this->claims->claim($order, $connection, $actor);
        $intent ??= $this->intents->open($connection, $order, InvoiceIssuer::FINAL, self::operationKey($connection, $order), CustomIds::finalInvoice($site, $order), $trigger, $actor);
        $supplied = new \DateTimeImmutable($suppliedOn . ' 12:00:00', new \DateTimeZone((string) $this->settings->get($connection, 'fakturoid.timezone', 'Europe/Prague')));
        $draft = $this->proformas->finalDraft($connection, $order, $client, $intent->customId, $supplied);
        $payload = ['taxable_fulfillment_due' => $suppliedOn, 'tax_document_ids' => $taxDocuments, 'related_id' => $proforma->id] + $draft->payload;
        $final = $this->issuer->create($connection, $order, $payload, $client, $intent,
            ['total_minor' => $draft->total->amount_minor, 'currency' => $draft->total->currency, 'terms' => ['tax_document_ids' => $taxDocuments, 'supplied_on' => $suppliedOn]],
            function (ConnectionInterface $db) use ($connection, $order): void {
                if ($this->references->invoice($connection, $order) !== null
                    || $this->intents->mayExist($connection->id(), $order->source, $order->localId, InvoiceIssuer::INVOICE, $db)) {
                    throw new OrderRefused(OrderRefused::ORDER_INVOICED, "Order {$order->localId} has a Fakturoid invoice, or one is being issued; no final invoice is issued next to it.");
                }
            });

        return $this->record($connection, $order, $client, $final, $proforma->id, $taxDocuments, false, $intent);
    }

    /**
     * Parks the final invoice of `$order` on the reviews it waits for (`fakturoid.final`): its intent keeps them, and
     * the hourly `fakturoid:advances` queues the job again once all are closed (KR-47: closing a review wakes only
     * deliveries). Without a review (an order aFina has not given to a service yet) the next hourly pass queues it.
     *
     * @param list<array<string, string>> $wakeOn the WaitingFor subjects
     */
    public function park(Connection $connection, OrderSnapshot $order, string $suppliedOn, array $wakeOn): void
    {
        $ids = [];

        foreach ($wakeOn as $subject) {
            if (($subject['entity_type'] ?? null) === 'fakturoid_review' && (int) ($subject['entity_id'] ?? 0) > 0) {
                $ids[] = (int) $subject['entity_id'];
            }
        }

        $site = (string) $this->settings->get(null, 'site', 'default');
        $intent = $this->intents->open($connection, $order, InvoiceIssuer::FINAL, self::operationKey($connection, $order), CustomIds::finalInvoice($site, $order), self::ON_FULL_PAYMENT);
        $this->intents->mergeTerms($intent, ['waiting_reviews' => array_values(array_unique($ids)), 'waiting_supplied_on' => $suppliedOn]);
    }

    /**
     * The tax documents a sent create carried, as claim() stored them in the intent; empty when it stored none.
     *
     * @param array<string, mixed> $terms
     * @return list<int> sorted
     */
    private static function sentIds(array $terms): array
    {
        $ids = is_array($terms['tax_document_ids'] ?? null) ? array_values(array_filter(array_map('intval', $terms['tax_document_ids']), static fn (int $id) => $id > 0)) : [];
        sort($ids);

        return $ids;
    }

    /**
     * The proforma's tax documents from a fresh read, once every payment has one and its money is in the shop as it is
     * in Fakturoid now: a payment whose amount, currency or day differs from its captured row, or an open
     * PAYMENT_CHANGED or PAYMENT_REMOVED of the proforma, parks the final invoice on that review. A day alone that aFina
     * asks about parks it on the order until that question is closed; then the invoice goes on with Fakturoid's day.
     *
     * @return non-empty-list<int>
     * @throws WaitingFor|ReviewRequired
     */
    private function taxDocuments(Connection $connection, OrderSnapshot $order, FakturoidClient $client, IssuedInvoice $proforma): array
    {
        $data = (array) $client->get("invoices/{$proforma->id}.json")->data;
        $currency = strtoupper((string) ($data['currency'] ?? $proforma->currency));
        $rows = [];

        foreach ($this->advances->forProforma($connection->id(), $proforma->id) as $row) {
            $rows[(int) $row->payment_id] = $row;
        }

        $ids = [];
        $paid = 0;
        $missing = [];
        $blocking = [];
        $dayAsked = false;

        foreach (is_array($data['payments'] ?? null) ? $data['payments'] : [] as $payment) {
            $id = is_array($payment) ? (int) ($payment['id'] ?? 0) : 0;
            $row = $rows[$id] ?? null;
            $document = (int) ($payment['tax_document_id'] ?? 0);
            $amount = Decimal::minor($payment['amount'] ?? null, $currency);
            $paid += $amount ?? 0;
            // Null: aFina does not ask about the day, or more than the day differs.
            $dayWaits = $row === null || $this->dayWaits === null ? null : ($this->dayWaits)($connection, $row, $payment, $currency);
            $dayAsked = $dayAsked || $dayWaits === true;

            if ($dayWaits === null && $row !== null && $row->capture_status === Advances::CAPTURED && ($amount !== (int) $row->amount_minor || $currency !== strtoupper((string) $row->currency)
                || Dates::orNull($payment['paid_on'] ?? null) !== substr((string) $row->received_on, 0, 10))) {
                // The shop holds other money than Fakturoid shows now: a person settles it before anything is deducted.
                // An open one is kept as it is: retries must not count as repeats.
                $blocking[] = ($this->reviews->findOpen($connection->id(), ReviewRequired::PAYMENT_CHANGED, 'fakturoid_payment:' . $id)
                    ?? $this->reviews->raise($connection->id(), $connection->environment(), ReviewRequired::PAYMENT_CHANGED, 'fakturoid_payment:' . $id, [
                        'order_local_id' => $order->localId, 'proforma_id' => $proforma->id, 'payment_id' => $id, 'amount_minor' => $amount,
                        'paid_on' => Dates::orNull($payment['paid_on'] ?? null), 'captured_minor' => (int) $row->amount_minor]))->id;
            }

            if ($id <= 0 || $row === null || $row->capture_status !== Advances::CAPTURED || $document <= 0) {
                $missing[] = $id;
            } else {
                $ids[] = $document;
            }
        }

        foreach ($rows as $row) {
            foreach ([ReviewRequired::PAYMENT_CHANGED, ReviewRequired::PAYMENT_REMOVED] as $code) {
                $item = $this->reviews->findOpen($connection->id(), $code, 'fakturoid_payment:' . $row->payment_id);

                if ($item !== null) {
                    $blocking[] = $item->id;
                }
            }
        }

        if ($blocking !== []) {
            throw new WaitingFor(WaitingFor::AWAITING_REVIEW, "A payment on the proforma of order {$order->localId} changed or was removed in Fakturoid; the final invoice waits until a person settles it.",
                array_map(static fn (int $id) => ReviewQueue::subject($id), array_values(array_unique($blocking))));
        }

        if ($dayAsked) {
            // Woken by the read of the proforma that follows the answer (MoneyDecisions) or the day set back.
            throw new WaitingFor(WaitingFor::AWAITING_REVIEW, "The day of a payment on the proforma of order {$order->localId} changed in Fakturoid; the final invoice waits until aFina's review of it is closed.",
                [['source' => $order->source, 'entity_type' => 'order', 'entity_id' => $order->localId]]);
        }

        $total = Decimal::minor($data['total'] ?? null, $currency);

        if ($total !== null && $paid > $total) {
            throw new ReviewRequired(ReviewRequired::POSSIBLE_DUPLICATE_PAYMENT, "The proforma of order {$order->localId} holds more payments than its total; no final invoice is issued.",
                SubjectResolver::orderKey($order), ['order_local_id' => $order->localId, 'proforma_id' => $proforma->id, 'paid_minor' => $paid, 'total_minor' => $total]);
        }

        $captured = array_filter($rows, static fn (object $r) => in_array($r->capture_status, [Advances::CAPTURED, Advances::REMOVED], true));

        if ($ids === [] || $missing !== [] || count($ids) !== count($captured)) {
            throw new WaitingFor(WaitingFor::AWAITING_ADVANCE_DOCUMENTS, "Order {$order->localId} waits until every payment on its proforma has its tax document; then the final invoice is issued.",
                [['source' => $order->source, 'entity_type' => 'order', 'entity_id' => $order->localId]]);
        }

        sort($ids);

        return $ids;
    }

    /**
     * The final invoice recorded as the order's invoice, with its PDF and K44 document; `paid_advances` compared with
     * what was sent (none known is a mismatch too: never accepted unchecked). What the comparison needs is stored in
     * the intent before anything is recorded, and `advances_checked_at` only once it ran, so a failure in between
     * never skips it (settle() runs it on the next attempt).
     *
     * @param list<int> $sent sorted
     * @return array<string, mixed>
     */
    private function record(Connection $connection, OrderSnapshot $order, FakturoidClient $client, IssuedInvoice $final, int $proformaId, array $sent, bool $adopted,
        IssueIntent $intent): array
    {
        $intent = $this->intents->mergeTerms($intent, ['tax_document_ids' => $sent, 'final_invoice_id' => $final->id, 'advances_checked_at' => null,
            'waiting_reviews' => null, 'waiting_supplied_on' => null]);
        $terms = (array) ($this->references->proforma($connection, $order)?->metadata['proforma'] ?? []);
        $recorded = $this->documents->record($connection, $order, $final, $client, OrderReferences::ROLE_INVOICE, is_string($terms['legal_role'] ?? null) ? $terms['legal_role'] : null,
            final: true);

        return ['final_invoice_id' => $final->id, 'number' => $final->number, 'proforma_id' => $proformaId, 'document_id' => $recorded['document_id'] ?? null]
            + array_filter(['adopted' => $adopted ?: null]) + $this->compare($connection, $order, $client, $intent);
    }

    /**
     * `paid_advances` of the intent's final invoice from a fresh read, compared with the tax documents it stored; a
     * difference is FINAL_INVOICE_ADVANCES_MISMATCH. Marks the intent `advances_checked_at` once done.
     *
     * @return array<string, mixed>
     */
    private function compare(Connection $connection, OrderSnapshot $order, FakturoidClient $client, IssueIntent $intent): array
    {
        $finalId = (int) ($intent->terms['final_invoice_id'] ?? 0);
        $sent = self::sentIds($intent->terms);
        $detail = (array) $client->get("invoices/{$finalId}.json")->data;
        $advances = array_map(static fn ($a) => (int) (is_array($a) ? ($a['id'] ?? 0) : 0), is_array($detail['paid_advances'] ?? null) ? $detail['paid_advances'] : []);
        sort($advances);
        $out = ['tax_document_ids' => $advances];

        if ($sent === [] || $advances !== $sent) {
            $item = $this->reviews->raise($connection->id(), $connection->environment(), self::ADVANCES_MISMATCH, SubjectResolver::orderKey($order),
                ['order_local_id' => $order->localId, 'final_invoice_id' => $finalId, 'sent' => $sent, 'paid_advances' => $advances]);
            $out['review'] = self::ADVANCES_MISMATCH;
            $out['review_id'] = $item->id;
        }

        $this->intents->mergeTerms($intent, ['advances_checked_at' => Carbon::now()->format('Y-m-d H:i:s')]);

        return $out;
    }
}
