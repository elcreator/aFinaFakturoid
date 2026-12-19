<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaFakturoid\Subjects;

use Carbon\Carbon;
use Elcreator\aFina\Commerce\OrderSnapshot;
use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Operations\OperationClass;
use Elcreator\aFina\Operations\OperationContext;
use Elcreator\aFina\Operations\OperationNotSentException;
use Elcreator\aFina\Operations\OperationRequest;
use Elcreator\aFina\Operations\OperationResult;
use Elcreator\aFina\Operations\OperationRunner;
use Elcreator\aFina\Operations\OperationState;
use Elcreator\aFina\Operations\Recovery;
use Elcreator\aFina\Operations\RecoveryStrategy;
use Elcreator\aFina\References\ExternalReferenceRepository;
use Elcreator\aFina\References\ReferenceBinding;
use Elcreator\aFina\References\ReferenceQuery;
use Elcreator\aFinaFakturoid\Account\AccountSnapshots;
use Elcreator\aFinaFakturoid\Exceptions\FakturoidException;
use Elcreator\aFinaFakturoid\Exceptions\InDoubt;
use Elcreator\aFinaFakturoid\Exceptions\OrderRefused;
use Elcreator\aFinaFakturoid\Exceptions\PolicyRefused;
use Elcreator\aFinaFakturoid\Exceptions\ReviewRequired;
use Elcreator\aFinaFakturoid\Exceptions\Transient;
use Elcreator\aFinaFakturoid\Http\FakturoidClient;
use Elcreator\aFinaFakturoid\Mappings\FakturoidMappings;
use Elcreator\aFinaFakturoid\Support\Clock;
use Elcreator\aFinaFakturoid\Support\CustomIds;
use Elcreator\aFinaFakturoid\Support\Locks;
use Elcreator\aFinaFakturoid\Support\Settings;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\DB;

/**
 * The Fakturoid subject (contact) of an order's buyer (spec §7):
 *
 * 1. the kernel reference of the buyer's local identity, used without asking Fakturoid (the free plan's quota);
 * 2. `subjects.json?custom_id=`: one adopts, several are SUBJECT_AMBIGUOUS;
 * 3. with an IČO: search, then exact `registration_no` over every page; none goes straight to creation, so a company
 *    is never merged with another one by a shared email;
 * 4. otherwise by email: search, then exact `email` (case-insensitive) over every page;
 * 5. `subject.create` through the OperationRunner.
 *
 * Adopting attaches the reference and changes the subject only with `subjects.update = on_change`; differing ids are SUBJECT_ID_MISMATCH. Every
 * "several", "mismatch" and the free plan's subject limit are reviews (ReviewRequired), never retried by themselves.
 * With `subjects.mode = catch_all`, private buyers all use `subjects.catch_all_subject_id`; companies still get
 * their own subject.
 */
final class SubjectResolver
{
    public const PROVIDER = 'fakturoid';
    public const ENTITY = 'subject';
    public const SCOPE = 'fakturoid.subject.write';

    private const MAX = CustomIds::MAX;
    private const SENT = 'fakturoid_subject_updates';
    private const LOCK = 'afinafakturoid:subject-update:';

    /** Optional contact fields a patch clears with null; name, country and the technical settings always have a value. */
    private const CLEARABLE = ['full_name', 'email', 'phone', 'street', 'city', 'zip', 'registration_no', 'vat_no', 'local_vat_no'];

    public function __construct(
        private readonly ExternalReferenceRepository $references,
        private readonly OperationRunner $runner,
        private readonly FakturoidMappings $mappings,
        private readonly Settings $settings,
        private readonly Clock $clock,
    ) {
    }

