# Fakturoid API notes

What the package and its fake (`src/Testing/FakeFakturoid.php`) assume about the Fakturoid API v3
(https://www.fakturoid.cz/api/v3). Facts marked V in the specification were read on Fakturoid's own pages; facts
marked U are unverified, assumed or conflicting. Every U behaviour the fake models is a named switch or listed
below, so it can be checked against a real test account and corrected in one place.

Re-check this list against a Fakturoid developer test account before a release.

## Switches of the fake

Set them with `FakeFakturoid::switch($name, $on)` or `POST /__fake/switches {"name": true}`.

| Switch | Default | Unverified fact | Off | On |
|---|---|---|---|---|
| `client_empty_overrides` | on | Whether an empty string in a `client_*` field of an invoice overrides the subject's value (A.13) | `""` is ignored and the subject's value prints | `""` prints nothing |
| `custom_id_unique` | off | Whether `custom_id` is unique per account (A.11) | Duplicates are accepted; lookups by `custom_id` can return several records | A second subject or invoice with the same `custom_id` is refused with 422 `errors.custom_id` |
| `events_omit_related_objects` | off | Whether events name their document in `related_objects` (A.28) | Every event carries `[{type: Invoice, id}]` | No `related_objects`: the poller scans the invoice index instead |
| `exchange_rate_autofill` | off | Whether the API fills `exchange_rate` itself for a foreign currency (A.17) | Missing rate is refused with 422 `errors.exchange_rate` | The fake fills a fixed rate (`FX_RATES`) |
| `index_omits_payments` | off | Whether rows of `invoices.json` carry `payments` | The index rows carry them, so the poller syncs from the index | Only the detail has them: the poller queues `fakturoid.inbound` for a changed row |
| `payments_keep_updated_at` | off | Whether a payment moves the invoice's `updated_at` | It does | It does not: `updated_since` misses payments; a full payment still has its `invoice_paid` event, a partial one is found by the daily reconcile, which reads up to 20 open documents again |
| `pdf_marks_paid` | off | Whether the PDF of an invoice changes once it is paid (a paid stamp or the payment) | The PDF stays as issued | The bytes of a paid invoice's PDF differ |
| `search_omits_variable_symbol` | off | Which fields `invoices/search.json?query=` searches | The number, the variable symbol, the client's name, the order number and the note, as a substring | Not the variable symbol: only the package's own intents reveal a collision |
| `variable_symbol_rewritten` | off | Whether Fakturoid keeps a `variable_symbol` sent with a document (A.14) | It keeps it | It derives the symbol from the number anyway: the package raises `VS_MISMATCH` and keeps the one answered |
| `variable_symbol_strict` | off | Whether Fakturoid refuses a `variable_symbol` that is not 1 to 10 digits (A.14) | Any string is kept | 422 `errors.variable_symbol` (the package never sends one) |
| `vat_per_rate_summary` | off | Whether Fakturoid rounds VAT per line or once per rate summary | VAT per line, as the package predicts | VAT per rate: the total can differ from the order's by a minor unit, which the package reports as `drift_minor` |
| `webhook_retry_new_key` | off | Whether a retried webhook delivery keeps its `Idempotency-Key` (A.26) | The key stays, so the kernel's receipt drops the repeat | Each retry has a new key: the job's deduplication key `doc:<invoice id>` folds the repeats |
| `webhooks_unapproved` | off | How Fakturoid answers webhook management for an OAuth app it has not approved (A.25) | Webhooks are allowed on paid plans | 403 `{"error": "forbidden"}` (assumed body), mapped to `POLICY_REFUSED` |
| `tax_document_create_existing` | off | How `create_tax_document.json` answers for a payment that has a tax document already (A.20 documents only `422 {"errors": {"document": ["Tax document cannot be created"]}}`) | 422 `document`; the package reads the proforma back and takes the document it names | 201 with the payment as it is |
| `pairing_partial_amounts` | off | Whether Fakturoid's bank pairing records a transfer of another amount than the document's remaining amount | Only the exact remaining amount pairs; anything else stays in the bank | Any amount up to the remaining amount pairs as a partial payment |
| `correction_multiple` | off | Whether an invoice takes more than one correction (A.18) | A second uncancelled correction of the same invoice is refused with 422 `correction_id` "has already been corrected" (assumed wording): the package raises `CORRECTION_EXISTS` | Any number of corrections; the package still issues one per invoice |
| `correction_payment_positive` | off | Which sign a payment on a correction carries (A.18) | Only a negative `amount` (or none: what is left) is accepted; a positive one is 422 `amount` | A positive amount is accepted too. The package sends no amount either way |
| `cancel_paid_refused` | off | Whether `fire.json?event=cancel` refuses a paid invoice of a non-payer (A.22) | Allowed | 422 `event`: the package raises `CANCEL_REFUSED` |
| `correction_non_vat_payer` | off | Whether a non-VAT payer may issue a correction (A.18) | 422 `document_type` (a rule of the UI): a partial refund of a non-payer is `PARTIAL_REFUND_NON_VAT` | Taken: the partial refund is corrected for its amount |
| `correction_ignores_price_mode` | off | Whether a correction honours `vat_price_mode` (A.18) | It does | Its prices count without VAT: the total differs and the package raises `CORRECTION_TOTAL_MISMATCH` and pays nothing back |
| `fire_returns_document` | off | What `fire.json` answers (A.22) | 204 without a body | 200 with the document. The package reads the document back either way |
| `message_sets_sent_at` | off | Whether emailing a document (`invoices/{id}/message.json`) sets its `sent_at` | It does not: after a lost answer nothing proves the email, so the package raises `EMAIL_UNCONFIRMED` | It does: a lost answer is settled by `sent_at` |

## Assumptions without a switch

| Topic | What the fake does | Why it is an assumption |
|---|---|---|
| 403 `error` values (A.20, A.10, A.13) | `already_paid` for paying a paid document, `subject_limit_reached` for the free plan's sixth subject, `bank_account_missing` (mapped, not yet raised by the fake) | Fakturoid documents the statuses, not the body. `upgrade_required` and `document_locked` come from the task card. `Http\ErrorMap::POLICIES` maps the values to the package's codes; an unknown value is `POLICY_REFUSED` |
| 401 and 404 bodies | `{"error": "invalid_token"}` and `{"error": "not_found"}` | Not documented; the client classifies by status only |
| 422 wording | `can't be blank`, `has already been taken`, ... | Only the `{errors: {field: [..]}}` shape is documented (A.31) |
| `X-RateLimit` scope | One window for all requests of the credentials | Whether the limit is per user, per account or per app is not documented (A.7) |
| 429 | Answers `X-RateLimit` with `r=0` and the reset; no `Retry-After` | `Retry-After` is not documented (A.7) |
| `api_calls_used` | Counted live per account and restarted each month | Fakturoid updates it hourly (A.9); the package corrects its own count from it (FK02) |
| `plan` strings | `Zdarma`, `Na každý den` | The values `account.json` returns are not documented (A.40) |
| Proforma numbers | A separate series with a `P` prefix | Number formats of proformas are not documented |
| Totals | `without_vat`: `total` adds VAT per line, rounded to 2 decimals; `from_total_with_vat`: prices include VAT; an account that is no VAT payer, or reverse charge, adds no VAT | `vat_price_mode` values conflict between pages (A.16); whether VAT is rounded per line or per rate summary is not documented; what reverse charge does to the total is not documented |
| Partial payments | Accepted; the document is paid when nothing remains; each payment carries `created_at` | Implied, not stated (A.20); `created_at` on a payment is assumed |
| PDF | `download.pdf` answers 204 only when the `pdf_not_ready` fault is injected | Fakturoid answers 204 "for a second or two" while rendering (A.29); the client waits 2, 4 and 8 s |

## Assumptions of customers, items and mappings (FK03)

| Topic | What the package does | Why |
|---|---|---|
| Slovak company ids | `registration_no` = IČO, `vat_no` = IČ DPH (`SK` + 10 digits), `local_vat_no` = DIČ (10 digits, no prefix) | Fakturoid's subject docs (A.12). The package spec once put DIČ into `vat_no`; the docs win. To verify on a Slovak test account |
| A Czech buyer's `taxId` without `vatId` | Sent as `vat_no` | A Czech DIČ is the prefixed VAT id; there is no Czech `local_vat_no` |
| Subject search (`query`) | Substring over name, full name, email, email copy, `registration_no`, `vat_no` and the private note; never `custom_id`. The package filters the answers exactly | Documented fields; the fake does the same |
| Free plan subject limit | 403 `subject_limit_reached` | The body is not documented (see the 403 row above); the package makes it the review item `PLAN_SUBJECT_LIMIT` and does not retry |
| Inventory on a plan without it | 403 `upgrade_required` | Not documented; the package asks inventory only on Na maximum and treats the 403 as "no such feature" |
| `inventory_items.json?sku=` | An exact SKU filter; the package compares the SKU again | The filter is documented, its matching is not |
| `language` values | `cz`, `sk`, `en`, `de`, `fr`, `it`, `es`, `ru`, `pl`, `hu`, `ro` | Not checked against the API reference; a wrong value is a 422 at the first invoice |
| A deleted subject | The package does not re-read a linked subject before use (quota); the invoice step turns a 404 for it into the review item `SUBJECT_REFERENCE_STALE` (`SubjectResolver::staleReference()`) | The kernel cannot replace a stored reference yet |

## Assumptions of the invoice (FK04)

| Topic | What the package does | Why |
|---|---|---|
| Line amounts | Predicts Fakturoid's total as round(quantity × unit price) per line, plus round(line × rate / 100) per line with prices without VAT, half away from zero; sends `round_total: false` | Not documented. After creation FK05 compares Fakturoid's `total` and records a difference as `drift_minor`; an issued invoice is never edited |
| `vat_price_mode` | Sends only `without_vat` and `from_total_with_vat`, never on an account that is no VAT payer | The invoice page lists these two; the account page lists more (A.16) |
| `vat_rate` | Sent on every line of a VAT payer, also on discount, shipping and rounding lines | Its default is 0 (A.15) |
| Reverse charge | `transferred_tax_liability: true` with the lines' rates as resolved, prices without VAT, the expected total without VAT | Which rate the lines should carry and how Fakturoid totals them is not documented; to confirm with the accountant and on the test account |
| `client_*` | Sent from the order next to `subject_id`; Fakturoid is assumed to print them instead of the contact's. For a shared contact (`catch_all`) every field is sent, `""` when the order has none, so no other buyer's address or ids are inherited | Documented as fields of the invoice; which wins over the subject is not, nor whether `""` clears a value (switch `client_empty_overrides`). The fake prints the sent ones and falls back to the subject's |
| `exchange_rate` | A decimal string, units of the account currency per unit of the invoice currency (`25.10` for EUR on a CZK account) | The direction is the ČNB convention; not stated on the invoice page (A.17) |

## Assumptions of issuing and payments (FK05)

| Topic | What the package does | Why |
|---|---|---|
| `total`, `subtotal`, payment `amount` | Read as a JSON number or a decimal string (`Support\Decimal`), exact in minor units of the currency | Which one the API returns is not documented; the fake answers numbers |
| Looking an invoice up by `custom_id` | `GET invoices.json?custom_id=…`; only `document_type` `invoice` (or none) counts; one adopts, several are the review `IN_DOUBT_AMBIGUOUS` | The filter is documented (A.11); uniqueness is not (switch `custom_id_unique`) |
| A lost create | Nothing is decided before the last send is older than `http.timeout` + `operations.absent_margin_seconds` (120 s); then one invoice with the custom_id is adopted, several are the review `IN_DOUBT_AMBIGUOUS`, none is absent | Whether a write can land after its answer timed out is not documented |
| A lost payment | Adopted only when exactly one payment on the invoice's `payments[]` has the amount and `paid_on`, a `created_at` from 60 s before the operation was recorded to the end of the send window, and no intent of ours; several, or one without `created_at` or recorded after the window, become the review `IN_DOUBT_AMBIGUOUS`; nothing is decided before the window (last send + `http.timeout` + `operations.absent_margin_seconds`) has passed, as the write may still land | Payments carry no reference of ours; `created_at` on a payment is assumed (the fake sends it) |
| 403 on a paid invoice | The one unclaimed payment of the same amount and date is adopted; several are the review `IN_DOUBT_AMBIGUOUS`, none is `ALREADY_PAID` | A.20; the body value `already_paid` is assumed (see 403 values above) |
| `mark_document_as_paid` | Never sent: Fakturoid is assumed to mark the invoice paid when the payments cover it | A.20 implies it |
| PDF as issued | The job `fakturoid.pdf` is queued before the order points to the document; the PDF is then fetched once, right after the invoice is created and before any payment is posted; after a 204 or an error, for a document recorded earlier, or on a redelivery that finds no file, only by the job, which may run after a payment and then keeps whatever Fakturoid serves as the original | Whether a payment changes the PDF is not documented (switch `pdf_marks_paid`) |
| `exchange_rate` in the answer | Recorded in K44 as printed, source `fakturoid_invoice`, dated by `taxable_fulfillment_due` (else `issued_on`) | A fixed rate has no date of its own; K44 requires one |

## Emailing documents (FKMAIL)

`POST invoices/{id}/message.json`, checked 2026-12-27 at <https://www.fakturoid.cz/api/v3/invoice-messages>: 204 on success.
Fields: `subject`, `email`, `email_copy`, `message`, `deliver_now` (default false, matters only with a delivery window) and
`replace_with_defaults` (default true; when false, `email`, `subject` and `message` are required). The package sends only
`replace_with_defaults: true`, so the account's texts, recipient and delivery window apply.

With aFina's ledger of e-mails it also sends `email`, the address of the order (checked 2026-12-28 on the same page:
`replace_with_defaults` replaces *empty* fields, so a given `email` stays). `email_copy` is left out and so comes from the contact;
whether an empty one can be sent to prevent that is not documented.

