<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaFakturoid\Testing;

use Elcreator\aFinaFakturoid\Account\Plans;

/**
 * The endpoints of FakeFakturoid that FK01 to FK05 need (spec §28.1): OAuth (authorize, token, revoke), user, account,
 * bank accounts, number formats, subjects (index, detail, search, create), inventory items (index with `sku`, detail),
 * invoices (index, search, detail, create of `invoice` and `proforma` with `proforma_followup_document`, PDF; a paid
 * proforma's follow-up document: the paid final invoice with `related_id`, or a `tax_document` named by the payment's
 * `tax_document_id`) and
 * payments (create, delete), corrections (A.18) and fire events (A.22, `cancel` with its rules); webhooks and events are
 * FakeWebhooks', and every create here emits its events there. Business rules: no drafts
 * (a created document is numbered at once), the subject limit of the free plan, 403 `upgrade_required` for inventory
 * on a plan without it, 403 on paying a paid document.
 *
 * Shapes follow Appendix A; error wording and the 403 `error` values are the fake's assumption
 * (docs/fakturoid-api-notes.md).
 */
final class FakeApi
{
    public const DOCUMENT_TYPES = ['invoice', 'proforma', 'final_invoice', 'correction'];

    /** The events fire.json serves (A.22). */
    public const FIRE_EVENTS = ['cancel', 'undo_cancel', 'mark_as_sent', 'lock', 'unlock'];

    /** `proforma_followup_document` values (A.19). */
    public const FOLLOWUP_DOCUMENTS = ['final_invoice_paid', 'final_invoice', 'tax_document', 'none'];

    private const TIME_ZONE = 'Europe/Prague';

    public function __construct(private readonly FakeFakturoid $fake)
    {
    }

    public function register(): void
    {
        $this->fake
            ->route('GET', '/oauth', $this->authorize(...))
            ->route('POST', '/oauth/token', $this->token(...))
            ->route('POST', '/oauth/revoke', $this->revoke(...))
            ->route('GET', '/user.json', $this->user(...))
            ->route('GET', '/accounts/{slug}/account.json', $this->account(...))
            ->route('GET', '/accounts/{slug}/bank_accounts.json', fn (FakeRequest $r) => FakeResponse::json(200, $this->state($r)['bank_accounts']))
            ->route('GET', '/accounts/{slug}/number_formats/invoices.json', fn (FakeRequest $r) => FakeResponse::json(200, $this->state($r)['number_formats']))
            ->route('GET', '/accounts/{slug}/subjects.json', $this->subjects(...))
            ->route('GET', '/accounts/{slug}/subjects/search.json', $this->searchSubjects(...))
            ->route('POST', '/accounts/{slug}/subjects.json', $this->createSubject(...))
            ->route('GET', '/accounts/{slug}/subjects/{id}.json', fn (FakeRequest $r) => FakeResponse::json(200, $this->subject($r)))
            ->route('PATCH', '/accounts/{slug}/subjects/{id}.json', $this->updateSubject(...))
            ->route('GET', '/accounts/{slug}/inventory_items.json', $this->inventoryItems(...))
            ->route('GET', '/accounts/{slug}/inventory_items/{id}.json', $this->inventoryItem(...))
            ->route('GET', '/accounts/{slug}/invoices.json', $this->invoices(...))
            ->route('GET', '/accounts/{slug}/invoices/search.json', $this->searchInvoices(...))
            ->route('GET', '/accounts/{slug}/invoices/{id}.json', fn (FakeRequest $r) => FakeResponse::json(200, $this->invoice($r)))
            ->route('POST', '/accounts/{slug}/invoices.json', $this->createInvoice(...))
            ->route('GET', '/accounts/{slug}/invoices/{id}/download.pdf', $this->download(...))
            ->route('POST', '/accounts/{slug}/invoices/{id}/payments.json', $this->createPayment(...))
            ->route('POST', '/accounts/{slug}/invoices/{id}/payments/{payment}/create_tax_document.json', $this->createTaxDocument(...))
            ->route('DELETE', '/accounts/{slug}/invoices/{id}/payments/{payment}.json', $this->deletePayment(...))
            ->route('POST', '/accounts/{slug}/invoices/{id}/fire.json', $this->fire(...))
            ->route('POST', '/accounts/{slug}/invoices/{id}/message.json', $this->message(...));
    }

    // ---- OAuth and user -------------------------------------------------------------------------------------

    /**
     * The authorize page (A.4) as if the owner approved at once: a redirect to the app's redirect URI with a code
     * and the state. An unknown app, a redirect URI other than the registered one or one on `localhost` (which
     * Fakturoid does not allow) is refused with 400.
     */
    private function authorize(FakeRequest $request): FakeResponse
    {
        $q = $request->query;
        $client = $this->fake->state()->clients[(string) ($q['client_id'] ?? '')] ?? null;
        $redirect = (string) ($q['redirect_uri'] ?? '');
        $host = strtolower(trim((string) parse_url($redirect, PHP_URL_HOST), '[]'));

        if ($host === 'localhost' || str_ends_with($host, '.localhost')) {
            return FakeResponse::error(400, 'invalid_request', 'localhost is not allowed as a redirect URI.');
        }

        if ($client === null || ($q['response_type'] ?? null) !== 'code' || $redirect === ''
            || (($client['redirect_uri'] ?? null) !== null && $client['redirect_uri'] !== $redirect)) {
            return FakeResponse::error(400, 'invalid_request', 'Unknown client, response type or redirect URI.');
        }

        $query = ['code' => $this->fake->authorizationCode($redirect, (string) $q['client_id'])] + (isset($q['state']) ? ['state' => (string) $q['state']] : []);

        return new FakeResponse(302, '', ['Location' => $redirect . (str_contains($redirect, '?') ? '&' : '?') . http_build_query($query)]);
    }