    /** @throws FakturoidException ReviewRequired, OrderRefused, InDoubt or a client error */
    public function resolve(Connection $connection, OrderSnapshot $order, FakturoidClient $client): SubjectMatch
    {
        if (($shared = $this->catchAll($connection, $order)) !== null) {
            return $shared;
        }

        [$localType, $localId, $customId] = $this->identity($order);
        $local = new ReferenceQuery(self::PROVIDER, self::ENTITY, $localType, $localId, $connection->id(), $connection->environment(), $order->source);
        $stored = $this->references->find($local);

        if ($stored !== null) {
            if ($this->settings->get($connection, 'subjects.update', 'never') === 'on_change') {
                $this->update($connection, $order, $client, (int) $stored->externalId, $customId);
            }

            return new SubjectMatch((int) $stored->externalId, SubjectMatch::REFERENCE, $customId);
        }

        $ids = $this->ids($connection, $order);
        $orderKey = self::orderKey($order);

        $found = $this->one($client->get('subjects.json', ['custom_id' => $customId])->data, $orderKey, 'custom_id')
            ?? $this->lookup($client, $order, $ids, $orderKey);

        if ($found !== null) {
            [$subject, $via] = $found;
            $mismatch = $ids->mismatches($subject);

            if ($mismatch !== []) {
                throw new ReviewRequired(ReviewRequired::SUBJECT_ID_MISMATCH, 'The Fakturoid contact ' . (int) $subject['id'] . ' found by ' . $via . ' has another ' . implode(', ', $mismatch) . ' than the order.',
                    $orderKey, ['subject_id' => (int) $subject['id'], 'found_by' => $via, 'fields' => $mismatch]);
            }

            $match = $this->attach($local, (int) $subject['id'], $via, $customId);

            if ($this->settings->get($connection, 'subjects.update', 'never') === 'on_change') {
                $this->update($connection, $order, $client, $match->subjectId, $customId);
            }

            return $match;
        }

        return $this->attach($local, $this->create($connection, $order, $client, $customId), SubjectMatch::CREATED, $customId);
    }

    /**
     * The match a rebuild for comparison uses, with no API call and no write: the shared contact when it applies, else
     * a placeholder (`subject_id` is left out of what is compared, and any other id builds the same payload).
     *
     * @throws OrderRefused CATCH_ALL_SUBJECT
     */
    public function offline(Connection $connection, OrderSnapshot $order): SubjectMatch
    {
        return $this->catchAll($connection, $order) ?? new SubjectMatch(PHP_INT_MAX, SubjectMatch::REFERENCE);
    }

    /** @throws OrderRefused CATCH_ALL_SUBJECT */
    private function catchAll(Connection $connection, OrderSnapshot $order): ?SubjectMatch
    {
        if (!in_array($this->settings->get($connection, 'subjects.mode', 'per_customer'), ['catch_all', 'single'], true) || Buyer::isCompany($order)) {
            return null;
        }

        $id = $this->settings->get($connection, 'subjects.catch_all_subject_id');

        if (!is_numeric($id) || (int) $id < 1) {
            throw new OrderRefused(OrderRefused::CATCH_ALL_SUBJECT, 'subjects.mode is catch_all, but subjects.catch_all_subject_id names no Fakturoid contact.');
        }

        return new SubjectMatch((int) $id, SubjectMatch::CATCH_ALL);
    }

    /**
     * The review for a referenced subject Fakturoid no longer has (a 404 or a refused `subject_id` on a document):
     * the kernel cannot unlink a reference, so a person restores the contact or invoices by hand.
     */
    public function staleReference(OrderSnapshot $order, int $subjectId): ReviewRequired
    {
        return new ReviewRequired(ReviewRequired::SUBJECT_REFERENCE_STALE, "The Fakturoid contact {$subjectId} linked to the buyer no longer exists.",
            self::orderKey($order), ['subject_id' => $subjectId]);
    }