| Topic | What the package does | Why |
|---|---|---|
| 403 `upgrade_required`, `email_delivery_disabled`, `quota_exhausted` | `EMAIL_PLAN_REQUIRED` and `EMAIL_DELIVERY_DISABLED` are final; the daily quota is tried again the next day | The values are documented; that they come with 403 is not verified (with another status they are `EMAIL_REFUSED`, and nothing is sent again); the size of the daily quota and the hour it resets are not (midnight in `fakturoid.timezone` is assumed) |
| `sent_at` | Read before a send (set: skipped) and as the only proof after a lost answer | Described as "Date and time of sending the document via email"; whether this endpoint sets it, or the status `sent`, is unverified |
| Contact without an address | The contact is read first and the email refused as `EMAIL_NO_ADDRESS` | How Fakturoid answers is not documented; the fake answers 422 `email` |
| Plan without messages | Not asked when the plan is known to be Zdarma | Messages are for paid plans |

## Assumptions of inbound sync (FK06)

| Topic | What the package and the fake do | Why |
|---|---|---|
| Webhook body | `{webhook_id, event_name, created_at, body}`; for every `invoice_*` event, payment events included, `body` is the invoice (its `id`; `invoice_id` is read first if present) | A.26 shows the envelope; the body of payment events is not documented |
| Webhook authentication | The `auth_header` given at creation is sent as `Authorization`; nothing is signed and there is no signed time | A.25; so the kernel's replay window does not apply and the token is the only secret |
| Retries | Up to 5 retries after a non-2xx answer (the fake stops after 6 tries) | A.26 |
| Webhooks on Zdarma | 403 `upgrade_required` | Seen on a production account |
| Installed events | §16.1 plus `invoice_sent`, so K44's delivery status follows a send from Fakturoid | `invoice_sent` is in A.26's list |
| `sent_at`, `cancelled_at`, `uncollectible_at` | Field names of the invoice for a send, a cancellation and an uncollectible mark; `status` `sent`, `cancelled`, `uncollectible` | Not checked against the API reference; the package also takes `status=cancelled` alone |
| Undoing a cancellation | The status returns to `paid`, `sent` or `open` and `cancelled_at` is cleared | Not documented |
| `events/paid.json` | Lists `invoice_paid` events, oldest first, 40 a page, filtered by `since` on `created_at`; `related_objects` `[{type: "Invoice", id}]`. The poller reads at most 5 pages a run, keeps `since` and the next page in the cursor while a pass is unfinished, and moves `paid_since` to the newest `created_at` only after the last page | A.28 names the endpoint and `since`; the content and the order are assumed. Newest first would make a backlog over 5 pages skip older events |
| Index order for `updated_since` | Oldest id first, 40 a page; the poller keeps one `updated_since` for the whole scan, goes on by page and, only when the scan is complete, moves the cursor to the time the scan began (local, so a row updated meanwhile onto a page already read is read next time), with 2 minutes of overlap for clock skew | Ordering of the index is not documented (A.8) |
| `status` filter of `invoices.json` | One status a request (`open`, `sent`, `overdue`, ...); the seed reads open, sent and overdue documents once per connection | Not in the spec's appendix (A.8). Refused (400/422): the seed reads the whole index once instead. Ignored (rows of other statuses): one pass covers every status and only unsettled rows are kept. The fake filters exactly |
| Removed invoice | A 404 on the detail | Not documented for deleted documents |
| Payments by hand | Same shape as API payments, `created_at` included | Assumed |

