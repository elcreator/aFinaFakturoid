<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaFakturoid\Mcp;

use Elcreator\aFina\Admin\Access;
use Elcreator\aFina\Admin\AdminFailure;
use Elcreator\aFina\Admin\WriteGate;
use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Delivery\DeliveryQueries;
use Elcreator\aFina\Security\Permissions;
use Elcreator\aFinaFakturoid\Account\AccountSnapshots;
use Elcreator\aFinaFakturoid\Connections\FakturoidConnections;
use Elcreator\aFinaFakturoid\Delivery\OrdersSubscriber;
use Elcreator\aFinaFakturoid\Delivery\PaymentsSubscriber;
use Elcreator\aFinaFakturoid\Delivery\RefundsSubscriber;
use Elcreator\aFinaFakturoid\Exceptions\FakturoidException;
use Elcreator\aFinaFakturoid\Exceptions\NotOurOrder;
use Elcreator\aFinaFakturoid\Exceptions\ReviewRequired;
use Elcreator\aFinaFakturoid\Http\FakturoidClients;
use Elcreator\aFinaFakturoid\Inbound\PollRequests;
use Elcreator\aFinaFakturoid\Inbound\Poller;
use Elcreator\aFinaFakturoid\Invoice\InvoiceActions;
use Elcreator\aFinaFakturoid\Proforma\ProformaActions;
use Elcreator\aFinaFakturoid\Review\ReviewQueue;
use Elcreator\aFinaFakturoid\Support\Lang;
use Elcreator\aFinaFakturoid\aFinaFakturoidServiceProvider;
use Illuminate\Container\Container;

/**
 * What every aFinaFakturoid MCP tool does, as plain methods, following aFina's Admin\Operations: free of Laravel MCP
 * and eMCP, so permissions and the shape of every answer run in the ordinary test suite. Reads need `afina_view`,
 * actions `afina_manage`. Actions go through the services the console commands use. An action's reason is optional
 * (a missing one is logged as null, never filled in); the actor `mcp:<id>` is always recorded. Answers are built from
 * an allowlist: no credentials, tokens, raw Fakturoid bodies, error texts, or buyer names, emails and addresses.
 */
final class Operations
{
    private const ORDER_MAX = 191;

    /** Receipt keys that may be passed on: ids, document numbers and review codes. */
    private const RECEIPT = ['invoice_id', 'proforma_id', 'number', 'document_id', 'variable_symbol', 'scenario', 'drift_minor', 'connection_id'];

    /** @param WriteGate|null $gate the channel's extra condition for changes (the eMCP write gate for the tools) */
    public function __construct(private Container $app, private Access $access, private ?WriteGate $gate = null)
    {
    }

    /** Changes with the package version, so connected clients re-read the tool definitions after an update. */
    public static function revision(): string
    {
        return 'fakturoid-' . aFinaFakturoidServiceProvider::VERSION;
    }

    // ---------------------------------------------------------------- reads

    /**
     * Stored state only: no request to Fakturoid, so it costs no quota.
     *
     * @param array<string, mixed> $a
     */
    public function status(array $a): array
    {
        $this->access->require(Permissions::VIEW);
        $connections = $this->app->make(FakturoidConnections::class);
        $name = $this->text($a, 'connection', 191);

        if ($name === '') {
            $targets = $connections->all();
        } else {
            $one = $connections->resolve($name);
            $targets = is_string($one) ? throw AdminFailure::notFound($one) : [$one];
        }

        $poller = $this->app->make(Poller::class);
        $clients = $this->app->make(FakturoidClients::class);
        $reviews = $this->app->make(ReviewQueue::class);

        return [
            'enabled' => $poller->enabled(),
            'connections' => array_map(fn (Connection $c): array => $this->connectionView($c, $poller, $clients, $reviews), $targets),
        ];
    }

    // -------------------------------------------------------------- actions

    /** @param array<string, mixed> $a */
    public function invoiceIssue(array $a): array
    {
        [$order, $reason] = $this->issueArguments($a, 'This issues a Fakturoid invoice, a tax document that is never deleted. The buyer gets it by email when invoices are on in aFina\'s E-mail tab, or, on an aFina without that tab, with invoice.email on.');

        return $this->issued(fn () => $this->app->make(InvoiceActions::class)->issue($order, $reason, $this->access->actorId()), $order);
    }

    /** @param array<string, mixed> $a */
    public function proformaIssue(array $a): array
    {
        [$order, $reason] = $this->issueArguments($a, 'This issues a Fakturoid proforma, a payment request. The buyer gets it by email only when proformas are on in aFina\'s E-mail tab, or, on an aFina without that tab, only with proforma.email on; else it is yours to send.');

        return $this->issued(fn () => $this->app->make(ProformaActions::class)->issue($order, $reason, $this->access->actorId()), $order);
    }