    /**
     * The buyer's local identity: [local type, local id, custom_id]. A guest is known by a hash of the shop's guest
     * token, so the token itself never reaches Fakturoid. The custom_id names the order source: two sources may use
     * the same customer id for different people. It is bounded here, once, so create, lookup, the operation and its
     * recovery all use the value Fakturoid stores.
     *
     * @return array{0: string, 1: string, 2: string}
     */
    public function identity(OrderSnapshot $order): array
    {
        $site = (string) $this->settings->get(null, 'site', 'default');

        if ($order->customerId !== null && $order->customerId !== '') {
            return ['customer', $order->customerId, CustomIds::bounded("evo:{$site}:{$order->source}:customer:{$order->customerId}")];
        }

        if ($order->guestIdentity !== null && $order->guestIdentity !== '') {
            $hash = substr(hash('sha256', $order->guestIdentity), 0, 16);

            return ['guest', $hash, CustomIds::bounded("evo:{$site}:{$order->source}:guest:{$hash}")];
        }

        throw new OrderRefused(OrderRefused::SUBJECT_IDENTITY_MISSING, 'The order has neither a customer id nor a guest identity.');
    }

    /**
     * The body of `POST subjects.json` (spec §7.2): only the listed fields, never notes or the order.
     *
     * @return array<string, string>
     */
    public function payload(Connection $connection, OrderSnapshot $order, string $customId): array
    {
        $customer = $order->customer;
        $address = $order->billingAddress;
        $company = Buyer::companyName($order);
        $person = Buyer::personName($order);
        $email = Buyer::text($customer?->email);
        $name = Buyer::name($order) ?? throw new OrderRefused(OrderRefused::SUBJECT_DATA_MISSING, 'The order has no buyer name, company or email.');

        $payload = [
            'custom_id' => $customId,
            'type' => 'customer',
            'name' => $name,
            'full_name' => $company !== null ? $person : null,
            'email' => $email,
            'phone' => Buyer::text($customer?->phone),
            'street' => Buyer::street($order),
            'city' => Buyer::text($address?->city),
            'zip' => Buyer::text($address?->postcode),
            'country' => $this->country($connection, $order),
            ...$this->ids($connection, $order)->toPayload(),
            'setting_update_from_ares' => (string) $this->settings->get($connection, 'subjects.ares', 'inherit'),
            'language' => $this->mappings->language($connection, $order->lang, $order->source),
        ];

        return array_map(static fn (string $v) => mb_substr($v, 0, self::MAX), array_filter($payload, static fn ($v) => $v !== null && $v !== ''));
    }

    public function ids(Connection $connection, OrderSnapshot $order): SubjectIds
    {
        $account = AccountSnapshots::stored($connection)['country'] ?? null;

        return SubjectIds::of($order->customer, $this->country($connection, $order), is_string($account) ? strtoupper($account) : null);
    }

    /** `order:<source>:<local id>`, the review queue's subject key of an order. */
    public static function orderKey(OrderSnapshot $order): string
    {
        return substr("order:{$order->source}:{$order->localId}", 0, 128);
    }

    /** @return array{0: array<string, mixed>, 1: string}|null steps 3 and 4 */
    private function lookup(FakturoidClient $client, OrderSnapshot $order, SubjectIds $ids, string $orderKey): ?array
    {
        if ($ids->registrationNo !== null) {
            $wanted = SubjectIds::normalize($ids->registrationNo);

            return $this->one(array_filter(
                $client->paginate('subjects/search.json', ['query' => $ids->registrationNo]),
                static fn (array $s) => SubjectIds::normalize(is_scalar($s['registration_no'] ?? null) ? (string) $s['registration_no'] : null) === $wanted,
            ), $orderKey, SubjectMatch::REGISTRATION_NO);
        }

        $email = Buyer::text($order->customer?->email);

        if ($email === null) {
            return null;
        }

        return $this->one(array_filter(
            $client->paginate('subjects/search.json', ['query' => $email]),
            static fn (array $s) => is_string($s['email'] ?? null) && mb_strtolower(trim($s['email'])) === mb_strtolower($email),
        ), $orderKey, SubjectMatch::EMAIL);
    }

