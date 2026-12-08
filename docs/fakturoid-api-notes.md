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
| `custom_id_unique` | off | Whether `custom_id` is unique per account (A.11) | Duplicates are accepted; lookups by `custom_id` can return several records | A second subject or invoice with the same `custom_id` is refused with 422 `errors.custom_id` |
| `exchange_rate_autofill` | off | Whether the API fills `exchange_rate` itself for a foreign currency (A.17) | Missing rate is refused with 422 `errors.exchange_rate` | The fake fills a fixed rate (`FX_RATES`) |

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
| Totals | Prices without VAT; `total` adds VAT per line, rounded to 2 decimals | `vat_price_mode` values conflict between pages (A.16); rounding is not documented |
| Partial payments | Accepted; the document is paid when nothing remains | Implied, not stated (A.20) |
| PDF | `download.pdf` answers 204 only when the `pdf_not_ready` fault is injected | Fakturoid answers 204 "for a second or two" while rendering (A.29); the client waits 2, 4 and 8 s |

## Assumptions of the connection (FK02)

| Topic | What the package does | Why |
|---|---|---|
| A new access grant and the old one (A.4) | One cached grant per connection, in its credentials, shared by every process; renewed five minutes before expiry under the connection's row lock; never one grant per worker | Whether a new client-credentials grant revokes the previous one is not documented (the PHP library's README and the changelog disagree). With one shared grant the answer does not matter |
| `invalid_client` | A 401, or any answer with `error: invalid_client`, from `oauth/token` means the client is refused | The token endpoint's error bodies are not documented beyond OAuth2 |
| Grant requests and the monthly quota | `oauth/token` is not counted in the package's monthly count | Not documented; Fakturoid's own `api_calls_used` corrects the count either way |
| `plan` strings (A.40) | Read leniently ("Na každý den" → `na_kazdy_den`, any string with "test" → test account); unknown strings fall back to `api_calls_limit` (3,000, 20,000 and 10,000 name a plan, 1,500 does not) | The values are not documented |
| Features of a developer test account | Assumed to have all features (webhooks, pairing, inventory, Peppol) | Not documented |
| `api_calls_used` at a month's start | Not taken during the first two hours of a month | It is updated hourly (A.9), so it may still report the previous month |
| What counts against the quota | The package counts every answer it gets, errors and a 401 before a renewal included | Fakturoid does not say which answers count; the count only errs on the high side |

## Not served yet

Added by later cards: webhooks and `events/paid.json` (FK06), `proforma_followup_document`, tax documents, final
invoices and the bank pairing simulator (FK07, FK08), cancel rules, `fire.json`, corrections and payment removal
(FK09), `inventory_items.json?sku=` (FK03).

## Control endpoints of the HTTP mode

`/__fake/health`, `/__fake/journal` (GET, DELETE), `/__fake/reset`, `/__fake/faults` (POST, DELETE),
`/__fake/clock`, `/__fake/rate`, `/__fake/switches`, `/__fake/expire-tokens`, `/__fake/records`. They are not
journaled and have no authentication: local and demo use only.