    /**
     * The token endpoint with HTTP Basic (A.4): `authorization_code` answers an access token and a refresh token,
     * `refresh_token` an access token only (the refresh token does not rotate). A refused code or refresh token is
     * 400 `invalid_grant`, a refused app 401 `invalid_client` (both the fake's assumption). Client credentials are
     * not served: the package does not use them.
     */
    private function token(FakeRequest $request): FakeResponse
    {
        $id = $this->basicClient($request);

        if ($id === null) {
            return FakeResponse::error(401, 'invalid_client', 'Client authentication failed.');
        }

        $input = $request->input();
        $now = $this->fake->now()->getTimestamp();
        $state = $this->fake->state();

        switch ($input['grant_type'] ?? null) {
            case 'authorization_code':
                $code = (string) ($input['code'] ?? '');
                $row = $state->codes[$code] ?? null;
                unset($state->codes[$code]);

                if ($row === null || $row['client_id'] !== $id || $row['expires_at'] <= $now || $row['redirect_uri'] !== ($input['redirect_uri'] ?? null)) {
                    return FakeResponse::error(400, 'invalid_grant', 'The authorization code is invalid, used or expired.');
                }

                $refresh = $this->fake->nextSecret('refresh');
                $state->grants[$refresh] = ['client_id' => $id];

                return FakeResponse::json(200, ['access_token' => $this->fake->issueToken($id), 'token_type' => 'Bearer', 'expires_in' => FakeFakturoid::TOKEN_TTL, 'refresh_token' => $refresh]);

            case 'refresh_token':
                $row = $state->grants[(string) ($input['refresh_token'] ?? '')] ?? null;

                if ($row === null || $row['client_id'] !== $id) {
                    return FakeResponse::error(400, 'invalid_grant', 'The refresh token is invalid or revoked.');
                }

                return FakeResponse::json(200, ['access_token' => $this->fake->issueToken($id), 'token_type' => 'Bearer', 'expires_in' => FakeFakturoid::TOKEN_TTL]);

            default:
                return FakeResponse::error(400, 'unsupported_grant_type', 'The fake serves authorization_code and refresh_token.');
        }
    }

    /** Revokes a refresh token of the app and the access tokens issued to the app (A.4). */
    private function revoke(FakeRequest $request): FakeResponse
    {
        $id = $this->basicClient($request);
        $token = (string) ($request->input()['token'] ?? '');

        if ($id === null) {
            return FakeResponse::error(401, 'invalid_client', 'Client authentication failed.');
        }

        if (($this->fake->state()->grants[$token]['client_id'] ?? null) === $id) {
            unset($this->fake->state()->grants[$token]);
            $this->fake->state()->tokens = array_filter($this->fake->state()->tokens, static fn (array $row) => $row['client_id'] !== $id);
        }

        return FakeResponse::json(200, []);
    }

    /** The app of the request's HTTP Basic header, when its secret matches. */
    private function basicClient(FakeRequest $request): ?string
    {
        $basic = preg_match('~^Basic\s+(\S+)$~i', $request->headers['authorization'] ?? '', $m) === 1 ? base64_decode($m[1], true) : false;
        [$id, $secret] = is_string($basic) && str_contains($basic, ':') ? explode(':', $basic, 2) : ['', ''];
        $client = $this->fake->state()->clients[$id] ?? null;

        return $client !== null && hash_equals($client['secret'], $secret) ? $id : null;
    }

    private function user(FakeRequest $request): FakeResponse
    {
        $accounts = [];

        foreach ($this->fake->state()->accounts as $slug => $state) {
            $accounts[] = [
                'slug' => $slug,
                'logo' => null,
                'name' => $state['account']['name'],
                'registration_no' => $state['account']['registration_no'],
                'permission' => 'owner',
                'allowed_scope' => ['reports', 'expenses', 'invoices'],
            ];
        }

        return FakeResponse::json(200, $this->fake->state()->user + ['accounts' => $accounts]);
    }

    private function account(FakeRequest $request): FakeResponse
    {
        $state = $this->state($request);

        return FakeResponse::json(200, ['api_calls_used' => $state['api_calls_used']] + $state['account']);
    }

    // ---- Subjects -------------------------------------------------------------------------------------------

    private function subjects(FakeRequest $request): FakeResponse
    {
        $rows = array_filter($this->state($request)['subjects'], fn (array $s) => $this->matches($s, $request->query, ['custom_id']));

        return FakeResponse::json(200, $this->page($rows, $request->query));
    }

    /** `query` over name, full_name, email, registration_no and vat_no as a substring, not custom_id (A.10). */
    private function searchSubjects(FakeRequest $request): FakeResponse
    {
        $needle = mb_strtolower(trim((string) ($request->query['query'] ?? '')));
        $rows = array_filter($this->state($request)['subjects'], static function (array $s) use ($needle): bool {
            foreach (['name', 'full_name', 'email', 'registration_no', 'vat_no'] as $field) {
                if ($needle !== '' && str_contains(mb_strtolower((string) ($s[$field] ?? '')), $needle)) {
                    return true;
                }
            }

            return false;
        });

        return FakeResponse::json(200, $this->page($rows, $request->query));
    }

