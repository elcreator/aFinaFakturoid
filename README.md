# aFinaFakturoid

Fakturoid (fakturoid.cz) invoicing for Evolution CMS shops, built on the aFina integration kernel. The package talks
to the shop only through aFina: orders through the kernel's order ports, money through aFina Finance, connections,
mappings, operations and webhooks through the kernel.

> **Status: early development.** The package skeleton, the Fakturoid HTTP client, a fake Fakturoid for tests and the
> Fakturoid connection (OAuth connect, account snapshot, health check, monthly quota), order routing, customer
> matching, mappings and the review queue exist; invoices do not yet. Nothing here is ready for
> production use yet.

Documentation lives in [docs/](docs/). The package needs aFina 0.1.7 or later, whose OAuth connect it uses.

## Connection

A Fakturoid connection is one Fakturoid account in one environment (`live`, or `test` for a developer test account).
It is a kernel connection of the provider `fakturoid` and the type `invoicing`, so it appears in aFina's Connections
tab, in the `afina:connection:*` commands and in the agent tools like any other.

| Field | Kind | Notes |
|---|---|---|
| `label` | setting | Optional name in the manager |
| `account_slug` | setting, required | The account part of your Fakturoid address (`app.fakturoid.cz/<slug>`). It is also the connection's **account key**: create the connection with the slug as its account, and one account has at most one connection per environment. `fakturoid:accounts` lists the slugs your credentials can use |
| `contact_email` | setting, required | Your own technical contact. Fakturoid requires it in the `User-Agent` of every request. Never a customer's address |
| `client_id` | secret, required | Of your own OAuth 2 app (integration) in Fakturoid, registered as Fakturoid's help "OAuth 2 pro tvůrce aplikací" describes, with the redirect URL shown on the connection's card in aFina → Connections |
| `client_secret` | secret, required | Shown next to the client id. Stored encrypted |
| `webhook_token` | secret, optional | What Fakturoid sends with each webhook; generated when webhooks are installed |
| `vat_payer` | `auto`, `yes`, `no` | `auto` reads the account's VAT mode |
| `plan` | `auto`, `zdarma`, `na_lehko`, `na_kazdy_den`, `na_maximum`, `test` | `auto` reads the account's plan and monthly request limit. Set it when the plan is not recognised. `test` only on a test connection |

The settings are checked before anything is stored: the slug is lower-case letters, digits and dashes, the email is
valid, and `test` is refused on a live connection. A secret passed as a setting is refused by the kernel.

### Creating and connecting

A connection is created with its settings and the OAuth app's client id and secret, then **connected**: a manager
with the aFina permission `afina_manage` clicks **Connect** on the connection's card in **aFina → Connections** and
approves the app on Fakturoid's page. Until then the connection is `pending_auth` and nothing is sent for it. Creating goes through
the kernel's `ConnectionManager` every way; connecting needs the manager, whatever way created the connection.

- **Manager:** aFina → Connections → New → Fakturoid, then fill in the form.
- **Console:** settings as options, secrets only from standard input or environment variables (never arguments):

  ```sh
  printf '{"client_id":"…","client_secret":"…"}' | php artisan afina:connection:create fakturoid \
      --account=my-shop --config=account_slug=my-shop --config=contact_email=tech@example.test --stdin
  # New secrets later:
  printf '{"client_secret":"…"}' | php artisan afina:connection:credentials <connection id> --stdin
  ```

- **Agent tools:** `afina.connection.save` with the same fields (secrets in `credentials`).
- **Config:** declare it in `cms.settings.aFina.connections` and run `php artisan afina:connections:sync` (by hand or
  on deploy). Secrets are named by environment variable:

  ```php
  'connections' => [[
      'key' => 'fakturoid-main', 'provider' => 'fakturoid', 'environment' => 'live', 'account_key' => 'my-shop',
      'config' => ['account_slug' => 'my-shop', 'contact_email' => 'tech@example.test'],
      'credentials_env' => ['client_id' => 'FAKTUROID_CLIENT_ID', 'client_secret' => 'FAKTUROID_CLIENT_SECRET'],
  ]],
  ```

  The sync keeps the account snapshot the package stores and the authorization the kernel keeps from Connect.

### What the check does

"Test connection", every save and `fakturoid:doctor` run the same read-only steps:

1. the OAuth app's client id and secret present, else `pending_auth` with what is missing;
2. the authorization from Connect present, else `pending_auth` (`missing: authorization`);
3. an access grant refreshed from it; a revoked authorization or a refused app gives `needs_reauth`;
4. `account.json` of the slug; a slug the authorization cannot use gives `error` with a pointer to `fakturoid:accounts`;
5. a bank account exists;
6. what the plan offers: webhooks, bank pairing, inventory, Peppol;
7. what is left of the monthly quota.

The result is `active`, or `degraded` with codes: `no_bank_account`, `no_webhooks`, `no_pairing`, `no_inventory`
(only when `items.mode` is `sku` or `items.require_inventory` is on), `quota_low`, `quota_exhausted`,
`advance_scenario_unset` (only when proformas are issued automatically or for payment methods, `advance.scenario`
is not set and the account's VAT status is unknown), `vs_check_unavailable` (`proforma.variable_symbol` is `order`
and `proforma.vs_search_verified` is not set) and `account_blocked`. The check also shows the advance scenario
in effect: `tax_document` for a VAT payer, `final_on_payment` otherwise, unless `advance.scenario` says otherwise.
When Fakturoid does not answer, the connection stays usable as `degraded`. A connection that needs to be connected
again becomes active only after its authorization was refreshed at Fakturoid in that check.

While running, a refused refresh (the owner revoked the access in Fakturoid) or a 401 that a refresh does not fix
moves an active connection to `needs_reauth`, and a 402 (account blocked for an unpaid Fakturoid invoice) to
`degraded`. Only active and degraded connections send requests; paused and disabled ones are never moved.

### Connecting: the authorization code flow

The package uses Fakturoid's OAuth2 authorization code flow, which Fakturoid asks for in integrations used by many
accounts, such as a shop plugin; access through client credentials can be removed there. Connecting is the aFina
kernel's OAuth connect (see "Connecting with OAuth" in aFina's README): the package only declares how Fakturoid
speaks OAuth. Each shop registers its own OAuth app in its Fakturoid account, with aFina's redirect URL:

