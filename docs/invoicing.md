# Tax, invoices, proformas and advances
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
  is no VAT payer gets neither. An identified person gets reverse charge for buyers in other countries, not OSS:
  Fakturoid allows it to "jen plátci DPH a osoby identifikované k dani" (its help, *Přenesená DPH*, read 2026-12-27).
  Such an invoice has no `vat_rate`; an order in which the shop added VAT is the review `TOTAL_MISMATCH`.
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

In a shop with several invoicing packages this page is about the orders aFina gives to Fakturoid; see
[Next to other invoicing services](routing-and-mappings.md#next-to-other-invoicing-services).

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

## Emails through aFina

With aFina 0.1.91 or later, aFina decides which emails about documents and payments buyers get, and who sends them: aFina through
the site's mail, or Fakturoid. Set it in aFina, tab E-mail; everything is off by default. The settings `invoice.email`,
`proforma.email`, `refunds.email` and `payments.thank_you_email` have no effect any more. While one is still on, the connection
check says so with `old_email_settings` and the connection stays active.

- **What is told.** Every new invoice, final invoice, proforma and correction, five minutes after it is recorded; also one found
  again after a lost answer, when the package has its own request for it on record, and the invoice Fakturoid issues for a paid
  proforma. aFina is told when a document was made by a person or belongs to the shop's history, and mails neither. A tax
  document for a received payment is not e-mailed. An invoice waits up to an hour for its payment under `invoice.trigger` `on_payment`.
- **A paid proforma** is not asked for again (an aFina that drops the e-mail of a paid proforma). When a webhook, a poll or the package's own payment shows
  that a proforma may be paid, a `fakturoid.email` job asks Fakturoid and tells aFina, which drops the e-mail that still waits.
  A part payment drops nothing. Where Fakturoid sends, it asks once more right before the request; the list shows such an e-mail
  and one about a cancelled document as not sent. With an older aFina the list shows them as failed, with the codes below.
- **When Fakturoid sends.** Only when aFina hands an e-mail over, once. aFina does so with its command `afina:buyer-mails:send`, which
  the CMS scheduler runs every minute and which needs the shop's order source; without it the e-mail is given up after 3 days. The recipient is the address of the order, so buyers who
  share one contact work too. Subject and text are those of the Fakturoid account. The contact's address for copies, if it has one,
  gets a copy. On the contact all private buyers share leave it empty: while it is set, nothing is e-mailed for them.
- **A lost answer is not repeated.** The job `fakturoid.email_proof` looks once whether `sent_at` proves the e-mail. If not, aFina's
  Reviews ask a person. "Send again" in aFina works.
- **Thanks for a payment.** Asked right before the payment is written. Fakturoid thanks only when aFina chose Fakturoid for it and
  no invoice is e-mailed for the order. The payment never waits for it. When Fakturoid could not take the payment at first, the
  thanks may be left out, and it cannot be sent again without a new payment (`EMAIL_THANKS_WITH_PAYMENT_ONLY`). It goes to the
  invoice's contact, so buyers who share one contact get none from Fakturoid (`EMAIL_SHARED_CONTACT`); let aFina send the thanks then.

Codes in aFina's list of e-mails: `EMAIL_PLAN_REQUIRED`, `EMAIL_DELIVERY_DISABLED` and `EMAIL_REFUSED` are final, as in the table below;
`EMAIL_QUOTA_EXHAUSTED` is tried again for 3 days. In addition:

| Code | Why |
|---|---|
| `EMAIL_NO_CONNECTION` | The connection of the document is gone |
| `EMAIL_SHARED_CONTACT_COPY` | The contact all private buyers share (`subjects.catch_all_subject_id`) has an address for copies, which would get every buyer's document. Remove it in Fakturoid, then have the e-mail sent again |
| `EMAIL_DOCUMENT_CANCELLED`, `EMAIL_PROFORMA_PAID` | The document is cancelled in Fakturoid, or nothing is left to pay. With a newer aFina the second is the reason `paid_already` |
| `EMAIL_ADVANCES_IN_REVIEW` | The review `FINAL_INVOICE_ADVANCES_MISMATCH` is open; tried again |
| `EMAIL_PACKAGE_DISABLED`, `EMAIL_NOT_SENT` | The package is off, or the e-mail could not be prepared; tried again |
| `EMAIL_NO_ANSWER`, `EMAIL_PAYMENT_NO_ANSWER` | The answer was lost |
| `EMAIL_PAYMENT_NOT_WRITTEN` | The payment that was to carry the thanks was not written |

**Update.** Stop the workers while you update aFina or this package. An email queued before is then decided by aFina, except one
that was already sent or may have been: that one is only looked up. Everything is off in the E-mail tab until you set it.

## Emailing documents before aFina 0.1.91

By default the package emails nothing: the shop sends its own messages, or a person sends the document from Fakturoid.
Three settings, each per connection and off by default, let Fakturoid email a document as soon as it is issued:
`invoice.email` (invoices and final invoices), `proforma.email` and `refunds.email` (every correction, also a cancelled
order's). A tax document for a received payment is not emailed. Emails need a paid Fakturoid plan; the subject and text
are the ones set in the Fakturoid account, and the recipient is the email address of the document's contact there.

- **Only new documents.** The setting is read when the document is created. Not emailed: a document issued before the
  setting was on, one found in Fakturoid instead of created (after a lost answer too), one Fakturoid issues itself (the
  final document of a paid proforma), and the shop's history, which is an event marked `backfill` or one that happened
  more than 7 days before it is handled (for the final invoice of `advance.final_trigger` `on_full_payment`: a last payment
  more than 7 days old). A site with its own minimisation policy for the package's consumers must allow
  `/backfill`, or the package cannot see that mark.
- **Once.** The job `fakturoid.email` starts five minutes after the document is recorded. With `invoice.trigger`
  `on_payment` it waits up to an hour for the invoice to be paid in Fakturoid, so the buyer is not asked for money
  already paid; after that the invoice is emailed as it is. A final invoice waits while the review
  `FINAL_INVOICE_ADVANCES_MISMATCH` about it is open. It reads the document first and skips a cancelled one, one
  with `sent_at` set (somebody emailed it) and a paid proforma. Switching the setting off stops emails still waiting.
- **A lost answer is not repeated.** When Fakturoid's answer to the email does not arrive, the document is read again: with
  `sent_at` set the email counts as sent, otherwise the review `EMAIL_UNCONFIRMED` asks a person to look in
  Fakturoid. Closing the review sends nothing.
- **Refusals are final.** The job ends with one of these codes and a remedy, and the document has to be sent by hand:

| Code | Why |
|---|---|
| `EMAIL_PLAN_REQUIRED` | The plan sends no emails. The connection stays active; its check says so with `no_messages` |
| `EMAIL_DELIVERY_DISABLED` | Fakturoid disabled emails for the account |
| `EMAIL_NO_ADDRESS` | The contact has no email address |
| `EMAIL_SHARED_CONTACT` | The document is issued to `subjects.catch_all_subject_id`, whose address is not the buyer's |
| `EMAIL_QUOTA_EXHAUSTED` | The account's daily email quota was used up on every try. The job tries again shortly after midnight, for at most 3 days after the issue |
| `EMAIL_TOO_LATE` | The connection or Fakturoid was not usable for 3 days after the issue |
| `EMAIL_REFUSED` | Any other refusal, with its HTTP status |

Neither the invoice nor its payment waits for the email or fails with it. The buyer's address is not written to jobs,
operations, reviews or logs. `payments.thank_you_email` is a separate email of Fakturoid: with both on, a buyer gets both.
Each email costs up to three requests of the monthly quota, and one more for each time the job waits for the payment.

## The buyer's link

Fakturoid gives every document a public page the buyer opens without a login (`public_html_url`). With an aFina that keeps
such links (`DocumentRegistry::setBuyerLink()`), the package hands it over when it records an invoice, proforma, tax
document or correction, and again when a poll or webhook reads another address. An answer without the field changes
nothing, and a link aFina refuses never fails or repeats the issue. Documents recorded before the update get it at their
next read; old ones are not backfilled. Shop templates show it with aFina's
[Blade example](https://github.com/elcreator/aFina/blob/main/docs/scommerce-adapter.md#your-invoice-on-the-order-page-and-in-e-mails).
Whoever has the address can read the document, so the package does not put it into its logs, job data or operation
results.

## Proformas

A proforma (Fakturoid's payment request, `document_type=proforma`) asks the buyer to pay by bank transfer before
the shop delivers. One is issued per order and connection, never next to an invoice of the order: an order with an
invoice, or one being issued, gets no proforma (`ORDER_INVOICED`), and an order with a proforma that may exist gets
no invoice (review `PROFORMA_OPEN`); both checks run again under the order's lock right before the create.

- **Trigger** (`proforma.trigger`): `manual` (default) issues it by hand only:
  `php artisan fakturoid:proforma <order> --reason="…"` or the MCP tool `fakturoid.proforma.issue` (the manager button follows in a later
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
  Because any close accepts the difference, the review offers one aFina review action and no Resolve or Dismiss:
  **Accept the change** (`accept_change`, or `fakturoid:reviews --decide=<id> --action=accept_change`), with a
  warning that payments are posted on this proforma for the changed order. There is no "reject": to not accept the
  change, cancel the order; the package cancels an unpaid proforma and closes the review.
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
  (reference `fakturoid:<account>:payment:<payment id>`, method `bank_transfer`, on the day of its `paid_on`),
  `deposit` until the order is paid and `final` then; partial payments add up exactly. Only
  after a fresh read of the proforma (a webhook, or the poller queuing one) and only for a payment that cannot be
  the package's own payment still in flight. In the same transaction it is referenced, kept in
  `fakturoid_advances` and deliveries waiting on the order are woken.
- **The day of a payment.** Fakturoid keeps a day, no time. With aFina 0.1.87 and later the package reports that day
  itself, and days follow the website's time zone (the EVO setting `site_timezone`): Finance records the payment on that
  day at the website. A payment whose day has not begun at the website waits without a review (held, `day_ahead`) until
  the hourly `fakturoid:advances`, as Finance takes no time ahead. One dated later than today both at the website and in
  `fakturoid.timezone` is held for a person (`date_invalid`). An aFina that takes the zone of a movement is told the day as
  one of `fakturoid.timezone`: the payment also waits until the day has begun there, and Finance records it on that day in
  that zone ([The zone of Fakturoid's days](connection.md#the-zone-of-fakturoids-days)). An older aFina compares UTC days: there the payment is
  dated noon of its day in `fakturoid.timezone`, or the start of the same UTC day while noon is still ahead, and waits
  until that UTC day has begun. Either way the day told never depends on when the payment is read.
- **A changed day is asked about once.** With aFina 0.1.86 and later (and its migrations run), a day changed in Fakturoid
  after the payment was recorded is reported to the ledger, also a day ahead, and opens aFina's review
  `EXTERNAL_MONEY_CASH_REDATED` once; set back to the recorded day, the review closes by itself. The package raises no
  `PAYMENT_CHANGED` for the day alone, and closes one still open about the day only at the next read of the proforma,
  once aFina has been told the day. Another amount, with or without another day, is `PAYMENT_CHANGED` as before. So is
  the day when aFina was not told: an older aFina, a payment the ledger does not have, or a report it refused. A payment
  whose day never changed is reported without a day, so one recorded with another time is not taken for a change, also
  after an update.
- **Never guessed.** Each doubt holds the payment under a review instead: an unclear proforma or order, another
  currency, a cancelled or deleted order, a held proforma, `FINANCE_MISSING` (Finance not installed), payments of
  the order that cannot all be read, `PAYMENT_NOT_CAPTURED` (with the reason) and `POSSIBLE_DUPLICATE_PAYMENT` when
  the payment would take the order above its total (for example a card payment and a bank transfer for the same
  order). Resolving the duplicate review records the payment; dismissing any of these reviews means it is never
  recorded (settle the money by hand). The duplicate review of a held payment offers these two as aFina review
  actions instead of Resolve and Dismiss: **Real payment** (`real_payment`, with a warning that it is recorded in
  Finance as a payment of the order on the next sync) and **Duplicate** (`duplicate`: never recorded); in the console
  `fakturoid:reviews --decide=<id> --action=real_payment|duplicate`. `POSSIBLE_DUPLICATE_PAYMENT` raised elsewhere
  (payments read back on a document, a ref another payment may hold, a proforma paid above its total) keeps
  Resolve and Dismiss, which those sources do not tell apart. Other holds pass once their cause is gone. A recorded payment that changes
  or is removed in Fakturoid is `PAYMENT_CHANGED` or `PAYMENT_REMOVED`, once; Finance is never changed or reversed
  from here. A removed payment that comes back is recorded again and its `PAYMENT_REMOVED` closed; back with other
  values, it is `PAYMENT_CHANGED`. A recorded bank payment is never taken for a card payment of the same amount and day.
- **External money ledger (aFina 0.1.82 and later).** With an aFina that has the external money ledger and Finance
  installed, a bank payment that passes the holds above is not captured by the package: it is reported to the ledger
  (source `fakturoid`, organization = the Fakturoid account, remote id = the payment id), which adopts it once for the
  order the proforma belongs to. A part of what the order still owes is adopted by itself (advances come in parts);
  money above what the order owes, or a payment that may be one already recorded, waits in aFina's Reviews as
  "Money recorded in an accounting service" (`EXTERNAL_MONEY_EXCESS` and the other `EXTERNAL_MONEY_*` codes) with the
  decisions **Count it for the order** and **Does not count**. That review takes the place of
  `POSSIBLE_DUPLICATE_PAYMENT` for bank payments; one such review still open from before is closed when the ledger takes
  the payment over. An adopted payment is recorded in Finance as `fakturoid` with method `bank_transfer`, as before,
  and is never exported back to Fakturoid; one the ledger links to a payment already recorded in the shop adds no money. The decision is taken over by the next read of the
  proforma. aFina 0.1.86 and later tells the package at once (event `afina.ExternalMoneyDecided.fakturoid`): it queues
  that read, which records the decision, queues the tax document and wakes the parked deliveries. The event only names
  the payment: the package reads the decision from the ledger, sends no request to Fakturoid in the manager's request,
  and a repeated event changes nothing. A lost event, or an older aFina, leaves it to the hourly check of held payments. A recorded payment whose amount changes, that is removed or comes back is also
  reported to the ledger, as a linked correction, reversal or restore that a person settles in Reviews (a reversal
  Finance refuses is asked again on the next sync and by the hourly check, the row keeping `hold_reason`
  `ledger_withdraw` until then); the package's
  own `PAYMENT_CHANGED` and `PAYMENT_REMOVED` stay, as they hold the final invoice; a change of the day only is asked
  about once, by aFina from 0.1.86 and by `PAYMENT_CHANGED` before. The decision of a person in the ledger's review comes before the package's own holds: a
  payment that waits there and meets one of them (a cancelled order, say) stays held (`hold_reason` `external_money`)
  until it is decided, with no second review from the package (one still open from before is closed); counted there,
  it is `captured` and its Finance payment is named on the row, and declined it is `not_captured` (aFina 0.1.84 and
  later). For such a payment a dismissed review of the package decides nothing, unlike the rule above: one it had
  marked `not_captured` before is `held` again while the ledger's review is open, or `captured` once counted there. The row's `ledger_kind` is the one of the Finance payment the ledger
  counted or linked, also when a person counted it (aFina 0.1.84 and later; before, only for a capture the ledger made
  by itself).
- **Payments recorded before the ledger.** With aFina 0.1.84 and later, a bank payment the package captured into
  Finance itself before the ledger (a row without `ledger_movement`, or a `fakturoid/payment` reference that names its
  Finance payment) is imported into the ledger once, on the next sync of its proforma, as adopted for that Finance
  payment (event `existing`): nothing is captured a second time and Finance still shows one payment. The import carries
  the amount Finance captured; when Fakturoid shows another one by then, that is reported right after it as a
  correction (`EXTERNAL_MONEY_CASH_CHANGED`). From then on its changes and removals are reported and withdrawn as for
  any adopted payment, and the package's `PAYMENT_CHANGED` and `PAYMENT_REMOVED` still hold the final invoice. A
  payment removed in Fakturoid since the last sync is imported first and then withdrawn as reversed. When the ledger
  refuses the import (the Finance payment differs, belongs to another order or is linked to another movement; the
  receipt names the code in `ledger_import_refused`), the payment keeps the path above and the import is tried again on
  the next sync. A payment that was already removed when the import came (`capture_status` `removed`, no
  `ledger_movement`) has no change left to report, so the hourly `fakturoid:advances` imports it from its row, up to
  200 rows at a time and without a request to Fakturoid, and withdraws it as reversed in the same transaction (events
  `existing` and `reversed`, evidence `fakturoid_payment_removed`): both are written or neither, and what the ledger
  refuses is tried again on the next run, and the command names it: the connection, the Fakturoid payment and aFina's
  code (`EXTERNAL_MONEY_EXISTING_*`, or `finance_refused`), at most 20 per run and then how many more. A refusal met by a sync
  (`ledger_import_refused`) is only in the receipt of its job. aFina then asks in its own review (`EXTERNAL_MONEY_CASH_REVERSED`) what
  becomes of the money Finance still holds; the package refunds nothing and raises no second `PAYMENT_REMOVED`. A
  payment whose `PAYMENT_REMOVED` a person has resolved or dismissed is settled: it is neither imported nor asked about
  again. With an aFina from 0.1.82
  to 0.1.83 such payments keep the path above and are never reported to the ledger: it could not tell them from new
  money.
- **Refund by hand of a linked bank payment.** `fakturoid:refund` also takes a Fakturoid bank payment the ledger linked
  to a payment recorded in the shop (a cash-desk receipt, say), found through the row's `capture_ref`, with the same
  limit of what that payment has left to refund.
- A payment aFina adopted from the Fakturoid account (also one linked to a payment recorded in
  the shop) is never posted back to an invoice there: the delivery's receipt says `payment_skipped: from_connection`.
  Until aFina's migrations have made the ledger's tables, payments are captured as before, `POSSIBLE_DUPLICATE_PAYMENT`
  included. With an older aFina
  nothing changes.
- **Payments the shop sends, and the variable symbol.** With an aFina that has `ExternalOrigins` (0.1.82 and later),
  each payment the package posts to a Fakturoid invoice or proforma for a capture with a Finance payment (a card
  payment, a cash-desk receipt) is recorded in aFina's `afina_finance_external_origins`: origin `afina`, local kind
  `payment` and the Finance payment's uuid, organization = the Fakturoid account, remote kind `payment`. The attempt
  is recorded right before the POST (when it cannot be, nothing is sent and the delivery is retried); it becomes
  `confirmed` with Fakturoid's payment id once the payment stands, also when it is the one the package took as its own
  (bound by a webhook or poll first, the one equal payment on an invoice that is already paid, or found after a lost
  answer), and `failed` when nothing was sent (a refusal, Fakturoid not reached, a refund before the send) or the
  read after a lost answer found nothing. When aFina cannot record that end at the time, the payment intent keeps a
  mark (`export_unended_at`) and `fakturoid:poll` ends the export on a later tick, whatever became of the payment (one it
  cannot end yet, or of a removed connection, moves behind the other marks, so it never holds them back); a
  new send of the capture clears the mark first, so a retry never ends the export it opens. A payment whose answer was lost stays `attempt` until that read (and while
  it is `IN_DOUBT_AMBIGUOUS`): meanwhile the ledger holds a bank payment of the same order and amount
  (`EXTERNAL_MONEY_EXPORT_UNCLEAR`) instead of adopting it, and a confirmed one is never adopted back. When one Finance payment becomes several Fakturoid payments (several
  orders or captures), the first is recorded under the uuid and each other one under `<uuid>/intent-<id>`. When the
  first was posted before this update, the next one exported writes the uuid's row too: `confirmed` with the first's
  Fakturoid payment when it stands, `attempt` while its answer is still in doubt (the ledger then holds an equal bank payment for
  a person; the first payment's own delivery ends it when it finds the payment or proves it absent), and `failed` when it
  is known to have sent nothing or was refused (its own retry opens it again). A `failed` row that 0.1.29 or 0.1.30 wrote for a payment in
  doubt becomes an `attempt` when a later capture of the payment is exported. The ledger sees the payment as crossed (a `failed` one only before aFina 0.1.96). Captures without a Finance payment, and payments posted before this update, are not recorded otherwise. A bank payment reported to the
  ledger carries its Fakturoid `variable_symbol` as its reference (when it is 1 to 191 bytes; otherwise none): a
  payment a person recorded in the shop for the same order and amount, whose reference a package tells the ledger, is
  linked by itself when the reference is the same, and waits in Reviews (`EXTERNAL_MONEY_RECORDED`) when it differs.
  Only a payment the package has not sent or tried to send to this account is linked: one posted there is in
  Fakturoid already, and one whose send failed (for example `ALREADY_PAID` because the bank payment of another day
  paid the proforma first) also counts as crossed before aFina 0.1.96, so the bank payment waits in Reviews
  (`EXTERNAL_MONEY_EXCESS`) next to the package's `ALREADY_PAID`. From 0.1.96 on it is linked. Either way the money counts once.
  The symbol is no part of the payment's identity: a symbol changed later changes nothing that was decided. Without
  `ExternalOrigins` or its table, payments are posted as before.
- **Tax documents.** Under the scenario `tax_document`, each payment on the proforma gets its tax document, a
  partial one too (job `fakturoid.taxdoc`, `create_tax_document.json`); one Fakturoid issued itself is taken as it
  is. Each is recorded in aFina's legal documents as a `tax_invoice`. `fakturoid_advances` keeps per payment its
  tax document, the deadline by the account's country (CZ `paid_on` + 15 days, LB-CZ-VAT-28-8; SK, by the
  day of receipt, the later of `paid_on` + 15 days and the month end before 2027 (LB-SK-VAT-73-1B), `paid_on` + 15
  days from 2027-01-01 (LB-SK-VAT-85O-6) and `paid_on` + 10 days from 2030-07-01 (LB-SK-VAT-73-2030); none
  elsewhere; `advance.document_deadlines` overrides
  it per country, see [docs/legal-basis.md](legal-basis.md)) and a status (`awaiting_document`, `documented`, `not_required` for a non-VAT payer, `overdue`).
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
  `PAYMENT_CHANGED` or `PAYMENT_REMOVED` of the proforma is open. When only the day differs and aFina asks about it
  (0.1.86 and later), the final invoice waits for that review instead: once a person settles it there, or the day is set
  back, it is issued. Otherwise the way out is to correct the payment in Fakturoid
  so that it matches the capture again and close the review; closing the review alone parks the final invoice
  again, and a final invoice issued by hand is not adopted while the payments differ. Under `on_full_payment` the
  job parks on the reviews however long they stay open, and `fakturoid:advances` queues it again within the hour
  after the last one closes. While aFina asks about a changed day, the job is queued again by the hourly pass and by
  the read that follows the answer. The comparison of `paid_advances` is recorded on the final invoice's intent only once it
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
  so ids sharing a prefix never match; an old row that kept one cut short no longer does). A row of another refund
  under its old ref is the review `POSSIBLE_DUPLICATE_REFUND` on the refund's own row, and its delivery parks on
  it, and the item offers two decisions as review actions: **Both refunds are real** (`both_real`, in aFina's Reviews
  tab or `fakturoid:reviews --decide=<id> --action=both_real`) marks the row `both_real` and wakes the delivery, which
  corrects the refund under its own key (a repeat finds that correction and sends nothing; an invoice corrected
  meanwhile ends in `CORRECTION_EXISTS`); **Duplicate** (`duplicate`) dismisses it and corrects nothing. A delivery that gave up waiting is redelivered in aFina after the
  decision. **Known limit:** a single-order refund whose ref another refund's row holds (a fact whose id spells
  `<fact>:<source>:<order id>`), and an item raised by an earlier release, have no key of their own or no
  waiting delivery: their review cannot be resolved as both real, so compare both refunds, correct the missing one
  by hand and dismiss it. Such a single-order refund has no row of its own, so no correction deadline is watched for it.
- **Deadlines.** `fakturoid_refunds` keeps each refund with the deadline of its correction: CZ 15 days from the refund
  (LB-CZ-VAT-42), SK 15 days from the end of its month (LB-SK-VAT-73-1E; 10 days from 2030-07-01). The hourly
  `fakturoid:advances` raises `REFUND_CORRECTION_DUE` (`advance.alert_days` before) and `REFUND_CORRECTION_OVERDUE`
  for a refund still parked or under review, by default for business buyers only (`advance.deadline_alerts`); they
  close by themselves once it is corrected or its review is closed. Each refund under review has its own item (subject
  `fakturoid_refund:<id>`), so two refunds of one order are closed apart. A refund under review from before that link
  which could not be linked unambiguously is listed by `fakturoid:advances --unlinked-refunds` and resolved by hand
  with `--resolve-refund=<id> --reason="…"` (its alert names the action); the row keeps the reason, who and when
  (`resolution_reason`, `resolved_by`, `resolved_at` in UTC). A refund whose own item a person closes is resolved with that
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
  That review offers two aFina review actions instead of Resolve and Dismiss: **Accept the total**
  (`accept_total`, with a warning) lets the refund's next delivery record the payment back on the correction in
  Fakturoid when the invoice is paid; **No refund payment** (`no_refund_payment`) is final: the package records no
  payment back for that correction and a person records it in Fakturoid by hand if needed. In the console:
  `fakturoid:reviews --decide=<id> --action=accept_total|no_refund_payment`.
- **Never guessed.** Several VAT rates and no named lines (`REFUND_MIXED_RATES`), a named line the invoice does not
  have (`REFUND_LINE_UNKNOWN`) or cannot tell from same-name lines at other rates (`REFUND_LINE_AMBIGUOUS`; these three
  a person splits, see [Splitting a refund over the invoice lines](#splitting-a-refund-over-the-invoice-lines)), money on a proforma or a final invoice (`REFUND_ON_ADVANCE`), an invoice issued
  after the refund (`REFUND_BEFORE_INVOICE`), a refund larger than the invoice (`REFUND_EXCEEDS_INVOICE`) and a
  correction total that differs (`CORRECTION_TOTAL_MISMATCH`) are reviews. A refund of an order still to be invoiced waits for the invoice; one of a cancelled order without an
  invoice is skipped.
- **Cancelled orders.** An order reaching `orders.cancelled_statuses` now (default `[9]`, sCommerce's cancelled status; `[]` switches it off; see [Fresh and old cancellations](#fresh-and-old-cancellations)) cancels its unpaid proforma, corrects in full
  the unpaid invoice of a VAT payer (`invoice.cancel_mode = correction`, the reason `orders.cancel_reason`; `review`
  raises `CANCEL_NEEDS_DECISION`) and cancels a non-payer's. A paid document is left to its refund, one with
  payments is `CANCEL_WITH_PAYMENTS`, Fakturoid's refusal is `CANCEL_REFUSED`. Money aFina Finance captured that Fakturoid does not show yet
  (also a part of it) is `CANCEL_WITH_PAYMENTS` too. A payment that is only open makes the cancellation wait (see
  **Open payments of a cancelled order** below). The order is read afresh right before each write: one restored or
  deleted since, or that now belongs to another order source, another shop than `orders.commerce_source` or another
  environment than the connection, is left alone (`order_not_cancelled`); a deleted order is never cancelled. An
  order of another shop or environment from the start is skipped (`other_source`, `other_environment`). A proforma hold
  (`PROFORMA_ORDER_CHANGED`) closes when the package cancels the proforma. Documents are never deleted
  (LB-CZ-ACC-NO-DELETE).
- **Open payments of a cancelled order.** A checkout the customer abandoned stays `pending` in aFina Finance, and a
  payment whose creation got no clear answer stays `unknown`, or `created` when the request was cut off. The unpaid document of a cancelled order waits for such
  a payment (`AWAITING_PAYMENT_OUTCOME`, no review) and is cancelled or corrected by itself once the payment failed,
  expired or was cancelled; a correction keeps the day of the cancellation. If the money arrives after all, it is
  `CANCEL_WITH_PAYMENTS`. The wait ends at once on the payment's event (`PaymentFailed`, `PaymentCaptured`) or an
  event of the order, else on aFina's recheck (after 1 minute, then doubling up to 6 hours). An order restored
  during the wait is left to its own next event.
  - *How long it takes.* aFina never decides by itself that a checkout is abandoned: the provider does. All three
    endings (declined, expired, cancelled) become the status `failed`. A provider that announces an expiry (Stripe:
    `checkout.session.expired`) ends the payment when its page expires. One that can be asked for a payment's state
    is asked by `afina:finance:recover` from 10 minutes after the payment was opened, then after 1, 2, 4 … minutes up
    to every 6 hours (`finance.pending_poll_after_minutes`, `finance.recover_max_minutes`, or the provider's own
    shorter limit), so aFina normally learns of the end within about 6 hours of it. An `unknown` payment is not asked about:
    it ends only when the provider reports it or a checkout tries the same payment again, which a cancelled order
    seldom does.
  - *When nothing ends it.* A provider that does neither, or an `unknown` payment, can stay open for ever. An operator
    can end a pending one with **Cancel payment** on aFina's Payments tab, where the provider supports it. After
    `orders.cancel_payment_wait_days` (10 days) the review `CANCEL_PAYMENT_UNSETTLED` names the payment and the
    document for a person. If the payment ends later, the next event of the order finishes the cancellation, under its own day, and closes the review.
  - *How the limit counts.* From the first time the package saw the cancelled order wait (table
    `fakturoid_cancellation_waits`, one row per connection and order, with the time of the cancellation). Further order events, rechecks and retries do
    not restart it, and after it a new event of the order asks again at once. An order restored and cancelled again starts a
    new count. The delivery runs at the limit itself, without any event; a limit changed during the wait
    applies from the next recheck. The setting only shortens the wait: aFina's parking deadline
    (`delivery.park.max_days`, 90 days, or `max_days_by_consumer`) raises the same review when it is earlier.
  - *Why 10 days.* A Czech VAT payer's correction is due within 15 days (LB-CZ-VAT-42), so the default leaves five
    for the person. No other alert watches a cancellation that waits, so keep a higher limit inside your own deadline.
- **Refunds recorded in the shop** (aFina 0.1.85 and later). Money of a payment recorded in the shop (cash, a transfer)
  that a person gives back and records there with sCommerce's "Record return" comes as a `PaymentRefunded` of the
  provider `scommerce` and is handled as any other refund: the same correction, cancel, review or wait, under the same
  settings, settled in aFina's correction ledger by that refund, once however often the event is delivered. The
  package calls no payment provider for it. A payment that was never sent to Fakturoid is treated as a gateway payment
  it does not know: the refund goes by the order's invoice, and an unpaid invoice is corrected without a payment back.
  - *After `fakturoid:refund`.* When the shop payment stands for a linked Fakturoid bank payment and the same amount of
    the order was already refunded by hand, the return is probably that refund, recorded in the shop as
    `REFUND_NOT_IN_SHOP` asks. Its delivery parks on `POSSIBLE_DUPLICATE_REFUND`: **Duplicate** corrects nothing,
    **Both refunds are real** goes on as a second refund. So it is also when the refund by hand cancelled a non-VAT
    payer's invoice. A return of another amount is taken as another refund.
    What is left to refund by hand counts the return and the refund by hand once after **Duplicate**, and both until
    the review is decided. Running a completed `fakturoid:refund` again stays a repeat; one that never completed is
    checked against what is left again (`REFUND_EXCEEDS_BANK`).
  - *Known limits.* Do not run `fakturoid:refund` for money whose return the shop has recorded already: the command
    takes it for another refund. aFina's ledger has no way to say that a refund is the external one that settled a
    correction, so after **Duplicate** it still lists the shop's refund as one without a correction: the correction of the refund by
    hand is its document, and no other is to be issued.
- **After an update of aFina.** With aFina 0.1.96 or newer a refund waits as `AWAITING_AFINA_MIGRATION` until aFina's
  migrations have run, and goes on within minutes after them.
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

### Corrections in aFina's ledger

With an aFina that has the correction ledger (0.1.81, see aFina's `docs/legal-documents.md`, section Corrections) and
the invoice recorded in aFina's legal documents, every correction the package issues is told to it as well. It holds
what the correction takes back, apart from the money that settles it, so two workers never take back more than the
invoice has left. The ledger moves no money and the package changes nothing else for it.

| When | In the ledger |
|---|---|
| Before the correction is sent | Reserved (`pending`) with its amounts per VAT rate, keyed by the correction's operation key |
| aFina refuses it: more than is left, what is left unknown, another worker holds the rest | The review `CORRECTION_NOT_CORRECTABLE` with the reason; nothing is sent to Fakturoid |
| Fakturoid issued it | Recorded (`issued`) with its credit note and date of issue; a repeat changes nothing |
| The credit note's total differs from the reservation (as with `CORRECTION_TOTAL_MISMATCH`) | The reservation is abandoned (`issued_total_differs`) and the credit note recorded as Fakturoid issued it, under the next key, in one step (aFina's `reissue()` from 0.1.85), so the amount is never free in between; a repeat finds the credit note there. When aFina refuses the record, the reservation stays and a person is asked (see the bullet on a refusal below) |
| The next key holds another correction already | Nothing changes in the ledger and the reservation stays; the receipt says `ledger_error: reissue_target_exists` and the review `CORRECTION_TOTAL_MISMATCH` asks a person, also for a total within the tolerance or accepted before (a dismissed review stays final: no refund payment). When that key holds the same credit note, it counts as recorded |
| The invoice has a correction already (`CORRECTION_EXISTS`), or Fakturoid refuses a second one | Reserved and blocked (`second_correction_unsupported`): it stays due until a person issues it in Fakturoid and records it in aFina by the external route. One with nothing left to take back is not held; the review stays `CORRECTION_EXISTS` |
| Fakturoid offers no correction to a non-payer's partial refund (`PARTIAL_REFUND_NON_VAT`) | Reserved and blocked (`correction_type_unsupported`) |
| Fakturoid refused it for sure (a validation error) | Abandoned (`issuer_refused`); asked again, it is reserved afresh under the next key |
| The answer was lost or the request failed on the way | Stays reserved; the next delivery finds the same reservation |
| An aFina refund paid it back | Settled by that refund (its uuid), at most what is left to settle |
| A cancelled order's full correction of its unpaid invoice (no payment on it in Fakturoid) | Settled as a credit applied to the invoice itself (`applied`, ref: the invoice's aFina id; aFina 0.1.84 and later), so no `settlement_due` stays. Never for a paid or partly paid invoice; a refusal (`exceeds_open`, `open_unknown`) is only told in the receipt (`ledger_applied_error`) |
| A cancelled order meets a partial refund's correction of its unpaid invoice (`CORRECTION_EXISTS` of the order) | With aFina 0.1.84 and later, the rest is reserved as a cancellation without lines (`cancels`, it takes everything left) under a key of its own per order and blocked (`second_correction_unsupported`) before the review is raised; a repeat finds the same reservation |
| A bank transfer sent back by hand (`fakturoid:refund`) | Settled as an external refund, with Fakturoid's payment back as evidence, once Fakturoid recorded it |

- **A second correction a person issues by hand.** The review `CORRECTION_EXISTS` of a refund whose correction the
  ledger holds blocked stays open until its outcome is documented: Resolve and Dismiss are refused, and it offers
  **Record the correction issued by hand** (`record_external`) and **No correction is due** (`no_correction_due`).
  The first takes the id of the correction the person issued in Fakturoid's own screens, reads it from Fakturoid now
  and takes it only when it corrects the same invoice, is not cancelled, is in the invoice's currency, comes to the
  held amount (within `rounding.tolerance_max_minor`) and is not the package's own correction of an earlier refund. It
  is recorded in aFina's legal documents as a `credit_note` that `corrects` the invoice (reference `correction:<id>`),
  issued in the ledger by the external route with the person as actor and the document as evidence, and the refund
  counts as corrected; a document that differs from the held amount within the tolerance counts with what it says (the
  reservation is abandoned as `issued_total_differs`). One document stands for one correction: the ledger refuses it
  for a second refund. The second releases the held amount (`no_correction_due`) and always needs a reason, kept on
  the refund's row. A refund documented either way is skipped when its delivery runs again (`correction_documented`).
  When the next key holds another correction, the action is refused (`reissue_target_exists`), and the reservation and
  the item stay.
  When the ledger took the outcome but the item did not close (a stop or a failure in between), the item stays open:
  give the same action again (the same document for `record_external`) to close it; the other action is refused.
  When aFina does not match the refund, or matches only a part, the adoption still stands and the item closes: see
  [below](#settling-a-recorded-correction-by-hand).
  In the console:
  `fakturoid:reviews --decide=<id> --action=record_external --input=document=<id> --reason="…"`.
- **The rest of a cancelled order's invoice.** A cancelled order whose unpaid invoice has a partial refund's
  correction leaves the rest due, and Fakturoid takes no second correction. The order's `CORRECTION_EXISTS` (its
  details name the order) then offers the same two actions while the ledger holds the rest blocked, and Resolve and
  Dismiss are refused. **Record the correction issued by hand** checks the document as above, against the held rest
  (the refund's own correction is refused); it is recorded as a `credit_note` that `cancels` the invoice (reference
  `correction:<id>`), issued in the ledger by the external route with the person as actor, and, while Fakturoid
  shows the invoice unpaid, its credit is applied to the invoice (a refusal is kept as `settlement_note`). **No
  correction is due** releases the rest with the person's reason. Either closes the order's item; given again after a
  stop, it closes the item without a second change in the ledger. Once documented, a repeat of the cancellation holds
  and raises nothing (`correction_documented`).
- A correction issued before the update is recorded from its credit note the next time its delivery meets it. A
  cancelled order's correction whose delivery stopped between Fakturoid's answer and the record is recorded when the
  next event of the order finds it; its credit is then applied to the invoice while it is unpaid.
- A refusal of the ledger after the correction was issued does not fail the delivery: the receipt carries
  `ledger_error` or `ledger_settlement_error` with the ledger's reason, and aFina lists the correction's duty. When
  the credit note itself is not recorded (`ledger_error`, for example `exceeds_correctable` by a few minor units
  within the rounding tolerance), the review `CORRECTION_TOTAL_MISMATCH` also asks a person and the refund payment
  waits, whatever the total. A review closed before counts only for the reason named on it; a dismissed one stays
  final.
- **A credit note the ledger refuses again.** After that review is closed, the next delivery asks the ledger once more. When it
  still refuses while the reservation is held, the review `CORRECTION_NOT_RECORDED` is raised (`ledger_error`,
  `correction_id`); the payment back does not wait for it. It offers two actions to a person with aFina's refund
  permission, with a reason, never to an agent, and neither sends anything to Fakturoid: `record_external` records the credit
  note itself (its own total counts) or another correction of the invoice issued by hand for the reserved amount;
  `no_correction_due` releases the reservation, and the credit note stays in Fakturoid and in aFina's legal documents
  without being counted by the ledger. In the console the release is confirmed with
  `--input=document_stays=yes`. When the ledger refuses the outcome too, the item stays open and the
  answer names the reason: with `reissue_target_exists` the credit note cannot be recorded while another reservation of the
  same refund holds the next key, and releasing frees every reservation held for that refund. Of a delivery and a decision at the same moment the ledger takes the first; the other finds it, or is refused. The item closes by
  itself when a delivery gets the credit note recorded.
- **Known limits.** The package records no VAT breakdown of its documents yet, so aFina checks a correction against
  the invoice in total. A refund's credit of an invoice before it was paid stays `settlement_due` in aFina; only a
  cancelled order's credit is applied to its unpaid invoice. With an aFina before 0.1.84 every credit of an unpaid
  invoice stays `settlement_due`, and a cancelled order's rest is not held. A blocked reservation holds its amount until it is recorded by the external route or released by
  `no_correction_due`. A correction issued outside Fakturoid (another system, paper) cannot be recorded here: the
  evidence must be a Fakturoid document.
- A non-payer's full refund cancels the invoice itself (a storno, see LB-CZ-VAT-NON-PAYER): Fakturoid issues no
  correcting document, so the ledger records nothing and the refund cannot settle anything. aFina lists that refund as
  `correction_due` until its ledger can hold a cancellation made on the original itself.

### Splitting a refund over the invoice lines

A refund says how much went back, not always which lines. When the package cannot tell (`REFUND_MIXED_RATES`,
`REFUND_LINE_UNKNOWN`, `REFUND_LINE_AMBIGUOUS`), it guesses nothing: the refund's delivery parks on its review, and a
person splits the refund.

- **What the person sees.** The item's details list the invoice's lines as Fakturoid has them: number, name, quantity,
  VAT rate, amount with VAT and what is left after earlier corrections that aFina's ledger holds per line. Two lines
  of the same name are told apart by their number and rate. `fakturoid:reviews --show=<id>` reads them afresh with the
  VAT of each line, the corrections of the invoice in aFina (with their state, such as a blocked one) and the refund's
  correction deadline (see **Deadlines** above).
- **Splitting.** The action **Split the refund over the invoice lines** (`allocate`) takes `line number = amount with
  VAT` pairs, such as `2=112.00; 3=60.50`: shipping is a line like any other and may be taken back in part, and a
  discount line takes a negative amount. Each line takes at most what is left of it, in its own sign, and the amounts
  add up to the refund within `rounding.tolerance_max_minor`. A line whose remaining amount is not known (an earlier
  correction did not say which lines it took) cannot be split here.
- **The proposal.** The first time, the action answers the proposed correction and a confirmation code and changes
  nothing: one line per split line, named as on the invoice, at that line's own VAT rate with gross prices (so
  Fakturoid charges the VAT the original line did; the invoice's OSS and reverse charge are copied as for any
  correction), a whole number of units when the amount is one, and the difference to the refund. Given again with
  that code, the split is stored on the refund (`fakturoid_refunds.allocation`, with who confirmed it and when) and
  the review resolved, which wakes the delivery. The code stands for this refund, the invoice's lines, what is left of
  them and the split: a confirmation given again, or for another refund, changes nothing. The split is kept apart
  from the refund's `decision`, so a refund resolved as **Both refunds are real** keeps that when it is split, and a
  split asked for again clears only the split.
- **Right before the correction is sent**, the invoice read afresh and aFina's ledger must give the same proposal.
  When the lines or what is left of them changed (a credit by hand, another correction), nothing is sent and the new
  review `REFUND_ALLOCATION_CHANGED` shows the lines again for a new split. The ledger reserves the correction per
  invoice line under its lock, so two workers never take the same line twice; a line taken back in full is held with
  exactly what was left of its base and VAT. The correction is otherwise issued, recorded and paid back as any refund's.
- **By hand.** **Corrected by hand** (`by_hand`) dismisses the item and issues nothing; a replay of the refund is
  skipped (`review_closed`). Resolve and Dismiss are not offered.
- **Where.** In aFina's Reviews tab when its review actions take values (`ResolvesWithActionInputs`), else
  `fakturoid:reviews --decide=<id> --action=allocate --input="allocation=2=112.00; 3=60.50" --reason="…"` and then the
  same with `--input=confirmation=<code>`. A refund recorded with `fakturoid:refund` is corrected by running that
  command again after the split.
- **Known limits.** Items raised before this release have no waiting delivery and offer no split: correct them by hand.
  aFina checks the permission of review actions as for any other; the split asks for no further permission, since it
  moves no money. An agent (`afina.review.act`) gets the proposal, but only a person confirms it.

### Settling a recorded correction by hand

A correction recorded with **Record the correction issued by hand** is settled in aFina's ledger against the refund that
already paid the customer. aFina refuses that when it does not know the refund, holds it for another order or in another
currency, or other corrections already use it; a correction a little larger than the refund leaves a rest. The correction
stays recorded and its settlement due (`settlement_due`). No money is sent, and none is asked for.

1. **At once** (aFina 0.1.86 and later) the Reviews tab says "Correction recorded; refund matching remains unresolved", why,
   and which invoice and refund to look for. The console prints the same.
2. **The closed item** keeps in its details `settlement_note`, `settlement_link` (the correction's row on aFina's Documents
   tab), `settlement_correction` (its id in aFina), and for a refund `settlement_refund` (the aFina refund id, or the
   reference given to `fakturoid:refund`), `settlement_refund_amount`, `settlement_refunded_on` and `settlement_evidence`
   (the Fakturoid correction). aFina lists open reviews only, so read a closed one with `fakturoid:reviews --show=<id>`.
3. **On aFina's Documents tab** filter by the invoice's number. A manager with `afina_refund` picks the refund that settles
   the correction, or records money returned outside aFina with its amount, day and evidence. aFina does not fill in the
   form from the link: copy the values of step 2.
4. **Afterwards** `fakturoid:reviews --show=<id>` says that the correction is settled. It reads aFina's ledger each time.
   The refund's delivery run again, or the same correction recorded again, settles and pays nothing a second time.

An aFina before 0.1.86 has neither the notice nor the screen: the item closes with the note and without a link, and the
settlement stays due until aFina is updated.

**Who may do it.** Both outcomes of a held correction (`record_external`, `no_correction_due`) need `afina_refund` besides
`afina_manage` (aFina 0.1.81 and later) and a person: an agent sees them and cannot take them. A correction made outside
Fakturoid, with no Fakturoid document, cannot be recorded.

### Fresh and old cancellations

An order event says only that the order changed: an order cancelled a month ago sends one too when its note is edited.
A tax document cannot be taken back, so the package asks aFina what the event did to the order's status.

| aFina's record of the order | What happens |
|---|---|
| This event took the order from another status into one of `orders.cancelled_statuses` | The cancellation runs by itself |
| An earlier event did, it was sent to this connection, and the package already handled that status then | It runs by itself: that event's delivery was lost or ignored |
| An earlier event did, and its delivery is still queued, retried or parked | Nothing (`later_event`): that delivery does it |
| The package began this cancellation already: it waits for a payment, failed half-way, or its correction was sent | It is finished |
| Anything else: cancelled before the update or before the status was listed, first seen cancelled, earlier status unknown or erased | The review `CANCEL_UNCONFIRMED`; nothing is written |

- **Since when a status is handled.** From the first order event after the update, or after the status was added to the
  list, per connection. A status removed and added again starts anew.
- **The review** is raised only while the order's invoice or proforma is still open in Fakturoid, and once per
  cancellation: later edits do not repeat it, also after a person closed it, and it is not raised next to another
  review of the same cancellation. It names the documents and, when known, the day of the cancellation. An open proforma
  gets no second review (`PROFORMA_ORDER_CHANGED`) then; a payment that arrives for it raises that one and waits.
- **What the person does.** The package has no button that carries out an old cancellation. After checking the order, act in
  Fakturoid: a VAT payer issues a correction of the whole invoice (in the Czech Republic with the day of the
  cancellation as its taxable supply date, LB-CZ-VAT-42-3; it is due within 15 days of that day, LB-CZ-VAT-42), a
  non-payer cancels the invoice, and a proforma is cancelled. Then resolve the review. If the event that cancelled the
  order is dead in aFina's Deliveries, redelivering it lets the package do the same by itself. `fakturoid:refund` is not for this: it records money sent back.
- **Dates of a correction.** Its taxable supply date is the day the order's status changed, in `fakturoid.timezone`, as
  aFina recorded it: for a change only its scan sees, a minute or so later, and several changes between two scans are one. A
  Slovak one keeps the invoice's (LB-SK-VAT-74-3C). Its date of issue is the day it is issued. When aFina's record of the
  change is erased, a correction already sent keeps the day it was sent with on every retry; one sent before the package
  kept that day is dated by the time it was sent.
- **aFina's version.** The record is read through aFina's `OrderStatusHistoryInterface`. An aFina without it knows no
  cancellation to be fresh, so every cancelled order with an open document gets the review. The same holds for an order
  source other than sCommerce that neither keeps aFina's source journal nor binds that interface.