## Assumptions of proformas (FK07)

| Topic | What the package and the fake do | Why |
|---|---|---|
| Looking a proforma up by `custom_id` | `GET invoices.json?custom_id=…&document_type=proforma`; only rows of type `proforma` count | The filters are documented (A.11); whether they combine is not |
| `invoices/search.json` | `query` as a case-insensitive substring of the number, variable symbol, client name, order number and note; 40 a page, oldest first. The package keeps only exact symbol matches that are neither paid nor cancelled | The endpoint is listed; its fields and order are not documented (switch `search_omits_variable_symbol`) |
| `proforma_followup_document` | `final_invoice_paid`, `final_invoice`, `tax_document` or `none`; the fake refuses another value with 422 and defaults to `final_invoice_paid` | A.19; the default is assumed |
| Variable symbol of a proforma | Without one sent, the digits of the number; the package treats leading zeros as insignificant | Derivation documented loosely (A.14), the rest not (switches `variable_symbol_rewritten`, `variable_symbol_strict`) |
| A proforma's number series | The fake numbers proformas `P<year>-<seq>` apart from invoices; K44 keeps them in the series `proforma:<number format>`, as K44's legal number is unique without the kind | Numbering is the account's setting |
| Slovak advance rules | No default advance scenario for a VAT payer outside Czechia | The Czech rules (LB-CZ-VAT-20A-2, LB-CZ-VAT-28-8) are not assumed for other countries |