`https://<your site>/<manager>/modules/<md5 of "aFina">/oauth/callback` (or aFina's `oauth.callback_url`)

The connection's card in aFina → Connections and `fakturoid:doctor` print it. Fakturoid refuses `localhost` as a
redirect URL; for development open the site under a host on nip.io, such as `shop.127.0.0.1.nip.io`, which resolves
to your machine.

- **Connect** sends the browser to Fakturoid's authorize page with aFina's one-time `state` (bound to the connection,
  the manager who clicked and the redirect URL, valid for 10 minutes, usable once), without PKCE or scopes, which
  Fakturoid does not use.
- aFina's callback runs inside the manager (session, `afina_manage`) and only for the manager who started. It
  exchanges the code within Fakturoid's 5 minutes with HTTP Basic and the connection's `User-Agent`, keeps the
  refresh token (it does not expire and is never rotated) and the first access token encrypted with the
  connection, then tests the connection.
- Access tokens last two hours and the kernel refreshes them five minutes before they expire, once for all
  processes; one token per connection is kept, never one per worker. A 401 on a call gets one new token and one
  repeat; a 401 for that token too moves the connection to `needs_reauth` and drops the token.
- A refused refresh moves the connection to `needs_reauth`; **Connect again** fixes it. A new secret of the same app
  keeps the authorization; another app needs a new connect.

A future hosted relay reuses the same flow with its own registered app. The client asks a `TokenProvider` for its
grant, so another source of grants can be plugged in.

### Why a package connection source

The Fakturoid kind is a package `ConnectionSource`, not a connector manifest. Only a source gives `pending_auth`
until the secrets are entered, settings validation before a save and fields bound after connect. The price: the
kernel validates mapping values only for connector manifests, so Fakturoid mappings are checked when used and by a
package command (a kernel gap). No manifest of the same id is registered, as the kernel's own source answers first
and would hide this one.

### Console

- `php artisan fakturoid:accounts <connection id or slug>`: the accounts the authorization can use, with slug,
  name and company id. Nothing about the user behind it is shown.
- `php artisan fakturoid:doctor [<connection id or slug>]`: tests one or every Fakturoid connection and prints the
  check's steps and codes, the plan, the quota (used, limit, the estimate of orders left, the poll interval), the
  environment and aFina's redirect URL to register in the Fakturoid OAuth app.
- `php artisan fakturoid:invoice <order> --reason="…"`: issues the invoice of an order now in its routed connection
  (the manual trigger; see [Issuing invoices and payments](#issuing-invoices-and-payments)).

## Plans and quotas

| Plan | Requests a month | Webhooks | Bank pairing | Inventory | Peppol |
|---|---|---|---|---|---|
| Zdarma | 1,500 | no | no | no | no |
| Na lehko | 1,500 | yes | no | no | yes |
| Na každý den | 3,000 | yes | yes | no | yes |
| Na maximum | 20,000 | yes | yes | yes | yes |
| Developer test account | 10,000 | assumed yes | assumed yes | assumed yes | assumed yes |

The package works from **Zdarma** up, with Zdarma's limits: 1,500 requests a month, 5 subjects (customers), no
webhooks (Fakturoid is polled) and no bank pairing, so payments are marked by hand. **Na každý den** is recommended.

Fakturoid does not stop the API at the limit: a one-off overage is tolerated, repeated overage is billed or needs a
plan change. The package counts every request it sends per connection and calendar month (in
`fakturoid.timezone`, Europe/Prague by default) and raises its count to Fakturoid's own (`api_calls_used`, read at
most once an hour) whenever that is higher.

- `quota.monthly`: `auto` (the account's `api_calls_limit`, else the plan's limit above) or a number.
- At 75 % the check reports `quota_low`.
- At 100 % `quota.on_exhausted` decides: `continue` (default) goes on and logs a warning once a day; `defer`
  throttles the connection until 00:05 on the first day of the next month, and deliveries wait. The connection
  check still runs while it waits.
- A 429 whose window resets more than 15 minutes later throttles the connection until then.
- Polling (where webhooks are missing) spends `poll.budget_share` (20 %) of what is left, spread evenly over the
  rest of the month, never more often than every `poll.min_minutes` (5).
- One order costs about 6 to 9 requests; the estimate of orders left uses 9.

The manager shows all this with the connection: its status and codes, and in the last check the plan, the features,
the requests used, the limit and the orders left. `fakturoid:doctor` prints the same on the console.

## Routing

Each Fakturoid connection gets every order of its environment; exactly one of them handles it. `test` orders never go
to a `live` connection and the other way round.

- Without rules, the only Fakturoid connection of the environment takes the order. Two or more without a rule are
  `ROUTING_AMBIGUOUS`, a permanent failure: add a rule.
- `routing.rules`, first match wins, match on `currency`, `lang`, `domain` and `country` (the billing country), a
  value or a list, case-insensitive. `connection` is a connection id, account slug or config key:

  ```php
  'routing' => ['rules' => [
      ['match' => ['currency' => 'EUR', 'country' => ['SK']], 'connection' => 'my-sk-account'],
  ]],
  ```

- A rule with an empty `match` takes every order. A malformed rule (an unknown match field such as `curency`, no
  `connection`, a value that is not text) holds every order back (`ROUTING_RULES_INVALID`) until it is fixed; it is
  never skipped, as that could send orders to another account.
- Orders no rule matches go to the one connection no rule names.
- A connection that cannot take orders right now (not connected yet, needs a new connect, paused) keeps its orders
  waiting (`ROUTING_NO_CONNECTION`); they are never sent to another account. Disabled connections do not count.
- Once the first document of an order is issued, the order is pinned to its connection for good, whatever the
  rules say later.

## Customers (subjects)

The buyer becomes a Fakturoid contact (subject), found in this order:

1. the contact already linked to the customer (or guest) in aFina, without asking Fakturoid;
2. a contact whose `custom_id` is `evo:<site>:<order source>:customer:<id>` (a guest:
   `evo:<site>:<order source>:guest:<hash>`), so two order sources never share a contact by customer id;
3. for a company with an IČO: a contact with exactly that `registration_no`;
4. otherwise by exactly the same email (persons, and companies without an IČO);
5. a new contact.

Two or more fitting contacts, or a contact whose company ids differ from the order, go to the **review queue**
instead of being guessed; the package never changes an existing contact. On Zdarma (5 contacts) the sixth buyer is a
review item `PLAN_SUBJECT_LIMIT` too: upgrade, delete contacts, or set `subjects.mode` to `catch_all` with
`subjects.catch_all_subject_id`, one contact for all private buyers (companies keep their own).

Company ids come from the order as the shop stored them and are never derived from each other:

| Order (aFina) | Czech buyer | Slovak buyer |
|---|---|---|
| `companyId` | `registration_no` (IČO) | `registration_no` (IČO) |
| `vatId` | `vat_no` (DIČ, `CZ…`) | `vat_no` (IČ DPH, `SK…`) |
| `taxId` | `vat_no` when there is no `vatId` | `local_vat_no` (DIČ, 10 digits, no prefix) |

A buyer is Slovak by the billing country; without one, by an `SK` VAT id, else by the account's country. A billing
country stored as free text is mapped with `subjects.country_map` (`'Slovensko' => 'SK'`).

## Mappings

Per connection, in aFina's mappings. A mapping saved for one order source wins over the one for all sources, key
by key (`rate:21` of the source, then `rate:21` of all sources, then `*` of the source, then `*` of all):

| Domain | Key | Value |
|---|---|---|
| `fakturoid.vat_rate` | `rate:<percent>`, `code:<tax code>`, `shipping`, `*`; under OSS each with `country:<ISO>:` in front | `{"vat_rate": "21"}`, one of `tax.allowed_rates` of the account's country (of `<ISO>` for a `country:` key) |
| `fakturoid.item` | `sku:<sku>` | `{"inventory_item_id": 123}` (Na maximum) |
| `fakturoid.payment_method` | the shop's method code, `kind:<kind>`, `*` | `{"payment_method": "bank"}`: bank, cash, cod, card, paypal, or custom with `custom_payment_method` |
| `fakturoid.number_format` | `invoice`, `proforma`, `correction`, `currency:<ISO>` | `{"number_format_id": 5}` |
| `fakturoid.bank_account` | `currency:<ISO>`, `*` | `{"bank_account_id": 7}` |
| `fakturoid.language` | the order's language, `*` | `{"language": "sk"}` |
| `fakturoid.tax_scenario` | `country:<ISO>`, `*` | `{"oss": "disabled", "transferred_tax_liability": false}`, optional `supply_code`; not OSS and reverse charge together |

Without a payment method mapping, bank transfer, card, cash on delivery and cash map to bank, card, cod and cash.

aFina does not yet check mapping values of a package connection when they are saved, so check them here:

- `php artisan fakturoid:mappings:check <connection>`: every mapping, against the Fakturoid account too (number
  formats, bank accounts and their currency, inventory items); exit code 1 when one is broken. `--no-remote` checks
  locally only.
- `php artisan fakturoid:mappings:export <connection> [--domain=…] > mappings.json`: JSON, no secrets.
- `php artisan fakturoid:mappings:import <connection> mappings.json [--dry-run] [--no-remote]`: checks every row
  first; one invalid row and nothing is written. Mappings managed by config are left alone and reported.

Lines link to inventory by `items.mode`: `adhoc` (default), `sku` (Fakturoid loads the item by the variant SKU or
SKU) or `mapped` (`fakturoid.item`, for the order source first, then for all sources). With
`items.require_inventory`, a line without an item is `UNMAPPED_PRODUCT`, so in `adhoc` mode every line is.
Below Na maximum lines stay ad hoc.

## Tax and the invoice

`Invoice\InvoiceBuilder` turns an order into the body of a Fakturoid invoice without sending it; later steps send
it. The package computes no tax and decides no tax treatment: it carries what the shop stored and what you mapped,
and refuses with a code and a remedy where neither answers. It never leaves a VAT rate to Fakturoid's default of
0 %.

- **VAT status** comes from the account (`vat_mode`, read when the connection is tested) or the connection's *VAT
  payer* setting. `non_vat_payer` and `identified_person` (an identified person, Czech or Slovak) invoice without VAT: no
  `vat_rate`, no `vat_price_mode`, prices as the buyer paid them: a gross price, or one known to include VAT
  (or at 0 %); a net price alone is refused (`PRICE_MISSING`).
- **Price mode** (VAT payers): the lines' `prices_include_tax`, else the order totals', else
  `tax.prices_include_tax_default`. With VAT: `from_total_with_vat`; without: `without_vat`. One invoice has one
  mode, so an order mixing both is refused.
- **VAT rate of a line**, first found wins: the mapping `code:<tax code>`, the mapping `rate:<shop rate>`, the shop's
  rate, the mapping `*`. Shipping: `rate:<shipping rate>`, the shipping rate, `shipping`, `*`. The rate must be one
  of `tax.allowed_rates` for the account's country. Nothing found is `MAPPING_INVALID` naming the keys to add.
- **Discounts**: a line discount becomes a negative line at the line's rate; a discount on the whole order becomes
  one negative line only when all lines share one rate (else `DISCOUNT_MIXED_RATES`).
- **Shipping** is its own line, named by `shipping.line_name` or the shop's method; none when nothing is delivered
  or it costs nothing.
- **Totals**: the lines add up to the order total exactly. A difference within `rounding.tolerance_minor` per line
  (at most `rounding.tolerance_max_minor`) becomes a visible rounding line at 0 %; a larger one is the review item
  `TOTAL_MISMATCH` with both amounts, never a silent correction.
- **Currency**: the order's. Another currency than the account's needs `currency.rate_source` `fixed` and a rate in
  `currency.fixed` (`'EUR' => '25.10'`, units of the account currency per unit), else `EXCHANGE_RATE_REQUIRED`.
- **OSS and reverse charge** come only from the mapping `fakturoid.tax_scenario` of the billing country. Under OSS
  the rates are the destination's: add `tax.allowed_rates` for it and map `country:<ISO>:rate:<shop rate>`.
  Reverse charge needs the buyer's VAT id and prices without VAT, and adds no VAT to the total. An account that
  charges no VAT gets neither.
- **Buyer**: the invoice's `client_*` fields come from the order (name, address, company ids as for contacts), so a
  shared contact (`catch_all`) still prints the right buyer. To a shared contact every buyer field is sent, empty
  where the order has none, so nothing of the contact's own address or ids is printed.
- `custom_id` is `evo:<site>:<order source>:order:<id>`. `number` and `variable_symbol` are never sent.

A listener may add fields to the payload before it is sent:

```php
use Elcreator\aFinaFakturoid\Invoice\InvoicePayloadEvent;

app('events')->listen(InvoicePayloadEvent::NAME, function (InvoicePayloadEvent $event) {
    $event->payload['footer_note'] = 'Thank you for your order.';
});
```

The result is checked again: `custom_id`, `subject_id`, `currency`, `document_type` and `round_total` unchanged, no `number` or
`variable_symbol`, the tax treatment and `exchange_rate` unchanged (`vat_price_mode`, `oss`, `transferred_tax_liability`, `supply_code`,
each line's rate; an added line only at a rate the invoice already has, or 0 under reverse charge), and the same total. Otherwise the order is refused
(`PAYLOAD_HOOK_INVALID`).

## Issuing invoices and payments

Each Fakturoid connection that is not disabled has a consumer of aFina's payment events,
`afinafakturoid/<connection>/payments.v1`, and one of order events, `…/orders.v1`, whatever the triggers: an order
whose proforma may exist is recovered and held from its events even when no trigger reads orders, and an order event
with nothing to do is skipped before the order is read. Each gets the smallest minimisation allowlist that works unless you configured one for its id
(`Delivery\Consumers::PAYMENTS_ALLOW`, `ORDERS_ALLOW`). A payment of no order (an empty `allocations`) is
acknowledged and skipped. A policy of your own must allow `/allocations` whole: aFina drops an empty list allowed
only by its members, and a view without `allocations`, or with an allocation missing a member, fails with
`MINIMISATION_POLICY_MISSING` rather than losing an invoice. The order itself is always read through aFina's order port, never from the event. A capture without a
`fact_id` is keyed by its event id; a key longer than 191 characters keeps its start and a SHA-256 of the whole.

- **Trigger** (`invoice.trigger`): `on_payment` (default) issues the invoice when a capture by another provider than
  Fakturoid makes the captures of the order cover its total. The captures are summed from aFina Finance (every
  page, up to 5000 records; past that the invoice waits), each less its refunds; without Finance only the amount the capture allocates to the order counts, whatever its
  `ledger_kind`. A deposit never issues it; deposits and partial payments wait (`AWAITING_FULL_PAYMENT`) and are posted on the invoice once the
  final payment issued it. In a payment of several orders each order goes on its own: the ready ones are issued
  and paid, one that fails for good gets a review on its own order (with the failure's code), and the event waits
  for the others; it fails only when none is left waiting.
  Each order's Fakturoid payment is keyed `<fact>/<order source>/<order id>` (both url-encoded); one posted by 0.1.10
  under `<fact>:<order id>` is found again on a retry and not posted twice. A single-order fact can hold that very
  id, so what is stored under `<fact>:<order id>` (the payment's reference, or its intent on the invoice) counts as
  this order's only when the event that wrote it is this one, or when its intent names the same aFina Finance
  payment (Finance's fact ids are uuids, never `<fact>:<order id>`); the same holds the other way, for a
  single-order fact whose id holds a colon. Payment intents keep the event that opened them (`event_id`).
  Known limits: what nothing proves this capture's is the review `POSSIBLE_DUPLICATE_PAYMENT` and nothing is posted:
  a payment of another fact under that ref; a 0.1.10 payment of a provider other than Finance whose fact comes back
  under another event id; an intent 0.1.10 left in flight (it kept no event) of such a payment; and a single-order
  fact of such a provider whose id holds a colon, delivered again under another event id once anything of it is
  stored. Check the payments on the invoice and enter the order's payment in Fakturoid by hand
  if it is missing.
  The order's route is pinned to the connection before its first invoice is created; an invoice found without the
  pin pins it, and a pin to another connection is the review `ROUTE_PIN_CONFLICT` (nothing is issued).
  `on_status` issues it when the order reaches one of `invoice.supply_statuses` (the shop's status codes).
  `manual`: `php artisan fakturoid:invoice <order> --reason="…"`. Under `on_status` and `manual` a capture waits
  for the invoice (`AWAITING_INVOICE`); pick an `invoice.taxable_date` the trigger provides (`payment_date` needs
  a payment).
- **One invoice per order and connection.** `invoice.create` runs through aFina's operations: before creating, the
  package looks for an invoice with the order's `custom_id` and adopts it; several are the review
  `IN_DOUBT_AMBIGUOUS`. An answer lost after sending is looked up the same way before anything is sent again,
  once the send window has passed (a send may still land): one invoice adopts it, several are `IN_DOUBT_AMBIGUOUS`.
- **Payments.** Each capture becomes one Fakturoid payment: the amount allocated to the order, at most what is left
  of its Finance payment (captured less refunded, less what its other captures already claimed). A capture with
  nothing left posts nothing (receipt `payment_skipped: refunded`); captures of one Finance payment, in any connection,
  are claimed one at a time under a named lock (`fakturoid_locks`), and an attempt known not to have been sent
  (refused, never sent, or proven absent) is lowered to what is left first (as a new operation when the amount
  changes) or voided; a refund after posting corrects the invoice (see Refunds and cancellations). The amount of the first attempt is kept for retries and recovery: a capture with an attempt on
  record is always looked up first, and an attempt proven never sent whose capture is refunded in full by then is
  voided instead of sent; `paid_on` the capture's date in `fakturoid.timezone`,
  `send_thank_you_email` from `payments.thank_you_email`. The payment intent
  is stored before sending, so the package never takes its own payment for a new one later. A capture in another
  currency than the invoice is refused (`CURRENCY_MISMATCH`). After a lost answer nothing is decided until the send
  window has passed, as the write may still land; then the payment is adopted only when exactly one unclaimed payment
  of the same amount and date, created within the window, is on the invoice; several, or one without `created_at`,
  are the review `IN_DOUBT_AMBIGUOUS`. On an invoice that
  is already paid the one unclaimed payment of the same amount and date is adopted; several are
  `IN_DOUBT_AMBIGUOUS`, none is the review `ALREADY_PAID`.
- **Loops.** The package ignores its own events and captures whose provider is Fakturoid (those come from
  Fakturoid's side), and issues no invoice for an order that has a Fakturoid proforma: its captures are posted on
  the proforma (below), and any other way to an invoice is the review `PROFORMA_OPEN`.
- **Legal record.** The invoice is recorded in aFina's legal documents with what Fakturoid issued: number, number
  format, dates in `fakturoid.timezone`, Fakturoid's totals, the order and every payment as links. Its PDF is
  fetched right after issuing, before any payment is posted, and kept as the legal original; for a Slovak account
  and a company buyer it is kept as a visual copy, since Peppol may make the UBL the original. The PDF is
  read before the document is recorded (recording wakes the order's parked payments), and the document, the PDF or
  else the job `fakturoid.pdf`, and the order's reference are committed together. When the first download fails or
  Fakturoid is still rendering, the job asks again later. Meanwhile payments of the invoice wait
  (`AWAITING_PDF`), so the PDF kept is the invoice as issued; the job wakes them when it stores the PDF. Payments
  cannot wait for ever: if the job gives up, it raises the review `PDF_NOT_READY` (it stays open) and the payments
  are posted without the PDF. A redelivery that finds the document without a file and no such review queues the
  job again.
- A refused order (deleted, cancelled per `orders.cancelled_statuses`, unknown, another environment) fails its
  delivery with a remedy. When Fakturoid's total differs from the order's (its VAT rounding), the delivery's receipt
  shows `drift_minor`; the issued invoice is never changed.

## Proformas

A proforma (Fakturoid's payment request, `document_type=proforma`) asks the buyer to pay by bank transfer before
the shop delivers. One is issued per order and connection, never next to an invoice of the order: an order with an
invoice, or one being issued, gets no proforma (`ORDER_INVOICED`), and an order with a proforma that may exist gets
no invoice (review `PROFORMA_OPEN`); both checks run again under the order's lock right before the create.

- **Trigger** (`proforma.trigger`): `manual` (default) issues it by hand only:
  `php artisan fakturoid:proforma <order> --reason="…"` (the MCP tool and the manager button follow in a later
  release and use the same `Proforma\ProformaActions`). `on_order` also issues it when an order is created, or
  updated, with a payment method `proforma.methods` names: a list of the shop's method codes, or a map of codes to
  `bank_transfer`; with no list, any method of kind `bank_transfer`. It needs aFina 0.1.7 or later with the payment
  method on orders (K45); without it the trigger stays manual and the connection check reports
  `payment_method_unknown`. An order already paid by another provider, or whose payments cannot all be read, gets no
  automatic proforma; under `invoice.trigger=on_status` it is left to the invoice. `off` refuses even a manual one (`PROFORMA_DISABLED`).
- **Advance scenario** (`advance.scenario`), which the shop's accountant confirms: `final_on_payment` (Fakturoid
  issues the paid final invoice once the proforma is paid, `proforma_followup_document=final_invoice_paid`),
  `tax_document` (a tax document per received payment, then the final settlement invoice) or `manual` (`none`: you
  issue the documents). Empty follows the VAT status: a non-VAT payer gets `final_on_payment`, a VAT payer with a
  Czech account `tax_document`. A VAT payer with an account in another country (Slovakia) has none until the
  setting is filled in: proformas are refused with `ADVANCE_SCENARIO_UNSET`, and where they are issued
  automatically the check reports `advance_scenario_unset`. An unknown value is `ADVANCE_SCENARIO_INVALID`. The scenario, where it came from, the
  connection's config revision and a hash of the settings it depends on are kept with the proforma, so a later change
  never changes one already issued; a proforma whose send is in doubt is recovered with the terms it was sent with.
  `proforma.deposit_from_schedule` with a deposit in the order's payment schedule is refused
  (`PROFORMA_DEPOSIT_UNSUPPORTED`) rather than issued for the whole amount.
- **Variable symbol** (`proforma.variable_symbol`): `fakturoid` (default) lets Fakturoid derive it from the number.
  `order` sends the order's reference when it is all digits, else its local id when that is, without leading zeros
  and at most 10 digits; anything else falls back to Fakturoid's. Before the create the symbol is searched in
  Fakturoid and among the package's own proformas being issued: one used by another document that is neither paid
  nor cancelled is the review `VS_COLLISION`, and no proforma is issued; the symbol is never replaced silently.
  Fakturoid documents no exact filter by variable symbol, and whether its full-text search (`invoices/search.json`)
  covers the symbol is not documented. So `order` fails closed: a proforma that would carry the order's symbol is
  refused with `VS_CHECK_UNAVAILABLE` (nothing is sent; the connection check shows `vs_check_unavailable`) until
  `proforma.vs_search_verified` is `true`. Set it only once a search on the account has found a document by its
  symbol. **Known risk:** if the search does not index the symbol after all, a document created outside the package
  with the same symbol is not found; the package's own proformas are still checked locally.
  If Fakturoid answers another symbol than the one sent, the proforma stands with the review `VS_MISMATCH`. The
  symbol Fakturoid issued is kept with the order's reference and as the K44 identifier `payment_reference`; a later
  change in Fakturoid is the review `DOCUMENT_CHANGED_AFTER_ISSUE`.
- **Payload**: as an invoice's, without a date of taxable supply, `due` from `proforma.due_days`,
  `payment_method=bank` and the number format mapped under `proforma`.
- **Safe to retry.** The create intent (table `fakturoid_issue_intents`) keeps the `custom_id` of the first attempt
  (`evo:<site>:<source>:order:<id>:proforma`); the route is pinned before the create (`ROUTE_PIN_CONFLICT` for a pin
  held by another connection); a lost answer is looked up by that `custom_id` once the send window has passed and
  adopted when exactly one proforma carries it. A proforma that may exist always comes first: nothing about the order
  as it is now (routing, the trigger, the payment method, a payment or an invoice, the scenario, a failed build, or a
  cancelled or deleted order, a changed route or `orders.commerce_source`) stops its lookup, by hand or from an
  order event or a capture. An order the shop no longer knows, or now names under another source, is looked up from
  what the intent stored and held (`order_source_changed`), never issued again; every entry point finds it by the
  same rule (the intent of the order's source, else the only one of its id), and intents under several other
  sources or connections are the review `PROFORMA_AMBIGUOUS`. Any
  difference makes the attempt a lookup only: the proforma is adopted, never sent again. Proven absent after the send
  window, the order is treated as new, every check of a new order (the trigger, the payment method, a payment)
  included.
- **Hold gate.** Every way to a recorded proforma (created, adopted, recovered, issued before its reference, already
  referenced) and every payment on it goes through one gate. It compares the order with what the intent stored before
  the send: the order rebuilt with the stored date, symbol and scenario (SHA-256 fingerprint of the payload, total,
  currency, symbol), a fingerprint of the buyer, the payment method, the total Fakturoid answered, a build that fails
  (`unbuildable` with its code), and the order's state (cancelled, deleted, unknown, paid elsewhere, a check that
  fails). A difference is kept on the intent with the review `PROFORMA_ORDER_CHANGED` (field names and codes only):
  the proforma is still recorded as issued, but no payment is posted on it until the review is closed. A review
  closed on that difference accepts it; a later, different one raises a new review, and a hold whose review is open
  stays even when the order goes back to an accepted state. The gate writes nothing to Fakturoid and looks no contact
  up; an error that may pass (rate limit, outage) is retried, never taken for a difference. A settings change that
  alters the rebuilt payload (such as `proforma.due_days`) holds open proformas too.
- **Payload hook.** A listener of the payload event cannot change the follow-up document of a proforma (the resolved
  one is sent), its variable symbol, `custom_id`, `subject_id`, `document_type`, or the payment method of a proforma
  or an invoice (`PAYLOAD_HOOK_INVALID`).
- **Legal record.** The proforma is recorded in aFina's legal documents as an `advance_invoice` in its own series
  (`proforma:<number format>`), without a date of supply, as Fakturoid issued it, with its PDF in the role stored for
  the buyer it was issued to (never the order's buyer later), and is watched for its payment by webhooks and polling
  from the moment it exists.
- **Payments on the proforma.** A capture of an order with a proforma (card payment after the payment request) is
  posted as a payment on the proforma with the scenario's `proforma_followup_document`, under the rules of invoice
  payments (one payment per capture, net of refunds made before it is posted, recovery of a lost answer); partial
  captures are partial payments, and no invoice is issued for them. A held proforma parks the payment on its review
  (`AWAITING_REVIEW`; closing the review wakes it), and a proforma whose legal document is gone parks it with the
  review `LEGAL_DOCUMENT_MISSING`. A proforma proven absent leaves the capture to the invoice.
- **Follow-up documents.** When the proforma's sync sees what Fakturoid issued after a payment, the job
  `fakturoid.followup` records it in aFina's legal documents as Fakturoid issued it: the paid final invoice
  (`final_invoice_paid`, `related_id` = the proforma) as an `invoice`, which becomes the order's invoice so no second
  one is issued, and the tax document of a payment (`tax_document`) as a `tax_invoice`. Each is then watched by the
  poller as the proforma is, so the daily reconcile finds one changed or deleted in Fakturoid without a webhook
  (`DOCUMENT_CHANGED_AFTER_ISSUE`); one recorded in K44 but not yet watched (the job stopped in between) is watched
  on the proforma's next sync. A capture after the order's invoice exists (the paid final invoice, or the settlement
  below) is the invoice's, never the proforma's.

## Bank transfers and advances

- **Bank payments.** A payment met on the order's proforma that is not the package's own (a bank transfer Fakturoid
  paired, or one entered by hand) is recorded in aFina Finance as the internal payment source `fakturoid`
  (reference `fakturoid:<account>:payment:<payment id>`, method `bank_transfer`, at noon of its `paid_on` in
  `fakturoid.timezone`), `deposit` until the order is paid and `final` then; partial payments add up exactly. Only
  after a fresh read of the proforma (a webhook, or the poller queuing one) and only for a payment that cannot be
  the package's own payment still in flight. In the same transaction it is referenced, kept in
  `fakturoid_advances` and deliveries waiting on the order are woken.
- **Never guessed.** Each doubt holds the payment under a review instead: an unclear proforma or order, another
  currency, a cancelled or deleted order, a held proforma, `FINANCE_MISSING` (Finance not installed), payments of
  the order that cannot all be read, `PAYMENT_NOT_CAPTURED` (with the reason) and `POSSIBLE_DUPLICATE_PAYMENT` when
  the payment would take the order above its total (for example a card payment and a bank transfer for the same
  order). Resolving the duplicate review records the payment; dismissing any of these reviews means it is never
  recorded (settle the money by hand). Other holds pass once their cause is gone. A recorded payment that changes
  or is removed in Fakturoid is `PAYMENT_CHANGED` or `PAYMENT_REMOVED`, once; Finance is never changed or reversed
  from here. A removed payment that comes back is recorded again and its `PAYMENT_REMOVED` closed; back with other
  values, it is `PAYMENT_CHANGED`. A recorded bank payment is never taken for a card payment of the same amount and day.
- **Tax documents.** Under the scenario `tax_document`, each payment on the proforma gets its tax document, a
  partial one too (job `fakturoid.taxdoc`, `create_tax_document.json`); one Fakturoid issued itself is taken as it
  is. Each is recorded in aFina's legal documents as a `tax_invoice`. `fakturoid_advances` keeps per payment its
  tax document, the deadline by the account's country (CZ `paid_on` + 15 days, LB-CZ-VAT-28-8; SK, by the
  day of receipt, the later of `paid_on` + 15 days and the month end before 2027 (LB-SK-VAT-73-1B), `paid_on` + 15
  days from 2027-01-01 (LB-SK-VAT-85O-6) and `paid_on` + 10 days from 2030-07-01 (LB-SK-VAT-73-2030); none
  elsewhere; `advance.document_deadlines` overrides
  it per country, see [docs/legal-basis.md](docs/legal-basis.md)) and a status (`awaiting_document`, `documented`, `not_required` for a non-VAT payer, `overdue`).
- **Deadlines.** `fakturoid:advances` runs every hour: `ADVANCE_DOCUMENT_DUE` `advance.alert_days` before the
  deadline and `ADVANCE_DOCUMENT_OVERDUE` after it, each once; either closes by itself once the tax document is
  recorded, one Fakturoid issued itself included. By default only for a business buyer (an IČO, DIČ or
  VAT id, or marked a company), as the duty covers supplies to businesses (LB-CZ-VAT-28-1D, LB-SK-VAT-72);
  `advance.deadline_alerts = all` alerts for every buyer. A consumer's tax document is still issued. The same pass
  retries tax documents and held payments.
- **Nothing after the deadline** (LB-CZ-VAT-28-8, LB-SK-VAT-73-1B). Where alerts apply, a tax document is never
  issued or back-dated automatically once its deadline has passed: the job checks the deadline when it starts and again under the proforma's lock right
  before the POST, so a job queued in time that runs late sends nothing. The row is `overdue` with
  `ADVANCE_DOCUMENT_OVERDUE`, which names the operator's action: `fakturoid:advances --issue-late=<payment id>
  --reason="…"` (`--connection=<id>` when the payment id is known in several) issues it once and closes the review.
  Rows without a deadline (other countries, or a consumer while alerts are for businesses) are not affected.
- **Final invoice.** The `tax_document` proforma is settled by a `final_invoice` with all its `tax_document_ids`,
  recorded as the order's invoice: on supply (`advance.final_trigger=on_status`, the order reaching
  `invoice.supply_statuses`, dated by that day), by hand (`fakturoid:final-invoice <order> --reason=…
  --supplied-on=YYYY-MM-DD`, the date is required) or `on_full_payment` (dated by the last payment). It waits
  (`AWAITING_ADVANCE_DOCUMENTS`) while a payment is not recorded or has no tax document, adopts a final invoice that
  already settles the tax documents, and raises `FINAL_INVOICE_ADVANCES_MISMATCH` when Fakturoid deducts other
  ones, a final invoice found after a lost answer included. It also waits (`AWAITING_REVIEW`) while a payment's
  amount, currency or day in Fakturoid differs from what the shop captured (raising `PAYMENT_CHANGED`), or while a
  `PAYMENT_CHANGED` or `PAYMENT_REMOVED` of the proforma is open. The way out is to correct the payment in Fakturoid
  so that it matches the capture again and close the review; closing the review alone parks the final invoice
  again, and a final invoice issued by hand is not adopted while the payments differ. Under `on_full_payment` the
  job parks on the reviews however long they stay open, and `fakturoid:advances` queues it again within the hour
  after the last one closes. The comparison of `paid_advances` is recorded on the final invoice's intent only once it
  ran: if it fails after the invoice is recorded, the next attempt runs it from a fresh read.

## Refunds and cancellations

- **Refunds.** Each refunded order of a `PaymentRefunded` (consumer `refunds.v1`) is found by its invoice reference,
  and the invoice is read afresh. A VAT payer's invoice gets one Fakturoid correction (LB-CZ-VAT-42): one line
  `refunds.line_name` at the invoice's single VAT rate, or the refunded order lines when the refund names them and
  `refunds.mode = lines`; dated by the refund's day (LB-CZ-VAT-42-3), with `refunds.reason` as its stated reason
  (LB-CZ-VAT-45-1). It is recorded in aFina's legal documents as a `credit_note` that `corrects` the invoice and
  links the refund, and paid back on the refund's day when the invoice was paid in full. An invoice takes one
  correction: a second refund is `CORRECTION_EXISTS`, to correct by hand. A full refund of an invoice at several
  rates takes back its lines. The refund payment waits while the correction's total is under review, and a payment
  in doubt retries the delivery. A non-payer's invoice is cancelled when refunded in full; a partial refund is
  corrected for its amount where Fakturoid takes a non-payer's correction, else `PARTIAL_REFUND_NON_VAT`
  (LB-CZ-VAT-NON-PAYER). A Slovak correction is dated by its issue and keeps the original supply date
  (LB-SK-VAT-74-3C). Each refunded order of one refund is handled on its own: one that waits or fails holds back none
  of the others. Such an order is keyed `<fact>/<order source>/<order id>` (both url-encoded) and kept apart from
  single-order refs (`fakturoid_refunds.split`, its own correction key and custom id `…:correction-allocation:…`), so
  no fact id can spell it; one handled by 0.1.11 to 0.1.13 under `<fact>:<source>:<order id>` is met again under
  that row when it holds the same order, refund id and amount (a refund id over 64 characters is kept as its SHA-256,
  so ids sharing a prefix never match; an old row that kept one cut short no longer does). **Known limit:** a row of another refund under either
  ref (a single-order fact whose id spells `<fact>:<source>:<order id>`) is the review `POSSIBLE_DUPLICATE_REFUND`,
  and nothing is corrected; compare both refunds and correct the missing one by hand. A single-order refund met that
  way has no row of its own, so no correction deadline is watched for it.
- **Deadlines.** `fakturoid_refunds` keeps each refund with the deadline of its correction: CZ 15 days from the refund
  (LB-CZ-VAT-42), SK 15 days from the end of its month (LB-SK-VAT-73-1E; 10 days from 2030-07-01). The hourly
  `fakturoid:advances` raises `REFUND_CORRECTION_DUE` (`advance.alert_days` before) and `REFUND_CORRECTION_OVERDUE`
  for a refund still parked or under review, by default for business buyers only (`advance.deadline_alerts`); they
  close by themselves once it is corrected or its review is closed. Each refund under review has its own item (subject
  `fakturoid_refund:<id>`), so two refunds of one order are closed apart. A refund under review from before that link
  which could not be linked unambiguously is listed by `fakturoid:advances --unlinked-refunds` and resolved by hand
  with `--resolve-refund=<id> --reason="…"` (its alert names the action); the row keeps the reason, who and when
  (`resolution_reason`, `resolved_by`, `resolved_at`). A refund whose own item a person closes is resolved with that
  person, time and reason copied from the item. Either way only the first close counts: a second one is refused with
  who resolved it, and the first reason stays. **Known limit:** the backfill links a legacy refund only to the one item
  of its order and code raised since the row's second, raised after it, that no other refund of the order made by then
  (in the item's own second too) could claim. A legacy refund with an item in its own second stays unlinked and is
  resolved by hand: legacy items name the order, not the refund, and no field tells which refund raised one (an
  amount may repeat), so it is not guessed. `--unlinked-refunds` lists the order's items of the code raised since the
  row's second to help the person decide. Migration `2026_12_10_200001` removes the links the first version of the
  backfill made where they were not that unambiguous; a refund such a link already resolved stays resolved and is
  worth checking by hand. A correction whose total is under review
  (`CORRECTION_TOTAL_MISMATCH`) is issued, so it counts as corrected for its deadline; only its payment back waits.
- **Never guessed.** Several VAT rates and no named lines (`REFUND_MIXED_RATES`), a named line the invoice does not
  have (`REFUND_LINE_UNKNOWN`) or cannot tell from same-name lines at other rates (`REFUND_LINE_AMBIGUOUS`), money on a proforma or a final invoice (`REFUND_ON_ADVANCE`), an invoice issued
  after the refund (`REFUND_BEFORE_INVOICE`), a refund larger than the invoice (`REFUND_EXCEEDS_INVOICE`) and a
  correction total that differs (`CORRECTION_TOTAL_MISMATCH`) are reviews. A refund of an order still to be invoiced waits for the invoice; one of a cancelled order without an
  invoice is skipped.
- **Cancelled orders.** An order reaching `orders.cancelled_statuses` cancels its unpaid proforma, corrects in full
  the unpaid invoice of a VAT payer (`invoice.cancel_mode = correction`, the reason `orders.cancel_reason`; `review`
  raises `CANCEL_NEEDS_DECISION`) and cancels a non-payer's. A paid document is left to its refund, one with
  payments is `CANCEL_WITH_PAYMENTS`, Fakturoid's refusal is `CANCEL_REFUSED`. A proforma hold
  (`PROFORMA_ORDER_CHANGED`) closes when the package cancels the proforma. Documents are never deleted
  (LB-CZ-ACC-NO-DELETE).
- **Bank transfers sent back.** aFina cannot refund a Fakturoid bank payment yet (KR-17). `fakturoid:refund <order>
  --amount=121.00 --refunded-on=YYYY-MM-DD --reason="…"` corrects or cancels the invoice the same way (the reason is
  kept and stated on the correction) and then
  raises `REFUND_NOT_IN_SHOP`: record the refund in the shop by hand. Under the `tax_document` scenario the money
  sits on advance documents, so the command ends in `REFUND_ON_ADVANCE` for a person.
- **Repeats and `--ref`.** The same order, amount and day run again is a repeat and records nothing new. Two
  refunds of the same amount on the same day are told apart by `--ref=…` (the bank transfer's number, at most 64
  characters): another ref is another refund, with its own row in `fakturoid_refunds` and its own correction
  deadline. An invoice takes one correction, so a second refund of a corrected invoice ends in `CORRECTION_EXISTS`
  for a person. A refund under review stays watched for its deadline until a person closes its review item.

## Inbound: webhooks and polling

What changes in Fakturoid after issuing (a payment marked by hand, a send, a cancellation, an edit) comes back in
two ways that end in the same job, `fakturoid.inbound` (one per document, deduplicated `doc:<invoice id>`). The job
reads the document again and decides from that alone, so a repeat, an overlap or events in any order change
nothing twice. Documents the package did not issue are acknowledged and ignored.

- **Polling** works on every plan and needs nothing but aFina's scheduler (`schedule:run` in the site's cron):
  `fakturoid:poll` runs every minute and queues `fakturoid.poll` for each connection that is due. A poll reads
  `events/paid.json` (a pass of more than 5 pages goes on from its page on the next run), and the invoice index
  (`updated_since`, 2 minutes of overlap, at most 5 pages a run) only when events do not name their invoice,
  proformas of the package are open, or the daily reconcile is due. The first polls of a connection also look for
  documents the package issued before polling began (the index of open, sent and overdue documents), so the daily
  reconcile covers those too. A snapshot older than the one already applied is ignored. The
  pace is a share of the quota (`poll.budget_share`, never below `poll.min_minutes`) while proformas wait and no
  webhook is installed; otherwise once a day, when the reconcile also reads up to 20 open documents again, and 5 settled ones, to find a document deleted there. After
  a failed run it waits 15 minutes. `fakturoid:poll <connection> --now` polls at once. A connection the hosted
  service polls is left alone, and a disabled package polls nothing and accepts no webhook.
- **Webhooks** (paid plans) are faster: `php artisan fakturoid:webhooks:install <connection> [--url=https://shop.example]`
  creates the webhook on aFina's route `afina/webhooks/<public id>` with a random token in the connection's
  secrets (never printed) and the invoice events. The site URL comes from the CMS unless `--url` is given; a live
  connection needs https. With the authorization code flow, Fakturoid must approve webhooks for your OAuth app
  first: until then the command says so and polling carries on. `fakturoid:webhooks:rotate <connection>` replaces
  the token; the old one is accepted until Fakturoid takes the new one. aFina already tells aCloudflare to leave
  the route alone (`aCloudflare.CollectBypass`). A refused token answers 401 and fires
  `aFinaFakturoid.WebhookRejected` (`route`, `provider`, `connection_public_id`, `reason`, `ip`, `at`). Use aFina's
  `webhooks.handoff=queued` so the answer stays within Fakturoid's 30 seconds.
- **What is synced.** A send in Fakturoid sets the K44 delivery status `sent`, a cancellation the lifecycle
  `cancelled`, each at Fakturoid's own time. An issued invoice whose number, totals, dates or number format change
  in Fakturoid, one that is deleted there, or a cancellation undone there is the review
  `DOCUMENT_CHANGED_AFTER_ISSUE`; K44 keeps the invoice as issued. Paid, overdue and uncollectible are kept in
  `fakturoid_documents` (K44 has no value for them yet).
- **Payments seen in Fakturoid** are sorted (bank payments on proformas are then recorded, see *Bank transfers and advances*): the package's own
  (bound to its payment intent, or the only payment of the amount and date created while a sent intent's write
  could land, which then binds it once that window has passed; such a payment is not posted again), others' (also
  any made before our payment was sent), and ones that cannot be told apart (`IN_DOUBT_AMBIGUOUS`, nothing bound).
  An own payment removed or changed there is `PAYMENT_REMOVED` or `PAYMENT_CHANGED`; payments beyond the invoice's
  total are `POSSIBLE_DUPLICATE_PAYMENT`, again whenever the overpaid sum changes. Each review is raised once per
  change, not on every poll.