    /**
     * @param array<array-key, mixed> $rows subjects
     * @return array{0: array<string, mixed>, 1: string}|null the one subject, null for none
     * @throws ReviewRequired several
     */
    private function one(array $rows, string $orderKey, string $via): ?array
    {
        $rows = array_values(array_filter($rows, static fn ($s) => is_array($s) && is_numeric($s['id'] ?? null)));

        if (count($rows) > 1) {
            $ids = array_map(static fn (array $s) => (int) $s['id'], $rows);

            throw new ReviewRequired(ReviewRequired::SUBJECT_AMBIGUOUS, count($rows) . " Fakturoid contacts fit the buyer by {$via} (" . implode(', ', array_slice($ids, 0, 10)) . '); none was linked.',
                $orderKey, ['found_by' => $via, 'subject_ids' => array_slice($ids, 0, 20)]);
        }

        return $rows === [] ? null : [$rows[0], $via];
    }

    private function attach(ReferenceQuery $local, int $subjectId, string $via, string $customId): SubjectMatch
    {
        $this->references->attach(new ReferenceBinding($local, (string) $subjectId, ['custom_id' => $customId, 'via' => $via]));

        return new SubjectMatch($subjectId, $via, $customId);
    }

    /**
     * `subject.create` (spec §18.1). The operation's body is the custom_id only, as contact data may change between
     * attempts. A definite refusal leaves the operation pending, so the same key creates the subject once the cause is
     * fixed (a plan upgrade); an answer lost after sending is looked up by custom_id on the next call.
     */
    private function create(Connection $connection, OrderSnapshot $order, FakturoidClient $client, string $customId): int
    {
        $body = $this->payload($connection, $order, $customId);
        $request = new OperationRequest(
            idempotencyKey: 'afinafakturoid/' . $connection->id() . '/subject.create/' . substr(hash('sha256', $customId), 0, 32),
            class: OperationClass::NORMAL_WRITE,
            body: ['custom_id' => $customId],
            scope: self::SCOPE,
            connectionId: $connection->id(),
            environment: $connection->environment(),
            accountKey: $connection->accountKey(),
            target: 'subject:' . substr(hash('sha256', $customId), 0, 32),
            recovery: RecoveryStrategy::QUERY,
        );

        $refused = null;
        $result = $this->runner->run(
            $request,
            static function () use ($client, $body, &$refused): array {
                try {
                    return ['id' => (int) ($client->post('subjects.json', $body)->data['id'] ?? 0)];
                } catch (InDoubt $e) {
                    throw $e;
                } catch (Transient $e) {
                    if ($e->sent) {
                        throw $e; // a 5xx or a broken answer to a write: it may have been applied
                    }

                    $refused = $e;

                    throw new OperationNotSentException($e->getMessage());
                } catch (FakturoidException $e) {
                    $refused = $e;

                    throw new OperationNotSentException($e->getMessage());
                }
            },
            fn (OperationContext $context): Recovery => $this->recover($connection, $client, $customId, $context),
        );

        if ($result->succeeded() && (int) ($result->result['id'] ?? 0) > 0) {
            return (int) $result->result['id'];
        }

        if ($refused instanceof PolicyRefused && $refused->errorCode === ReviewRequired::PLAN_SUBJECT_LIMIT && $result->state === OperationState::PENDING) {
            throw new ReviewRequired(ReviewRequired::PLAN_SUBJECT_LIMIT, 'The Fakturoid plan allows no more contacts; the buyer was not created.',
                self::orderKey($order), ['plan' => AccountSnapshots::plan($connection)], 403);
        }

        if ($refused !== null && $result->state === OperationState::PENDING) {
            throw $refused;
        }

        throw new InDoubt('Whether Fakturoid created the contact is not known yet; it is looked up by custom_id before anything is sent again.');
    }