    private function createSubject(FakeRequest $request): FakeResponse
    {
        $slug = $request->params['slug'];
        $state = $this->state($request);
        $input = $request->input();

        if ($state['subject_limit'] !== null && count($state['subjects']) >= $state['subject_limit']) {
            return FakeResponse::error(403, 'subject_limit_reached', 'The plan allows no more subjects.');
        }

        if (trim((string) ($input['name'] ?? '')) === '') {
            return FakeResponse::invalid('name', "can't be blank");
        }

        $this->checkCustomId($state['subjects'], $input);
        $id = $this->fake->nextId();
        $now = $this->timestamp();
        $subject = [
            'id' => $id,
            'custom_id' => $input['custom_id'] ?? null,
            'type' => $input['type'] ?? 'customer',
            'name' => (string) $input['name'],
            'full_name' => $input['full_name'] ?? null,
            'email' => $input['email'] ?? null,
            'phone' => $input['phone'] ?? null,
            'street' => $input['street'] ?? null,
            'city' => $input['city'] ?? null,
            'zip' => $input['zip'] ?? null,
            'country' => $input['country'] ?? $state['account']['country'],
            'registration_no' => $input['registration_no'] ?? null,
            'vat_no' => $input['vat_no'] ?? null,
            'local_vat_no' => $input['local_vat_no'] ?? null,
            'setting_update_from_ares' => $input['setting_update_from_ares'] ?? 'inherit',
            'language' => $input['language'] ?? null,
            'url' => $this->url($slug, "subjects/{$id}.json"),
            'created_at' => $now,
            'updated_at' => $now,
        ];
        $this->fake->state()->accounts[$slug]['subjects'][(string) $id] = $subject;

        return FakeResponse::json(201, $subject);
    }

    private function updateSubject(FakeRequest $request): FakeResponse
    {
        $subject = $this->subject($request);
        $fields = ['name', 'full_name', 'email', 'phone', 'street', 'city', 'zip', 'country', 'registration_no', 'vat_no', 'local_vat_no', 'setting_update_from_ares', 'language'];
        $subject = array_replace($subject, array_intersect_key($request->input(), array_flip($fields)));
        $subject['updated_at'] = $this->timestamp();
        $this->fake->state()->accounts[$request->params['slug']]['subjects'][$request->params['id']] = $subject;

        return FakeResponse::json(200, $subject);
    }

    /** @return array<string, mixed> */
    private function subject(FakeRequest $request): array
    {
        return $this->state($request)['subjects'][$request->params['id']]
            ?? throw new FakeRejection(FakeResponse::error(404, 'not_found', 'Unknown subject.'));
    }

    // ---- Inventory (Na maximum only, A.21) -------------------------------------------------------------------

    private function inventoryItems(FakeRequest $request): FakeResponse
    {
        $rows = array_filter($this->inventory($request), fn (array $i) => $this->matches($i, array_intersect_key($request->query, ['sku' => 1]), ['sku']));

        return FakeResponse::json(200, $this->page($rows, $request->query));
    }

    private function inventoryItem(FakeRequest $request): FakeResponse
    {
        return FakeResponse::json(200, $this->inventory($request)[$request->params['id']]
            ?? throw new FakeRejection(FakeResponse::error(404, 'not_found', 'Unknown inventory item.')));
    }

    /** @return array<string, array<string, mixed>> the items by id; 403 `upgrade_required` on a plan without inventory */
    private function inventory(FakeRequest $request): array
    {
        $items = $this->state($request)['inventory'] ?? null;

        if (!is_array($items)) {
            throw new FakeRejection(FakeResponse::error(403, 'upgrade_required', 'Inventory is available in plan Max.'));
        }

        return $items;
    }

    // ---- Invoices -------------------------------------------------------------------------------------------

    private function invoices(FakeRequest $request): FakeResponse
    {
        $rows = array_filter($this->state($request)['invoices'], fn (array $i) => $this->matches($i, $request->query, ['custom_id', 'document_type', 'subject_id', 'status']));
        $page = $this->page($rows, $request->query);

        if ($this->fake->switchOn('index_omits_payments')) {
            $page = array_map(static fn (array $i) => array_diff_key($i, ['payments' => 1]), $page);
        }

        return FakeResponse::json(200, $page);
    }

    /**
     * Full-text search (`query`): a substring of the number, the variable symbol (unless `search_omits_variable_symbol`),
     * the client's name, the order number or the note; 40 a page, oldest first. Which fields Fakturoid searches is
     * unverified.
     */
    private function searchInvoices(FakeRequest $request): FakeResponse
    {
        $needle = mb_strtolower(trim((string) ($request->query['query'] ?? '')));
        $fields = ['number', 'client_name', 'order_number', 'note', ...($this->fake->switchOn('search_omits_variable_symbol') ? [] : ['variable_symbol'])];
        $rows = array_filter($this->state($request)['invoices'], static function (array $i) use ($needle, $fields): bool {
            foreach ($fields as $field) {
                if ($needle !== '' && str_contains(mb_strtolower((string) ($i[$field] ?? '')), $needle)) {
                    return true;
                }
            }

            return false;
        });

        return FakeResponse::json(200, $this->page($rows, $request->query));
    }

    /** @return array<string, mixed> */
    private function invoice(FakeRequest $request): array
    {
        $invoice = $this->state($request)['invoices'][$request->params['id']] ?? null;

        if ($invoice === null) {
            throw new FakeRejection(FakeResponse::error(404, 'not_found', 'Unknown invoice.'));
        }

        return $invoice;
    }