## Assumptions of bank payments and advances (FK08)

| Topic | What the package and the fake do | Why |
|---|---|---|
| `create_tax_document` | `POST invoices/{proforma}/payments/{payment}/create_tax_document.json`, no body; 201 answers the payment with `tax_document_id`. The package reads the proforma right before the POST and takes a tax document Fakturoid already issued; recovery reads `payments[].tax_document_id` again (there is no custom_id) and counts as absent only after the send window | Read from the public API v3 docs on 2026-12-08; the answer for an existing document is not documented (switch `tax_document_create_existing`) |
| Tax document of a partial payment | One per payment, on its amount ("a tax document to the received payment, on the same amount as the payment") | Documented for `proforma_followup_document=tax_document`; whether Fakturoid issues one by itself for a partial payment is not (switch `tax_document_on_partial_payment`) |
| Final invoice | `document_type=final_invoice` with `tax_document_ids` (all tax documents of the proforma) and `related_id` = proforma; the answer lists `paid_advances` (`id`, `number`, `variable_symbol`, `paid_on`, `vat_rate`, `price`, `vat`) and each tax document's `related_id` becomes the final invoice. The fake refuses a tax document that is unknown or settled by another final invoice with 422 `tax_document_ids` (assumed wording) and marks a final invoice with nothing left to pay as paid | Fields documented; the refusal and the paid status are assumed |
| Bank pairing | The fake pairs a transfer by variable symbol to the one unpaid, uncancelled proforma or invoice carrying it, only to a bank account with `pairing`, for the exact remaining amount; the payment carries `variable_symbol` and `bank_account_id`, and a proforma issues its follow-up document as for an API payment (`FakeMerchant::bankTransfer()`, `/__fake/merchant` action `bank_transfer`) | Pairing rules are Fakturoid's and not documented (switch `pairing_partial_amounts`) |
| `proforma_followup_document` on a payment | Not sent by the package with `mark_document_as_paid`; the proforma's own value decides | The page says the field needs `mark_document_as_paid=true`; what Fakturoid does with the field alone is not documented |
| `invoices/search.json` fields | The docs now list `variable_symbol` among the searched fields | `proforma.vs_search_verified` stays the owner's switch until checked on the test account |
| Deadline of a tax document | By the account's country: CZ `paid_on` + 15 days, SK by the day of receipt: the later of `paid_on` + 15 days and the month end before 2027, `paid_on` + 15 days from 2027, `paid_on` + 10 days from 2030-07-01; none elsewhere; `advance.document_deadlines` overrides it | LB-CZ-VAT-28-8, LB-SK-VAT-73-1B, LB-SK-VAT-85O-6, LB-SK-VAT-73-2030 in [legal-basis.md](legal-basis.md) |