    /**
     * `subject.update` (spec §7.3, `subjects.update = on_change`): patches the linked contact with the buyer's data of
     * this order when it differs from what the contact is known to hold (`fakturoid_subject_updates`), so data that
     * goes back to an earlier version (A, B, A) is sent again. The operation key carries the send's number and the
     * data hash: a retry of one send reuses its key, a later send never does.
     *
     * One order at a time patches a contact: the send is claimed under the contact's named lock (with its number) and
     * holds the contact until it settles, or for the HTTP timeout plus the margin after a crash or while another
     * order's call still runs the same operation. The runner works
     * outside transactions, so an order that finds the contact claimed sends nothing. While a send is in flight, or
     * when its answer was lost, the contact's data counts as unknown and the next order sends its own. Best effort:
     * the document carries the buyer's data itself (`client_*`), so a skipped, refused or lost update never stops an
     * invoice, and the next order sends it again.
     */
    private function update(Connection $connection, OrderSnapshot $order, FakturoidClient $client, int $subjectId, string $customId): void
    {
        $body = $this->payload($connection, $order, $customId);
        unset($body['custom_id'], $body['type']);

        // The create payload drops empty fields; a patch must send them as null, or a removed phone or VAT number stays.
        foreach (self::CLEARABLE as $field) {
            $body[$field] ??= null;
        }

        ksort($body);
        $hash = substr(hash('sha256', json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: ''), 0, 32);

        if (($claim = $this->claim($connection, $subjectId, $hash)) === null) {
            return;
        }

        [$sequence, $known, $token] = $claim;
        $result = null;

        try {
            $result = $this->runner->run(
                new OperationRequest(
                    idempotencyKey: 'afinafakturoid/' . $connection->id() . '/subject.update/' . $subjectId . '/' . $sequence . '/' . $hash,
                    class: OperationClass::NORMAL_WRITE,
                    body: ['subject_id' => $subjectId, 'sequence' => $sequence, 'hash' => $hash],
                    scope: self::SCOPE,
                    connectionId: $connection->id(),
                    environment: $connection->environment(),
                    accountKey: $connection->accountKey(),
                    target: 'subject:' . $subjectId,
                    recovery: RecoveryStrategy::QUERY,
                ),
                static function () use ($client, $subjectId, $body): array {
                    try {
                        $client->patch("subjects/{$subjectId}.json", $body);
                    } catch (Transient $e) {
                        if ($e->sent) {
                            throw $e;
                        }

                        throw new OperationNotSentException($e->getMessage());
                    } catch (InDoubt $e) {
                        throw $e;
                    } catch (FakturoidException $e) {
                        throw new OperationNotSentException($e->getMessage());
                    }

                    return ['id' => $subjectId];
                },
                // A patch applies the same way twice: after a lost answer it is safe to send again.
                static fn (OperationContext $context): Recovery => Recovery::absent(),
            );
        } catch (FakturoidException) {
            // Left for the next order; see above.
        } finally {
            $this->settle($connection, $subjectId, $hash, $token, $known, $result);
        }
    }

    private function sent(Connection $connection, int $subjectId): ?object
    {
        return DB::table(self::SENT)->where(self::sentKey($connection, $subjectId))->first();
    }

    /**
     * Claims the contact for one send, under its named lock: null when the contact already holds the data or another
     * order's send holds the contact. The same data as a send not known applied reuses that send's number (its key),
     * so only the token tells the two claims apart.
     *
     * @return array{int, string, string}|null the send's number, the data hash known before it ('' when unknown) and the claim's token
     */
    private function claim(Connection $connection, int $subjectId, string $hash): ?array
    {
        $now = $this->clock->now()->setTimezone(new \DateTimeZone('UTC'));
        $margin = (int) $this->settings->get($connection, 'http.timeout', 30) + (int) $this->settings->get($connection, 'operations.absent_margin_seconds', 120);
        $key = self::sentKey($connection, $subjectId);

        return DB::connection()->transaction(function (ConnectionInterface $db) use ($connection, $subjectId, $hash, $now, $margin, $key): ?array {
            Locks::hold($db, self::LOCK . $connection->id() . ':' . $connection->environment() . ':' . $subjectId);
            $row = $db->table(self::SENT)->where($key)->first();

            if ($row !== null && ($row->data_hash === $hash || ($row->claimed_until !== null && (string) $row->claimed_until > $now->format('Y-m-d H:i:s')))) {
                return null;
            }

            $sequence = $row === null ? 1 : (int) $row->sequence + ($row->pending_hash === $hash ? 0 : 1);
            $token = bin2hex(random_bytes(16));
            $values = ['data_hash' => '', 'pending_hash' => $hash, 'claim_token' => $token, 'sequence' => $sequence,
                'claimed_until' => $now->modify('+' . $margin . ' seconds')->format('Y-m-d H:i:s'), 'updated_at' => Carbon::now()];
            $row === null ? $db->table(self::SENT)->insert($key + $values) : $db->table(self::SENT)->where($key)->update($values);

            return [$sequence, $row === null ? '' : (string) $row->data_hash, $token];
        });
    }