    /** No drafts (A.12): the document is issued and numbered as it is created. */
    private function createInvoice(FakeRequest $request): FakeResponse
    {
        $slug = $request->params['slug'];
        $state = $this->state($request);
        $account = $state['account'];
        $input = $request->input();
        $type = (string) ($input['document_type'] ?? 'invoice');

        if (!in_array($type, self::DOCUMENT_TYPES, true)) {
            return FakeResponse::invalid('document_type', 'is not supported by the fake yet');
        }

        if (!isset($state['subjects'][(string) ($input['subject_id'] ?? '')])) {
            return FakeResponse::invalid('subject_id', "can't be blank");
        }

        $lines = $this->lines($input['lines'] ?? null);
        $this->checkCustomId($state['invoices'], $input);
        $followup = $input['proforma_followup_document'] ?? null;

        if ($followup !== null && !in_array($followup, self::FOLLOWUP_DOCUMENTS, true)) {
            return FakeResponse::invalid('proforma_followup_document', 'is not included in the list');
        }

        $symbol = isset($input['variable_symbol']) ? (string) $input['variable_symbol'] : null;
        $advances = $type === 'final_invoice' ? $this->advances($state['invoices'], $input['tax_document_ids'] ?? null) : [];
        $corrected = $type === 'correction' ? $this->corrected($state, $input['correction_id'] ?? null) : null;

        if ($symbol !== null && $this->fake->switchOn('variable_symbol_strict') && preg_match('~^[0-9]{1,10}$~', $symbol) !== 1) {
            return FakeResponse::invalid('variable_symbol', 'is invalid');
        }

        $currency = strtoupper((string) ($input['currency'] ?? $account['currency']));
        $rate = $input['exchange_rate'] ?? null;

        if ($currency !== $account['currency'] && ($rate === null || $rate === '')) {
            $rate = $this->fake->switchOn('exchange_rate_autofill') ? (FakeFakturoid::FX_RATES[$account['currency']][$currency] ?? null) : null;

            if ($rate === null) {
                return FakeResponse::invalid('exchange_rate', 'is required for a foreign currency');
            }
        }

        $id = $this->fake->nextId();
        $now = $this->timestamp();
        $today = $this->today();
        $sequence = ($this->fake->state()->accounts[$slug]['numbers'][$type] ?? 0) + 1;
        $this->fake->state()->accounts[$slug]['numbers'][$type] = $sequence;
        $number = ($type === 'proforma' ? 'P' : ($type === 'correction' ? 'OD' : '')) . substr($today, 0, 4) . '-' . str_pad((string) $sequence, 4, '0', STR_PAD_LEFT);
        $mode = $type === 'correction' && $this->fake->switchOn('correction_ignores_price_mode') ? 'without_vat'
            : (string) ($input['vat_price_mode'] ?? $account['vat_price_mode'] ?? 'without_vat');
        $reverseCharge = ($input['transferred_tax_liability'] ?? false) === true;
        [$subtotal, $total] = self::totals($lines, $mode, ($account['vat_mode'] ?? 'vat_payer') === 'vat_payer' && !$reverseCharge, $this->fake->switchOn('vat_per_rate_summary'));
        $due = (int) ($input['due'] ?? $account['due']);

        $invoice = [
            'id' => $id,
            'custom_id' => $input['custom_id'] ?? null,
            'public_html_url' => self::publicUrl($slug, $id),
            'document_type' => $type,
            'number' => $number,
            // A sent symbol is kept unless `variable_symbol_rewritten`: then Fakturoid derives it from the number anyway.
            'variable_symbol' => $symbol !== null && !$this->fake->switchOn('variable_symbol_rewritten') ? $symbol : (string) preg_replace('~\D~', '', $number),
            'order_number' => $input['order_number'] ?? null,
            'subject_id' => (int) $input['subject_id'],
            'status' => 'open',
            'issued_on' => (string) ($input['issued_on'] ?? $today),
            'taxable_fulfillment_due' => $input['taxable_fulfillment_due'] ?? ($type === 'proforma' ? null : $today),
            'due' => $due,
            'due_on' => (new \DateTimeImmutable((string) ($input['issued_on'] ?? $today)))->modify("+{$due} days")->format('Y-m-d'),
            'paid_on' => null,
            'payment_method' => $input['payment_method'] ?? $account['invoice_payment_method'],
            'bank_account_id' => $input['bank_account_id'] ?? null,
            'currency' => $currency,
            'exchange_rate' => $currency === $account['currency'] ? '1.0' : (string) $rate,
            'language' => $input['language'] ?? $account['invoice_language'],
            'vat_price_mode' => $mode,
            'oss' => $input['oss'] ?? 'disabled',
            'transferred_tax_liability' => $reverseCharge,
            'supply_code' => $input['supply_code'] ?? null,
            'round_total' => (bool) ($input['round_total'] ?? false),
            'number_format_id' => $input['number_format_id'] ?? null,
            'custom_payment_method' => $input['custom_payment_method'] ?? null,
            'note' => $input['note'] ?? null,
            ...self::client($input, $state['subjects'][(string) $input['subject_id']], $this->fake->switchOn('client_empty_overrides')),
            'lines' => $lines,
            'subtotal' => $subtotal,
            'total' => $total,
            // A correction's amounts carry its sign (A.18): what is left to pay back is negative.
            'remaining_amount' => $type === 'correction' ? $total : max(0.0, round($total - array_sum(array_column($advances, 'total')), 2)),
            'payments' => [],
            'correction_id' => $corrected === null ? null : (int) $corrected['id'],
            // A.36: a final invoice names its proforma (`related_id`, read and write) and lists the advances it deducts.
            'related_id' => $type === 'final_invoice' && isset($input['related_id']) ? (int) $input['related_id'] : null,
            'paid_advances' => array_map(static fn (array $t) => ['id' => $t['id'], 'number' => $t['number'], 'variable_symbol' => $t['variable_symbol'] ?? null,
                'paid_on' => $t['paid_on'], 'vat_rate' => $t['lines'][0]['vat_rate'] ?? null, 'price' => $t['subtotal'], 'vat' => round((float) $t['total'] - (float) $t['subtotal'], 2)], $advances),
            'proforma_followup_document' => $type === 'proforma' ? ($followup ?? 'final_invoice_paid') : null,
            'url' => $this->url($slug, "invoices/{$id}.json"),
            'pdf_url' => $this->url($slug, "invoices/{$id}/download.pdf"),
            'created_at' => $now,
            'updated_at' => $now,
        ];
        if ($type === 'final_invoice' && $invoice['remaining_amount'] <= 0) {
            $invoice['status'] = 'paid';
            $invoice['paid_on'] = $invoice['issued_on'];
        }

        $this->fake->state()->accounts[$slug]['invoices'][(string) $id] = $invoice;

        // A.36: each tax document now points to the final invoice that settles it.
        foreach ($advances as $advance) {
            $this->fake->state()->accounts[$slug]['invoices'][(string) $advance['id']]['related_id'] = $id;
        }

        $this->fake->webhooks()->emit($slug, 'invoice_created', $invoice);

        return FakeResponse::json(201, $invoice);
    }