## Assumptions of refunds and cancellations (FK09)

| Topic | What the package and the fake do | Why |
|---|---|---|
| Correction | `POST invoices.json` with `document_type=correction`, `correction_id` = the invoice, the invoice's subject, currency, rate, language, `oss` and reverse charge, `vat_price_mode=from_total_with_vat` for a refund (the invoice's mode for a cancel), negative quantities, `taxable_fulfillment_due` = the day of the corrective event, `note` = the reason. The fake answers negative `subtotal`, `total` and `remaining_amount`, numbers it `OD<year>-<seq>` and refuses a correction for a non-payer (422 `document_type`) or of a cancelled document or one that is not an invoice (422 `correction_id`) | `document_type=correction` and `correction_id` are documented; the signs, the numbering, the refusals and whether `vat_price_mode` is honoured on a correction are assumed (A.18; switches `correction_multiple`, `correction_payment_positive`) |
| Refund payment | `POST invoices/{correction}/payments.json` with `paid_on` and no amount, only when the invoice was paid in full and the correction's total matches; the correction is read first and a payment found is taken; a lost answer retries the delivery. The fake applies it as a negative amount and marks the correction paid | Whether Fakturoid expects a refund payment on a correction, and with which sign, is not documented (A.18) |
| Cancel | `POST invoices/{id}/fire.json?event=cancel`, no body; the document is read first and after a lost answer. The fake answers 204, emits `invoice_cancelled`, refuses (422 `event`) a cancelled document, a VAT payer's invoice, a proforma with tax documents or paid with a final invoice, a correction or a tax document; a locked document is 403 `document_locked`. `undo_cancel`, `mark_as_sent`, `lock` and `unlock` are served too | `fire.json` and its events are documented (A.22); the refusals and the answer are assumed (switches `cancel_paid_refused`, `fire_returns_document`) |
| Payment removal | `DELETE invoices/{id}/payments/{payment}.json`: 204, 404 for an unknown payment, 422 `payment` for one with a tax document. The package never calls it | The endpoint is documented; the refusal is assumed (A.23) |
| Deleting documents | Never: deleting releases the number (A.23; LB-CZ-ACC-NO-DELETE) | Documented |
| Slovak correction | `issued_on` today, `taxable_fulfillment_due` the invoice's own (the original supply date), reason in `note` | LB-SK-VAT-71-2, LB-SK-VAT-74-3C; whether Fakturoid prints the original supply date on a correction is assumed |
| Refunds of bank payments | A Fakturoid bank payment captured in aFina cannot be refunded through Finance yet (KR-17); `fakturoid:refund` records it by hand and raises `REFUND_NOT_IN_SHOP` | Kernel gap, not a Fakturoid fact |