    /**
     * Releases the claim: applied, the contact holds the data; not sent, it holds what it held before; otherwise
     * (lost answer, crash) its data stays unknown. A send not known applied keeps its hash for key reuse.
     *
     * When another call may still be sending under the same operation key, the claim is not released but runs out:
     * that patch is in flight and no other data may be sent beside it.
     */
    private function settle(Connection $connection, int $subjectId, string $hash, string $token, string $known, ?OperationResult $result): void
    {
        $state = $result?->state;
        $refused = in_array($state, [OperationState::PENDING, OperationState::FAILED, OperationState::CANCELLED], true);
        $inFlight = $result === null || $state === OperationState::RUNNING || ($state === OperationState::UNKNOWN && !$result->executed);
        $values = match (true) {
            $state === OperationState::SUCCEEDED => ['data_hash' => $hash, 'pending_hash' => null],
            $refused => ['data_hash' => $known],
            default => [],
        };
        $release = ['claimed_until' => null, 'claim_token' => null, 'updated_at' => Carbon::now()];
        $sent = fn () => DB::table(self::SENT)->where(self::sentKey($connection, $subjectId));

        // Read, not a touching update: MySQL counts changed rows, so one within the same second would report none.
        if ($inFlight && $sent()->where('claim_token', $token)->exists()) {
            return;
        }

        if ($sent()->where('claim_token', $token)->where('pending_hash', $hash)->update($values + $release) > 0) {
            return;
        }

        // This claim was voided (below) while it still holds the contact: its send confirms nothing.
        if ($sent()->where('claim_token', $token)->update($release) > 0) {
            return;
        }

        // The claim ran out and another order took the contact. This patch may have landed after the other one: the
        // data is unknown, and the other send must not confirm it. The other order's claim stays its own.
        if (!$refused) {
            $sent()->update(['data_hash' => '', 'pending_hash' => null, 'updated_at' => Carbon::now()]);
        }
    }

    /** @return array{connection_id: string, environment: string, subject_id: int} */
    private static function sentKey(Connection $connection, int $subjectId): array
    {
        return ['connection_id' => $connection->id(), 'environment' => $connection->environment(), 'subject_id' => $subjectId];
    }

    /** Absent only when the search is empty and the last send is older than the HTTP timeout plus the margin (§18.2). */
    private function recover(Connection $connection, FakturoidClient $client, string $customId, OperationContext $context): Recovery
    {
        try {
            $rows = array_values(array_filter($client->get('subjects.json', ['custom_id' => $customId])->data, 'is_array'));
        } catch (FakturoidException $e) {
            return Recovery::inconclusive($e->errorCode);
        }

        if (count($rows) === 1) {
            return Recovery::found(['id' => (int) $rows[0]['id']]);
        }

        if (count($rows) > 1) {
            return Recovery::inconclusive('several contacts carry the custom_id');
        }

        $sent = $context->lastDispatchedAt ?? $context->createdAt;
        $margin = (int) $this->settings->get($connection, 'http.timeout', 30) + (int) $this->settings->get($connection, 'operations.absent_margin_seconds', 120);

        return $sent === null || $this->clock->now()->getTimestamp() - $sent->getTimestamp() > $margin
            ? Recovery::absent()
            : Recovery::inconclusive('the create may still be in flight');
    }

    /** The billing country as ISO-2: as stored, or the stored text mapped by `subjects.country_map`. */
    private function country(Connection $connection, OrderSnapshot $order): ?string
    {
        return Buyer::country($order, (array) $this->settings->get($connection, 'subjects.country_map', []));
    }
}