    private function download(FakeRequest $request): FakeResponse
    {
        $invoice = $this->invoice($request);
        $paid = $invoice['status'] === 'paid' && $this->fake->switchOn('pdf_marks_paid') ? "% PAID {$invoice['paid_on']}\n" : '';

        return new FakeResponse(200, "%PDF-1.4\n% FakeFakturoid {$invoice['document_type']} {$invoice['number']}\n{$paid}%%EOF\n", ['Content-Type' => 'application/pdf']);
    }

    // ---- Payments -------------------------------------------------------------------------------------------

    /**
     * 403 on a paid document (A.20); a payment of the whole remaining amount marks it paid. Without `amount` the
     * remaining amount is paid. A correction is paid back with a negative amount (`correction_payment_positive`: a
     * positive one is taken too).
     */
    private function createPayment(FakeRequest $request): FakeResponse
    {
        $invoice = $this->invoice($request);
        $input = $request->input();

        if ($invoice['status'] === 'paid') {
            return FakeResponse::error(403, 'already_paid', 'The document is already paid.');
        }

        $amount = round((float) ($input['amount'] ?? $invoice['remaining_amount']), 2);

        if ($invoice['document_type'] === 'correction') {
            if ($amount === 0.0 || ($amount > 0 && !$this->fake->switchOn('correction_payment_positive'))) {
                return FakeResponse::invalid('amount', 'must be less than 0');
            }
        } elseif ($amount <= 0) {
            return FakeResponse::invalid('amount', 'must be greater than 0');
        }

        return FakeResponse::json(201, $this->applyPayment($request->params['slug'], (int) $request->params['id'], $input));
    }

    /**
     * A payment as Fakturoid records it, whoever makes it (the API, the merchant by hand, bank pairing): the remaining
     * amount drops, the document is paid when nothing remains, and a proforma issues its follow-up document (A.19, from
     * the payment or the proforma): the paid final invoice once it is paid in full, or a tax document for the payment
     * (for a partial one only with `tax_document_on_partial_payment`). Emits `invoice_payment_added` (and
     * `invoice_paid`). Answers the payment.
     *
     * @param array<string, mixed> $input `amount`, `paid_on`, `variable_symbol`, `bank_account_id`, `mark_document_as_paid`, `proforma_followup_document`
     * @return array<string, mixed>
     */
    public function applyPayment(string $slug, int $invoiceId, array $input): array
    {
        $row = &$this->fake->state()->accounts[$slug]['invoices'][(string) $invoiceId];
        $amount = round((float) ($input['amount'] ?? $row['remaining_amount']), 2);
        // A correction is paid back: its amounts are negative whatever sign was sent.
        $sign = $row['document_type'] === 'correction' ? -1.0 : 1.0;
        $amount = $sign * abs($amount);
        $now = $this->timestamp();
        $payment = [
            'id' => $this->fake->nextId(),
            'paid_on' => (string) ($input['paid_on'] ?? $this->today()),
            'currency' => $row['currency'],
            'amount' => $amount,
            'native_amount' => round($amount * (float) $row['exchange_rate'], 2),
            'variable_symbol' => (string) ($input['variable_symbol'] ?? $row['variable_symbol']),
            'bank_account_id' => $input['bank_account_id'] ?? null,
            'tax_document_id' => null,
            'credit_note_id' => null,
            'created_at' => $now,
            'updated_at' => $now,
        ];
        $remaining = round(abs((float) $row['remaining_amount']) - abs($amount), 2);
        $row['payments'][] = $payment;
        $row['remaining_amount'] = $sign * max(0.0, $remaining);

        if (!$this->fake->switchOn('payments_keep_updated_at')) {
            $row['updated_at'] = $now;
        }

        $paid = $remaining <= 0 && $row['status'] !== 'paid' && ($input['mark_document_as_paid'] ?? true) !== false;

        if ($paid) {
            $row['status'] = 'paid';
            $row['paid_on'] = $payment['paid_on'];
        }

        $followup = $row['document_type'] === 'proforma' ? (string) ($input['proforma_followup_document'] ?? $row['proforma_followup_document'] ?? '') : '';

        if ($followup === 'tax_document' && ($paid || $this->fake->switchOn('tax_document_on_partial_payment'))) {
            $payment['tax_document_id'] = $this->followup($slug, $row, 'tax_document', $amount, $payment['paid_on']);
            $row['payments'][count($row['payments']) - 1] = $payment;
        } elseif ($followup === 'final_invoice_paid' && $paid) {
            $row['related_id'] = $this->followup($slug, $row, 'invoice', (float) $row['total'], $payment['paid_on']);
        }

        $invoice = $row;
        unset($row);
        $this->fake->webhooks()->emit($slug, 'invoice_payment_added', $invoice);

        if ($paid) {
            $this->fake->webhooks()->emit($slug, 'invoice_paid', $invoice);
        }

        return $payment;
    }

