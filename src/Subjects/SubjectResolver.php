<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaFakturoid\Subjects;

use Elcreator\aFina\Commerce\OrderCustomer;
use Elcreator\aFina\Commerce\OrderSnapshot;
use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Operations\OperationClass;
use Elcreator\aFina\Operations\OperationContext;
use Elcreator\aFina\Operations\OperationNotSentException;
use Elcreator\aFina\Operations\OperationRequest;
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
use Elcreator\aFinaFakturoid\Support\Settings;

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
 * Adopting attaches the reference and never changes the subject; differing ids are SUBJECT_ID_MISMATCH. Every
 * "several", "mismatch" and the free plan's subject limit are reviews (ReviewRequired), never retried by themselves.
 * With `subjects.mode = catch_all`, private buyers all use `subjects.catch_all_subject_id`; companies still get
 * their own subject.
 */
final class SubjectResolver
{
    public const PROVIDER = 'fakturoid';
    public const ENTITY = 'subject';
    public const SCOPE = 'fakturoid.subject.write';

    private const MAX = 255;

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
        if (in_array($this->settings->get($connection, 'subjects.mode', 'per_customer'), ['catch_all', 'single'], true) && !self::isCompany($order)) {
            $id = $this->settings->get($connection, 'subjects.catch_all_subject_id');

            if (!is_numeric($id) || (int) $id < 1) {
                throw new OrderRefused(OrderRefused::CATCH_ALL_SUBJECT, 'subjects.mode is catch_all, but subjects.catch_all_subject_id names no Fakturoid contact.');
            }

            return new SubjectMatch((int) $id, SubjectMatch::CATCH_ALL);
        }

        [$localType, $localId, $customId] = $this->identity($order);
        $local = new ReferenceQuery(self::PROVIDER, self::ENTITY, $localType, $localId, $connection->id(), $connection->environment(), $order->source);
        $stored = $this->references->find($local);

        if ($stored !== null) {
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

            return $this->attach($local, (int) $subject['id'], $via, $customId);
        }

        return $this->attach($local, $this->create($connection, $order, $client, $customId), SubjectMatch::CREATED, $customId);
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
            return ['customer', $order->customerId, self::bounded("evo:{$site}:{$order->source}:customer:{$order->customerId}")];
        }

        if ($order->guestIdentity !== null && $order->guestIdentity !== '') {
            $hash = substr(hash('sha256', $order->guestIdentity), 0, 16);

            return ['guest', $hash, self::bounded("evo:{$site}:{$order->source}:guest:{$hash}")];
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
        $company = self::companyName($order);
        $person = self::text($customer?->name) ?? self::text($address?->name);
        $email = self::text($customer?->email);
        $name = $company ?? $person ?? $email ?? throw new OrderRefused(OrderRefused::SUBJECT_DATA_MISSING, 'The order has no buyer name, company or email.');
        $street = trim(implode(', ', array_filter([self::text($address?->line1), self::text($address?->line2)])));

        $payload = [
            'custom_id' => $customId,
            'type' => 'customer',
            'name' => $name,
            'full_name' => $company !== null ? $person : null,
            'email' => $email,
            'phone' => self::text($customer?->phone),
            'street' => $street === '' ? null : $street,
            'city' => self::text($address?->city),
            'zip' => self::text($address?->postcode),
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

        $email = self::text($order->customer?->email);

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
        $address = $order->billingAddress;

        if ($address === null || $address->country !== null) {
            return $address?->country;
        }

        $text = mb_strtolower(trim((string) $address->countryText));

        if ($text === '') {
            return null;
        }

        foreach ((array) $this->settings->get($connection, 'subjects.country_map', []) as $from => $iso) {
            if (mb_strtolower(trim((string) $from)) === $text && is_string($iso) && preg_match('~^[A-Za-z]{2}$~', $iso) === 1) {
                return strtoupper($iso);
            }
        }

        throw new OrderRefused(OrderRefused::COUNTRY_UNKNOWN, 'The billing country of the order is not an ISO code and subjects.country_map does not map it.');
    }

    /**
     * A custom_id of at most MAX bytes: as it is when it fits, else its readable start and the SHA-256 of the whole
     * value, so two long ids with the same start stay apart.
     */
    private static function bounded(string $customId): string
    {
        if (strlen($customId) <= self::MAX) {
            return $customId;
        }

        $hash = hash('sha256', $customId);

        return mb_strcut($customId, 0, self::MAX - strlen($hash) - 1, 'UTF-8') . ':' . $hash;
    }

    /** A company buyer by type, company id, or a company name on the customer or the billing address. */
    private static function isCompany(OrderSnapshot $order): bool
    {
        $customer = $order->customer;

        return self::companyName($order) !== null || ($customer !== null && ($customer->type === OrderCustomer::COMPANY
            || (property_exists($customer, 'companyId') && OrderCustomer::identifier($customer->companyId) !== null)));
    }

    /** The company name the contact is created under: the customer's, else the billing address's. */
    private static function companyName(OrderSnapshot $order): ?string
    {
        return self::text($order->customer?->company) ?? self::text($order->billingAddress?->company);
    }

    private static function text(?string $value): ?string
    {
        $value = $value === null ? '' : trim($value);

        return $value === '' ? null : $value;
    }
}