## Assumptions of the connection (FK02)

| Topic | What the package does | Why |
|---|---|---|
| Flow (A.4) | Authorization code through the aFina kernel's OAuth connect, declared as an `OAuthProfile` without PKCE or scopes: authorize at `/api/v3/oauth` (`client_id`, `redirect_uri`, `response_type=code`, `state`), exchange at `POST /api/v3/oauth/token` with HTTP Basic and `grant_type=authorization_code`, `code`, `redirect_uri`; refresh with `grant_type=refresh_token`; the `User-Agent` goes with every token call | Verified against /api/v3/authorization on 2026-12-08: the code lives 5 minutes, the refresh token does not expire and is not rotated (the refresh answer has none), `oauth/revoke` takes `token` |
| A rotated refresh token | Declared as not rotated; the kernel still stores one if a refresh ever answers it | Not documented; costs nothing |
| A new access grant and the old one | One access token per connection, kept by the kernel in its credentials and shared by every process; refreshed five minutes before expiry under the connection's row lock; never one per worker | Whether a new access grant revokes the previous one is not documented. With one shared grant the answer does not matter |
| Token endpoint errors | Classified by the kernel: a 401, or `error` `invalid_grant`, `invalid_client`, `unauthorized_client` or `connection_revoked`, means "connect again" (`needs_reauth`); a 429 or a 5xx is retried later; other 4xx are client errors. An answer without `expires_in` counts as valid until refused (Fakturoid sends 7200) | The page documents no error bodies; these are OAuth2's (RFC 6749). The fake answers a refused code or refresh grant with 400 `invalid_grant` and a refused app with 401 `invalid_client` |
| Redirect URL | aFina's OAuth callback (`…/modules/<md5 of "aFina">/oauth/callback` or `oauth.callback_url`); Fakturoid requires an exact match and refuses `localhost`, so a local site uses a nip.io host. The fake refuses a `localhost` redirect URL too | Documented |
| Where the shop registers its OAuth app | The help texts point to Fakturoid's help "OAuth 2 pro tvůrce aplikací" | The exact menu path for an authorization code app is not verified; check on the test account (gate G4) |
| Webhooks with the authorization code flow | `fakturoid:webhooks:install` tries; a 403 other than `upgrade_required` is read as "not approved" and the connection is polled | Webhook management through the API needs Fakturoid support's approval per app (A.25); the refusal body is not documented (switch `webhooks_unapproved`) |
| Grant requests and the monthly quota | `oauth/token` is not counted in the package's monthly count | Not documented; Fakturoid's own `api_calls_used` corrects the count either way |
| `plan` strings (A.40) | Read leniently ("Na každý den" → `na_kazdy_den`, any string with "test" → test account); unknown strings fall back to `api_calls_limit` (3,000, 20,000 and 10,000 name a plan, 1,500 does not) | The values are not documented |
| Features of a developer test account | Assumed to have all features (webhooks, pairing, inventory, Peppol) | Not documented |
| `api_calls_used` at a month's start | Not taken during the first two hours of a month | It is updated hourly (A.9), so it may still report the previous month |
| What counts against the quota | The package counts every answer it gets, errors and a 401 before a renewal included | Fakturoid does not say which answers count; the count only errs on the high side |

## Not served yet

Subject updates (`PATCH subjects/{id}.json`) are not served: the package never changes a contact.

## Control endpoints of the HTTP mode

`/__fake/health`, `/__fake/journal` (GET, DELETE), `/__fake/reset`, `/__fake/faults` (POST, DELETE),
`/__fake/clock`, `/__fake/rate`, `/__fake/switches`, `/__fake/expire-tokens`, `/__fake/records`,
`/__fake/webhooks/deliveries` (GET; the token left out), `/__fake/webhooks/flush` (POST: sends the pending
deliveries to their URLs) and `/__fake/merchant` (POST `{action, invoice_id, …}`: `pay`, `bank_transfer` (`variable_symbol`, `amount`, `paid_on`), `remove_payment`, `send`,
`cancel`, `undo_cancel`, `uncollectible`, `edit`, `remove`). They are not journaled and have no authentication:
local and demo use only.