    /**
     * A tax document for one payment of a proforma (A.20): 201 with the payment, now carrying `tax_document_id`. A payment
     * that has one already is 422 `document` (the documented refusal), or answers the payment as it is with
     * `tax_document_create_existing` (unverified which).
     */
    private function createTaxDocument(FakeRequest $request): FakeResponse
    {
        $slug = $request->params['slug'];
        $proforma = $this->invoice($request);
        $index = null;

        foreach ($proforma['payments'] as $i => $payment) {
            if ((int) $payment['id'] === (int) $request->params['payment']) {
                $index = $i;
            }
        }

        if ($index === null) {
            return FakeResponse::error(404, 'not_found', 'Unknown payment.');
        }

        $payment = $proforma['payments'][$index];

        if ($proforma['document_type'] !== 'proforma' || ($payment['tax_document_id'] !== null && !$this->fake->switchOn('tax_document_create_existing'))) {
            return FakeResponse::invalid('document', 'Tax document cannot be created');
        }

        if ($payment['tax_document_id'] === null) {
            $payment['tax_document_id'] = $this->followup($slug, $proforma, 'tax_document', (float) $payment['amount'], (string) $payment['paid_on']);
            $row = &$this->fake->state()->accounts[$slug]['invoices'][(string) $proforma['id']];
            $row['payments'][$index] = $payment;
            $row['updated_at'] = $this->timestamp();
            $updated = $row;
            unset($row);
            $this->fake->webhooks()->emit($slug, 'invoice_updated', $updated);
        }

        return FakeResponse::json(201, $payment);
    }

    /**
     * Deletes a payment of a document (A.20): 204, the document's remaining amount back, `invoice_payment_removed`. A
     * payment that has a tax document is 422 `payment` (assumed: the document would be orphaned).
     */
    private function deletePayment(FakeRequest $request): FakeResponse
    {
        $invoice = $this->invoice($request);
        $payment = null;

        foreach ($invoice['payments'] as $p) {
            if ((int) $p['id'] === (int) $request->params['payment']) {
                $payment = $p;
            }
        }

        if ($payment === null) {
            return FakeResponse::error(404, 'not_found', 'Unknown payment.');
        }

        if (($payment['tax_document_id'] ?? null) !== null) {
            return FakeResponse::invalid('payment', 'has a tax document');
        }

        $this->fake->merchant()->removePayment((int) $invoice['id'], (int) $payment['id'], $request->params['slug']);

        return new FakeResponse(204, '');
    }

    /**
     * Fire events (A.22). `cancel` works for proformas and for invoices of an account that is no VAT payer; it is
     * 422 `event` for an invoice of a VAT payer, a tax document, a correction, a final invoice, a proforma with tax
     * documents or settled by a final invoice, a cancelled document, and (with `cancel_paid_refused`) a paid invoice; a
     * locked document is 403 `document_locked`. Answers 204 (`fire_returns_document`: 200 with the document).
     */
    private function fire(FakeRequest $request): FakeResponse
    {
        $slug = $request->params['slug'];
        $invoice = $this->invoice($request);
        $input = $request->input();
        $event = (string) ($request->query['event'] ?? $input['event'] ?? '');
        $vatPayer = ($this->state($request)['account']['vat_mode'] ?? 'vat_payer') === 'vat_payer';
        $locked = ($invoice['locked_at'] ?? null) !== null;
        $cancelled = $invoice['status'] === 'cancelled';

        if (!in_array($event, self::FIRE_EVENTS, true)) {
            return FakeResponse::invalid('event', 'is not included in the list');
        }

        if ($locked && !in_array($event, ['unlock', 'mark_as_sent'], true)) {
            return FakeResponse::error(403, 'document_locked', 'The document is locked.');
        }

        $events = [];

        switch ($event) {
            case 'cancel':
                $taxDocuments = array_filter($invoice['payments'] ?? [], static fn (array $p) => ($p['tax_document_id'] ?? null) !== null);
                $refused = $cancelled
                    || !in_array($invoice['document_type'], ['invoice', 'proforma'], true)
                    || ($invoice['document_type'] === 'invoice' && $vatPayer)
                    || ($invoice['document_type'] === 'proforma' && ($taxDocuments !== [] || ($invoice['status'] === 'paid' && ($invoice['related_id'] ?? null) !== null)))
                    || ($invoice['document_type'] === 'invoice' && $invoice['status'] === 'paid' && $this->fake->switchOn('cancel_paid_refused'));

                if ($refused) {
                    return FakeResponse::invalid('event', 'cancel cannot be fired for this document');
                }

                $invoice['status'] = 'cancelled';
                $invoice['cancelled_at'] = $this->timestamp();
                $events[] = 'invoice_cancelled';
                break;
            case 'undo_cancel':
                if (!$cancelled) {
                    return FakeResponse::invalid('event', 'undo_cancel cannot be fired for this document');
                }

                $invoice['status'] = abs((float) $invoice['remaining_amount']) <= 0 ? 'paid' : (($invoice['sent_at'] ?? null) !== null ? 'sent' : 'open');
                $invoice['cancelled_at'] = null;
                $events[] = 'invoice_cancellation_removed';
                break;
            case 'mark_as_sent':
                $invoice['sent_at'] ??= $this->timestamp();
                $invoice['status'] = $invoice['status'] === 'open' ? 'sent' : $invoice['status'];
                $events[] = 'invoice_sent';
                break;
            case 'lock':
                $invoice['locked_at'] = $this->timestamp();
                $events[] = 'invoice_locked';
                break;
            case 'unlock':
                $invoice['locked_at'] = null;
                $events[] = 'invoice_unlocked';
                break;
        }

        $invoice['updated_at'] = $this->timestamp();
        $this->fake->state()->accounts[$slug]['invoices'][(string) $invoice['id']] = $invoice;

        foreach ($events as $name) {
            $this->fake->webhooks()->emit($slug, $name, $invoice);
        }

        return $this->fake->switchOn('fire_returns_document') ? FakeResponse::json(200, $invoice) : new FakeResponse(204, '');
    }