    /** @param array<string, mixed> $a */
    public function poll(array $a): array
    {
        $this->writeGate();
        $this->access->require(Permissions::MANAGE);
        $reason = $this->text($a, 'reason', 500);
        $now = !array_key_exists('now', $a) || filter_var($a['now'], FILTER_VALIDATE_BOOLEAN);
        $queued = $this->app->make(PollRequests::class)->queue($this->text($a, 'connection', 191), $now);

        if (is_string($queued)) {
            throw AdminFailure::notFound($queued);
        }

        $this->log('aFinaFakturoid: poll requested', ['actor' => $this->access->actorId(), 'reason' => $reason === '' ? null : $reason, 'now' => $now, 'queued' => $queued]);

        return ['queued' => $queued, 'now' => $now];
    }

    // -------------------------------------------------------------- helpers

    /**
     * @param array<string, mixed> $a
     * @return array{0: string, 1: ?string} the order id and the optional reason
     */
    private function issueArguments(array $a, string $what): array
    {
        $this->writeGate();
        $this->access->require(Permissions::MANAGE);
        $order = $this->text($a, 'order', self::ORDER_MAX);

        if ($order === '') {
            throw AdminFailure::invalid('order', 'order is required.');
        }

        if (!filter_var($a['confirm'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
            throw AdminFailure::invalid('confirm', $what . ' Tell the owner exactly this and call again with confirm=true only after they agreed.');
        }

        return [$order, $this->text($a, 'reason', 500) ?: null];
    }

    /**
     * @param \Closure(): array<string, mixed> $issue
     * @return array<string, mixed>
     */
    private function issued(\Closure $issue, string $order): array
    {
        try {
            $receipt = $issue();
        } catch (ReviewRequired $e) {
            // Raised before a connection was chosen (e.g. proformas under several shops): nothing is in the queue.
            if ($e->reviewId === null) {
                throw AdminFailure::conflict("Issuing stopped ({$e->errorCode}), and no review item was raised: the order already has open documents that cannot be told apart. Ask the owner to settle the open documents of order {$order} in Fakturoid or in aFina, then issue again.", ['code' => $e->errorCode]);
            }

            throw AdminFailure::conflict("Issuing stopped: a review item was raised ({$e->errorCode}). A document of order {$order} may already exist in Fakturoid, so do not report that none was issued. Look at the item with afina.review.list; the owner checks Fakturoid and closes the item in aFina Reviews (or with afina.review.act when it offers actions). Issue again only after that.", ['code' => $e->errorCode]);
        } catch (NotOurOrder $e) {
            throw new AdminFailure('refused', $e->errorCode . ': ' . $e->getMessage() . ' ' . Lang::get((string) $e->remedy()), 409, ['code' => $e->errorCode]);
        } catch (FakturoidException $e) {
            $text = Lang::has($e->messageKey()) ? Lang::get($e->messageKey()) : 'Fakturoid refused or could not complete the request.';
            $remedy = $e->remedy();

            throw new AdminFailure('refused', $e->errorCode . ': ' . $text . ($remedy === null ? '' : ' ' . Lang::get($remedy)), 409, ['code' => $e->errorCode]);
        }

        if (isset($receipt['skipped'])) {
            throw AdminFailure::refused('Nothing was issued: ' . preg_replace('/[^a-z0-9_]/', '', strtolower((string) $receipt['skipped'])) . '.');
        }

        return ['order' => $order] + array_intersect_key($receipt, array_flip(self::RECEIPT))
            + ['reviews' => array_values(array_map('strval', (array) ($receipt['reviews'] ?? [])))];
    }

    /** @return array<string, mixed> */
    private function connectionView(Connection $connection, Poller $poller, FakturoidClients $clients, ReviewQueue $reviews): array
    {
        $queue = [];

        foreach ([PaymentsSubscriber::consumerId($connection->id()), RefundsSubscriber::consumerId($connection->id()), OrdersSubscriber::consumerId($connection->id())] as $consumer) {
            foreach ((new DeliveryQueries())->statusCounts($consumer) as $status => $count) {
                $queue[$status] = ($queue[$status] ?? 0) + $count;
            }
        }

        $open = $reviews->openCountsByCode($connection->id());

        return [
            'id' => $connection->id(),
            'account' => $connection->accountKey(),
            'environment' => $connection->environment(),
            'status' => $connection->status(),
            'plan' => AccountSnapshots::plan($connection),
            'quota' => $clients->quota()->usage($connection),
            'polling' => ['local' => $connection->pollsLocally(), 'interval_minutes' => $clients->quota()->pollInterval($connection), 'due' => $poller->due($connection)],
            'deliveries' => $queue,
            'open_reviews' => ['total' => array_sum($open), 'by_code' => $open],
        ];
    }

    private function writeGate(): void
    {
        $this->gate?->check(false);
    }

    /** @param array<string, mixed> $context */
    private function log(string $message, array $context): void
    {
        if ($this->app->bound('log')) {
            $this->app->make('log')->info($message, $context);
        }
    }

    /** @param array<string, mixed> $a */
    private function text(array $a, string $key, int $max): string
    {
        $value = $a[$key] ?? '';
        $value = is_scalar($value) ? trim((string) $value) : '';

        if (strlen($value) > $max) {
            throw AdminFailure::invalid($key, "{$key} is at most {$max} bytes.");
        }

        return $value;
    }
}