    /** Emails a document (204). The free plan has no messages: 403 `upgrade_required`. Each send is kept in the account's `messages`. */
    private function message(FakeRequest $request): FakeResponse
    {
        $slug = $request->params['slug'];
        $invoice = $this->invoice($request);
        $state = $this->state($request);
        $input = $request->input();

        if (Plans::normalize($state['account']['plan'] ?? null) === Plans::ZDARMA) {
            return FakeResponse::error(403, 'upgrade_required', 'Messages need a paid plan.');
        }

        $email = $input['email'] ?? $state['subjects'][(string) $invoice['subject_id']]['email'] ?? null;

        if (!is_string($email) || $email === '') {
            return FakeResponse::invalid('email', "can't be blank");
        }

        $this->fake->state()->accounts[$slug]['messages'][] = ['invoice_id' => (int) $invoice['id'], 'email' => $email];

        if ($this->fake->switchOn('message_sets_sent_at')) {
            $invoice['sent_at'] ??= $this->timestamp();
            $invoice['status'] = $invoice['status'] === 'open' ? 'sent' : $invoice['status'];
            $invoice['updated_at'] = $this->timestamp();
            $this->fake->state()->accounts[$slug]['invoices'][(string) $invoice['id']] = $invoice;
        }

        return new FakeResponse(204, '');
    }

    /**
     * The document a correction corrects (A.18): an issued, uncancelled invoice or final invoice of an account that is a
     * VAT payer (a rule of the UI; `correction_non_vat_payer` lifts it), with no other uncancelled correction unless
     * `correction_multiple`; otherwise 422.
     *
     * @return array<string, mixed>
     */
    private function corrected(array $state, mixed $id): array
    {
        $document = is_numeric($id) ? ($state['invoices'][(string) (int) $id] ?? null) : null;

        if (($state['account']['vat_mode'] ?? 'vat_payer') !== 'vat_payer' && !$this->fake->switchOn('correction_non_vat_payer')) {
            throw new FakeRejection(FakeResponse::invalid('document_type', 'correction is available to VAT payers only'));
        }

        if ($document === null || !in_array($document['document_type'], ['invoice', 'final_invoice'], true) || $document['status'] === 'cancelled') {
            throw new FakeRejection(FakeResponse::invalid('correction_id', 'is invalid'));
        }

        foreach ($state['invoices'] as $other) {
            if ($other['document_type'] === 'correction' && (int) ($other['correction_id'] ?? 0) === (int) $document['id'] && $other['status'] !== 'cancelled'
                && !$this->fake->switchOn('correction_multiple')) {
                throw new FakeRejection(FakeResponse::invalid('correction_id', 'has already been corrected'));
            }
        }

        return $document;
    }

    /**
     * The tax documents a final invoice deducts (A.36): each must exist, be a tax document and be settled by no other
     * final invoice yet; otherwise 422 `tax_document_ids` (the wording is assumed).
     *
     * @return list<array<string, mixed>>
     */
    private function advances(array $invoices, mixed $ids): array
    {
        $out = [];

        foreach (is_array($ids) ? $ids : [] as $id) {
            $document = $invoices[(string) (int) $id] ?? null;

            if ($document === null || $document['document_type'] !== 'tax_document' || ($document['related_id'] ?? null) !== null) {
                throw new FakeRejection(FakeResponse::invalid('tax_document_ids', 'is invalid'));
            }

            $out[] = $document;
        }

        return $out;
    }

    /**
     * A paid document Fakturoid issues after a proforma's payment: the final invoice of the whole proforma
     * (`related_id` = the proforma) or a tax document of one payment.
     *
     * @param array<string, mixed> $proforma
     */
    private function followup(string $slug, array $proforma, string $type, float $amount, string $paidOn): int
    {
        $id = $this->fake->nextId();
        $now = $this->timestamp();
        $sequence = ($this->fake->state()->accounts[$slug]['numbers'][$type] ?? 0) + 1;
        $this->fake->state()->accounts[$slug]['numbers'][$type] = $sequence;
        $share = (float) $proforma['total'] > 0 ? $amount / (float) $proforma['total'] : 1.0;
        $document = [
            'id' => $id,
            'custom_id' => null,
            'document_type' => $type,
            'public_html_url' => self::publicUrl($slug, $id),
            'number' => ($type === 'tax_document' ? 'DD' : '') . substr($paidOn, 0, 4) . '-' . str_pad((string) $sequence, 4, '0', STR_PAD_LEFT),
            'status' => 'paid',
            'issued_on' => $paidOn,
            'taxable_fulfillment_due' => $paidOn,
            'paid_on' => $paidOn,
            'subtotal' => round((float) $proforma['subtotal'] * $share, 2),
            'total' => round($amount, 2),
            'remaining_amount' => 0.0,
            'payments' => [],
            // A.36: a tax document points to the final invoice that settles it, none yet.
            'related_id' => $type === 'invoice' ? $proforma['id'] : null,
            'proforma_followup_document' => null,
            'url' => $this->url($slug, "invoices/{$id}.json"),
            'pdf_url' => $this->url($slug, "invoices/{$id}/download.pdf"),
            'created_at' => $now,
            'updated_at' => $now,
        ] + $proforma;
        $this->fake->state()->accounts[$slug]['invoices'][(string) $id] = $document;
        $this->fake->webhooks()->emit($slug, 'invoice_created', $document);

        return $id;
    }

    // ---- Helpers --------------------------------------------------------------------------------------------

    /** Shaped like a public page of Fakturoid; the token is obviously fake. */
    private static function publicUrl(string $slug, int $id): string
    {
        return "https://app.fakturoid.cz/{$slug}/p/fake-token-{$id}/document";
    }

    /** @return array<string, mixed> */
    private function state(FakeRequest $request): array
    {
        return $this->fake->account($request->params['slug']);
    }

    /** @return list<array<string, mixed>> lines with `id`, as Fakturoid returns them */
    private function lines(mixed $lines): array
    {
        if (!is_array($lines) || $lines === [] || !array_is_list($lines)) {
            throw new FakeRejection(FakeResponse::invalid('lines', "can't be blank"));
        }

        $out = [];

        foreach ($lines as $line) {
            if (!is_array($line) || trim((string) ($line['name'] ?? '')) === '' || !is_numeric($line['unit_price'] ?? null)) {
                throw new FakeRejection(FakeResponse::invalid('lines', 'need a name and a numeric unit_price'));
            }

            $out[] = [
                'id' => $this->fake->nextId(),
                'name' => (string) $line['name'],
                'quantity' => (float) ($line['quantity'] ?? 1),
                'unit_name' => $line['unit_name'] ?? null,
                'unit_price' => (float) $line['unit_price'],
                'vat_rate' => (float) ($line['vat_rate'] ?? 0),
                'sku' => $line['sku'] ?? null,
            ];
        }

        return $out;
    }

    /**
     * Subtotal and total, VAT per line, or per rate summary with the switch `vat_per_rate_summary` (unverified):
     * `without_vat` adds the VAT to the prices, `from_total_with_vat` takes them as gross; an account that charges no
     * VAT, or reverse charge, adds none (unverified).
     *
     * @return array{0: float, 1: float}
     */
    private static function totals(array $lines, string $mode = 'without_vat', bool $vat = true, bool $perRate = false): array
    {
        $subtotal = 0.0;
        $total = 0.0;
        $byRate = [];

        foreach ($lines as $line) {
            $amount = round($line['quantity'] * $line['unit_price'], 2);
            $rate = $vat ? $line['vat_rate'] / 100 : 0.0;
            $byRate[(string) $rate] = ($byRate[(string) $rate] ?? 0.0) + $amount;

            if ($mode === 'from_total_with_vat') {
                $subtotal += round($amount / (1 + $rate), 2);
                $total += $amount;
            } else {
                $subtotal += $amount;
                $total += round($amount * (1 + $rate), 2);
            }
        }

        if ($perRate && $mode !== 'from_total_with_vat') {
            $total = 0.0;

            foreach ($byRate as $rate => $sum) {
                $total += round($sum, 2) + round($sum * (float) $rate, 2);
            }
        }

        return [round($subtotal, 2), round($total, 2)];
    }

    /**
     * The buyer as the invoice prints it: `client_*` as sent, else copied from the subject (unverified which wins);
     * an empty string clears the subject's value only with `$emptyOverrides` (switch `client_empty_overrides`).
     *
     * @return array<string, mixed>
     */
    private static function client(array $input, array $subject, bool $emptyOverrides = true): array
    {
        $out = [];

        foreach (['name', 'street', 'city', 'zip', 'country', 'registration_no', 'vat_no', 'local_vat_no'] as $field) {
            $sent = $input['client_' . $field] ?? null;
            $out['client_' . $field] = $sent === null || ($sent === '' && !$emptyOverrides) ? ($subject[$field] ?? null) : $sent;
        }

        return $out;
    }

    /** A.11 switch: a second record with the same custom_id is refused only when `custom_id_unique` is on. */
    private function checkCustomId(array $records, array $input): void
    {
        $customId = $input['custom_id'] ?? null;

        if ($customId === null || $customId === '' || !$this->fake->switchOn('custom_id_unique')) {
            return;
        }

        foreach ($records as $record) {
            if (($record['custom_id'] ?? null) === $customId) {
                throw new FakeRejection(FakeResponse::invalid('custom_id', 'has already been taken'));
            }
        }
    }

    /** Exact filters plus `since` (created) and `updated_since` (ISO times). */
    private function matches(array $record, array $query, array $exact): bool
    {
        foreach ($exact as $field) {
            if (isset($query[$field]) && (string) ($record[$field] ?? '') !== (string) $query[$field]) {
                return false;
            }
        }

        foreach (['since' => 'created_at', 'updated_since' => 'updated_at'] as $param => $field) {
            if (isset($query[$param]) && new \DateTimeImmutable((string) $record[$field]) < new \DateTimeImmutable((string) $query[$param])) {
                return false;
            }
        }

        return true;
    }

    /** One page of 40, oldest first (A.8). */
    private function page(array $rows, array $query): array
    {
        ksort($rows, SORT_NUMERIC);
        $page = max(1, (int) ($query['page'] ?? 1));

        return array_slice(array_values($rows), ($page - 1) * FakeFakturoid::PAGE_SIZE, FakeFakturoid::PAGE_SIZE);
    }

    private function url(string $slug, string $path): string
    {
        return 'https://' . FakeFakturoid::HOST . FakeFakturoid::API_PREFIX . "/accounts/{$slug}/{$path}";
    }

    private function today(): string
    {
        return $this->fake->now()->setTimezone(new \DateTimeZone(self::TIME_ZONE))->format('Y-m-d');
    }

    private function timestamp(): string
    {
        return $this->fake->now()->setTimezone(new \DateTimeZone(self::TIME_ZONE))->format('Y-m-d\TH:i:s.vP');
    }
}
