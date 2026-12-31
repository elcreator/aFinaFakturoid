# Changelog

All notable changes to this package are recorded here. The format follows
[Keep a Changelog](https://keepachangelog.com/en/1.1.0/).

## [Unreleased]

### Added

- A credit note aFina's ledger still refuses after its total was accepted can be recorded or released by a person (ACC-15fk2): the new review `CORRECTION_NOT_RECORDED` offers `record_external` and `no_correction_due`, people only, with the refund permission and a reason. Before, its reservation stayed open without any action. A refund sent back by hand settles its correction once, at the adoption or by its payment in Fakturoid, not by both
- After an update to aFina 0.1.96 or newer a refund waits (`AWAITING_AFINA_MIGRATION`) until aFina's migrations have run, and goes on within minutes after them: before that nobody can tell whether it only follows money an accounting service took away, so an invoice could be corrected that needs none (ACC-15fk2)
- `fakturoid:advances` names each payment removed in Fakturoid whose import aFina's ledger refused: the connection, the Fakturoid payment and aFina's code, at most 20 per run (ACC-15fk2)
- No e-mail asks for a paid proforma again (MAIL6f, an aFina that drops the e-mail of a paid proforma). When a webhook, a poll or the package's own payment shows that a proforma is paid, aFina is told and drops the e-mail that still waits. A paid proforma and a cancelled document that Fakturoid was to send show as not sent instead of failed. With an older aFina nothing changes. See [docs/invoicing.md](docs/invoicing.md#emails-through-afina)
- Emails to buyers under aFina's control (MAIL3, aFina 0.1.91 and later with its migrations run). aFina's E-mail tab decides which documents and payments are e-mailed and whether aFina or Fakturoid sends; the package reports every new invoice, final invoice, proforma and correction, and Fakturoid sends only what aFina hands over, to the address of the order, so a shared contact works. An invoice found again after a lost answer is e-mailed too. `send_thank_you_email` is on only when aFina chose Fakturoid for the thanks and no invoice is e-mailed. `invoice.email`, `proforma.email`, `refunds.email` and `payments.thank_you_email` have no effect any more; the connection check says `old_email_settings` while one is on. With an older aFina nothing changes. Upgrade: stop the workers, then set the emails in the E-mail tab, where everything is off. See [docs/invoicing.md](docs/invoicing.md#emails-through-afina)
- The buyer's public link of an invoice, proforma, tax document or correction is handed to aFina (FKLINK), which shows it in the shop's templates. Needs an aFina with `DocumentRegistry::setBuyerLink()` and its migrations run; with an older one nothing changes. No backfill. See [docs/invoicing.md](docs/invoicing.md#the-buyers-link)
- Fakturoid can email new documents to the buyer (FKMAIL): `invoice.email`, `proforma.email` and `refunds.email`, per connection and off by default, on a paid plan. Each document is emailed once, never one issued before the setting was on or for the shop's history. A lost answer is never repeated: without proof in Fakturoid it is the review `EMAIL_UNCONFIRMED`. A refusal ends the job `fakturoid.email` with a named code, and never touches the invoice or its payment. On the plan Zdarma the connection check says that emails need a paid plan (`no_messages`). Upgrade: a site with its own minimisation policy for the package's consumers adds `/backfill` to it

### Fixed

- A first payment posted before aFina's origins were recorded, whose answer is still in doubt, is recorded as an open attempt when a later capture of the same payment is exported, no longer as failed (ACC-15fk2): aFina then holds an equal bank payment for a person instead of counting it. Rows 0.1.29 and 0.1.30 wrote as failed are corrected at the next export of the payment. One known to have sent nothing stays failed
- No correction for a refund that only follows money an accounting service took away or lowered, when a person takes it out of aFina
  (aFina 0.1.96 or newer): nothing was sold back. An older aFina cannot tell such a refund from any other.
- Times keep their moment and time zone (TZ10, aFina 0.1.89 and later). A payment the package sent in the hour the clocks repeat in autumn is no longer taken for a bank payment. The time a cancellation's correction was sent is read in UTC, as it is written: it was off by the website's offset, and could date the correction when aFina's record of the cancellation was erased. A retry of such a correction keeps the day it was sent with. The wait of a cancelled order for an open payment, and the day of the cancellation, no longer move with the website's time zone. `fakturoid:reviews` and `fakturoid:advances --resolve-refund` name the time zone of the times they show. Upgrade: stop the workers, run the migration (new columns in four tables, older columns unchanged) with aFina 0.1.89 or later, and look in the log for rows in the repeated hour. With an older aFina only the reading in UTC and the kept day change. See [docs/connection.md](docs/connection.md#times-and-time-zones)
- An identified person (Slovakia § 7a, Czechia § 6g to 6i) can invoice a business in another country with reverse charge when `fakturoid.tax_scenario` maps it; the order was refused with `TAX_SCENARIO_UNSUPPORTED`. Nothing changes without the mapping

### Changed

- The day of a bank payment names its time zone, `fakturoid.timezone` (TZ15b, an aFina that takes the zone of a movement). aFina keeps that zone with the money, so a new bank payment is recorded on Fakturoid's day in Fakturoid's zone and no longer in the website's; it also waits until the day has begun in both. Payments recorded before keep their zone and nothing is reported again. The setup check `business_zone` is told that invoices are dated in `fakturoid.timezone` (an aFina with the setting *Time zone of the business*). Upgrade: nothing to run. With an older aFina all stays as it is. See [docs/connection.md](docs/connection.md#the-zone-of-fakturoids-days)
- The tool `fakturoid.proforma.issue` no longer says that the buyer receives the proforma: Fakturoid emails it only with `proforma.email` on
- The VAT setting of a connection has the choice `identified` next to `yes` and `no`. `auto` recognised an identified person already
- A connection whose only limits are no webhooks and no bank pairing (the free plan Zdarma, for example) is `active` and says what happens instead; it was `degraded`. The codes stay in the check details. A connected shop shows it after the next check
- The webhook token is no longer a field of the connection: `fakturoid:webhooks:install` makes it and `fakturoid:webhooks:rotate` replaces it. A stored token stays in use. Remove `webhook_token` from `credentials_env` of connections declared in config
- A changed day of a recorded bank payment is asked about once, by aFina (ACC-07fk-g, aFina 0.1.86 and later with its migrations run): a change of the day alone raises no `PAYMENT_CHANGED` next to aFina's `EXTERNAL_MONEY_CASH_REDATED` any more. Another amount, with or without another day, still does, and so does the day when aFina could not be told of it. The final invoice still waits while the question is open, now for aFina's review: settled there, or with the day set back in Fakturoid, it is issued. Upgrade: an open `PAYMENT_CHANGED` about the day only closes at the next read of its proforma. With an older aFina nothing changes. See [docs/invoicing.md](docs/invoicing.md#bank-transfers-and-advances).
- Days of bank payments follow the website's time zone (ACC-07fk-g, aFina 0.1.87 and later): the package reports the day Fakturoid shows instead of a time, and a payment waits (`day_ahead`) until its day has begun at the website instead of in UTC. In Finance such a payment has the time aFina gives for that day, not noon. Payments recorded before keep their day and open no review. Upgrade: run aFina's migrations with its 0.1.87 update. With an older aFina nothing changes.
- The day of a bank payment told to aFina no longer depends on when the payment is read (ACC-07fk-e). Before, a payment whose noon was still ahead was dated at the time it was read. A recorded payment of today is now dated on its own day; just after midnight east of UTC, while that day has not begun in UTC, it waits without a review (held, `day_ahead`) for the hourly `fakturoid:advances`. With aFina 0.1.86 and later a day a person changes in Fakturoid for a recorded payment, also to a day ahead, is now reported to the ledger and opens its `EXTERNAL_MONEY_CASH_REDATED` once; nothing did before. Upgrade: run the migrations (new column `fakturoid_advances.day_changed`). Payments recorded with the earlier time of reading open nothing by themselves. A payment whose day was changed in Fakturoid before the update, and is still different, gets that review once, at the next read of its proforma. See [docs/invoicing.md](docs/invoicing.md#bank-transfers-and-advances).
- A person's decision in aFina's review of external money is taken over at once instead of within the hour (ACC-07e-fk, aFina 0.1.86 and later): the package listens to `afina.ExternalMoneyDecided.fakturoid` and queues the same read of the proforma as the hourly `fakturoid:advances`, which records the decision, queues the tax document and wakes the parked deliveries. Nothing is sent to Fakturoid in the manager's request; a lost event waits for the hourly pass, as every decision does with an older aFina.
- **Record the correction issued by hand** leads to aFina's screen when aFina cannot match the refund, or only a part of it (ACC-13fk-match). The Reviews tab says so at once with the reason (aFina 0.1.86 and later), and the closed review keeps the refund's id, amount and day and a link to the correction on aFina's Documents tab, where a person settles it. `fakturoid:reviews --show=<id>` tells what is still to settle, also of a closed review. A rest left by rounding is told too; nothing told it before. With an older aFina the review closes with the note as before. See [docs/invoicing.md](docs/invoicing.md#settling-a-recorded-correction-by-hand).
- Upgrade: **Record the correction issued by hand** and **No correction is due** now need the permission `afina_refund` besides `afina_manage` (aFina 0.1.81 and later). Give it to the managers who take these decisions. AI agents can no longer take them or confirm a refund's split over the invoice lines, with any aFina version; they still get the split proposed. `fakturoid:reviews` in the console asks for no permission, as before.
- Refunds a person records in the shop for a payment recorded there (ACC-15fk, aFina 0.1.85 and later, provider `scommerce`) correct or cancel the invoice as any other refund, and settle the correction in aFina's ledger once. A return of the same amount as an earlier `fakturoid:refund` of the linked bank payment now asks `POSSIBLE_DUPLICATE_REFUND` (**Duplicate** or **Both refunds are real**) instead of `CORRECTION_EXISTS`, which asked for a second correction of the same money. It asks too when that refund by hand cancelled a non-VAT payer's invoice.
- Running a completed `fakturoid:refund` (the invoice was corrected or cancelled) again with the same values is a repeat also after its return was recorded in the shop; it was refused as `REFUND_EXCEEDS_BANK` when nothing was left to refund. One that never completed is checked against what is left each time it is run. A return a person called a **Duplicate** of a refund by hand counts once in what is left, so later refunds by hand are not refused for it. The hints of `REFUND_NOT_BANK`, `REFUND_EXCEEDS_BANK` and `REFUND_NOT_IN_SHOP` name the return in the shop.
- Bank payments removed in Fakturoid before they could be imported into aFina's external money ledger are now imported and withdrawn there (ACC-07fk-d, aFina 0.1.84 and later): the hourly `fakturoid:advances` records each one as adopted for its own capture and as reversed right after, in one transaction and without a request to Fakturoid, so aFina's review `EXTERNAL_MONEY_CASH_REVERSED` asks a person about money Finance still holds. The package refunds nothing. A payment whose `PAYMENT_REMOVED` a person already closed is not asked about again. Upgrade: such reviews can appear within an hour of the update. With an older aFina nothing changes. See [docs/invoicing.md](docs/invoicing.md#bank-transfers-and-advances).
- A credit note that differs from its reservation in aFina's ledger is recorded with the ledger's own `reissue()` (ACC-12fk-x, aFina 0.1.85 and later): the reservation is abandoned and the credit note recorded under the next key in one step, so the amount is never free in between, and a refused record keeps the reservation. An older aFina does the same in a transaction of the package. When the next key holds another correction, the reservation stays and `CORRECTION_TOTAL_MISMATCH` asks a person (`ledger_error: reissue_target_exists`); when it holds the same credit note, that one counts. Any other refusal of the ledger to record an issued credit note (for example `exceeds_correctable` by a few minor units) asks the same review with that reason as `ledger_error`, and the refund payment waits. Whether the ledger's tables exist is asked with aFina's `CorrectionQueries::installed()` first; a database that cannot be asked still stops the correction instead of issuing it unreserved. Upgrade: run aFina's migrations with its 0.1.85 update; until then such a credit note stays reserved and its delivery is retried.
- Bank payments captured before aFina's external money ledger are imported into it once (ACC-07fk-c, aFina 0.1.84 and later, `adoptExisting()`), as adopted for their Finance payment: nothing is captured again, and their later changes and removals are reported and withdrawn like those of any adopted payment (`PAYMENT_CHANGED` and `PAYMENT_REMOVED` stay). A held payment the ledger knows is read there first (`find()`): while its review is open a package hold such as a cancelled order waits for it, counted there the row says `captured` (also one a dismissed package review had marked `not_captured`), declined `not_captured`. `ledger_kind` is filled for payments a person counted and those linked to a receipt of the shop. `fakturoid:refund` also refunds a bank payment the ledger linked to such a receipt. With an older aFina nothing changes. See [docs/invoicing.md](docs/invoicing.md#bank-transfers-and-advances).
- A refund's split over the invoice lines is now the column `fakturoid_refunds.allocation` alone and no longer shares `decision` with **Both refunds are real** (`both_real`): neither overwrites the other, so a legacy refund of several orders resolved as both real and then split no longer alternates between the two reviews (ACC-12fk-b). A migration moves the rows written before: a confirmed split keeps its amounts (`decision` `allocated` becomes empty), and amounts left behind by a split asked for again are cleared.
- A cancelled order's full correction of its unpaid invoice is settled in aFina's ledger as a credit applied to the invoice itself (aFina 0.1.84 and later, `Settlement::APPLIED`), so no `settlement_due` stays; never for a paid or partly paid invoice. A correction met again after its delivery stopped is settled the same way. With an older aFina nothing changes. See [docs/invoicing.md](docs/invoicing.md#corrections-in-afinas-ledger).
- The cancelled order's rest and the applied credit need aFina 0.1.84 and later; on an older aFina (0.1.81 to 0.1.83) the package keeps its former behaviour: it holds no rest, applies no credit, and raises `CORRECTION_EXISTS` for a person as before. The tests that need 0.1.84 skip on an older aFina.
- Payments the package posts to Fakturoid for a capture with a Finance payment are recorded in aFina's external origins (ACC-07fk-b, aFina 0.1.82 and later): the attempt before the POST, `confirmed` with Fakturoid's payment id once it stands, `failed` when nothing was sent (when aFina cannot record that then, `fakturoid:poll` ends it later; new column `fakturoid_payment_intents.export_unended_at`, migration). aFina's external money ledger then never adopts them back, and holds an equal bank payment while an answer is in doubt. Bank payments reported to the ledger carry their variable symbol as the reference, so a receipt a person recorded in the shop with the same reference is linked by itself. With an older aFina, or before its migrations, nothing changes. See [docs/invoicing.md](docs/invoicing.md#bank-transfers-and-advances).
- Bank payments met on a proforma go through aFina's external money ledger (ACC-07) when aFina has it: the ledger adopts each one once for the order, by itself for a part of what is open, and asks in its review "Money recorded in an accounting service" for an excess or anything unclear, instead of `POSSIBLE_DUPLICATE_PAYMENT`. Changed, removed and restored payments are also reported to it as linked events; `PAYMENT_CHANGED` and `PAYMENT_REMOVED` stay. Payments recorded before keep their old path and are never adopted a second time. A shop payment aFina adopted from this Fakturoid account is never posted back to it (receipt `payment_skipped: from_connection`). Until aFina's migrations have made the ledger's tables, payments are captured as before. New column `fakturoid_advances.ledger_movement` (migration). With an older aFina nothing changes. See [docs/invoicing.md](docs/invoicing.md#bank-transfers-and-advances).
- **Record the correction issued by hand** now tells when the correction's refund is not matched in aFina (unknown, unrelated, exhausted or wrong-currency refund): the adoption stands and the review closes as before, and the reason is kept as `settlement_note` in the review's details; the open settlement stays in aFina's Obligations.
- A refund under `REFUND_MIXED_RATES`, `REFUND_LINE_UNKNOWN` or `REFUND_LINE_AMBIGUOUS` ends its delivery as parked on the review, not as succeeded with a review, so that a confirmed split wakes it; a refund whose such review a person closed without a split is skipped on a replay (`review_closed`).
- One invoicing service per order: in a shop with several invoicing packages Fakturoid issues only for the orders aFina gives to it, and then every document of the order (proforma, tax document, invoice, final invoice), automatic or by hand. Another service's order is skipped (`other_issuer`) or, by hand, refused (`OTHER_ISSUER`), and an undecided one waits for the decision in aFina. An order that `routing.rules` keep out of every connection no longer waits with `ROUTING_NO_CONNECTION` until its delivery is dead when it belongs to another service. Documents Fakturoid already has are still finished here. See [docs/routing-and-mappings.md](docs/routing-and-mappings.md#next-to-other-invoicing-services).
  Upgrade: it needs the aFina release that has document issuers (`DocumentIssuers`); with an older aFina, or with this as the only invoicing package, nothing changes and nothing has to be set. With a second invoicing package, set `document_issuers.rules` in aFina **before** updating: without them a paid order without a document waits in Reviews, for both packages. Orders that already have a Fakturoid document stay with Fakturoid.
- `orders.cancelled_statuses` defaults to `[9]` (sCommerce's cancelled order), so an order that is cancelled cancels or corrects its unpaid invoice and proforma without any setting. A list you set wins, and an explicit `[]` still means none. Upgrade: a site whose published config holds `'cancelled_statuses' => []` keeps cancellations off until it removes that line or lists `9`.
- Only a fresh cancellation runs by itself. An edit of an order that was cancelled earlier, for example before this update, no longer cancels or corrects its documents: the new review `CANCEL_UNCONFIRMED` asks a person, once per cancellation and only while a document is still open in Fakturoid. A correction is dated by the day the order's status changed, not by a later event. It needs the aFina release that has the order status history (`OrderStatusHistoryInterface`); with an older aFina, or an order source of your own that does not give aFina the history, every cancelled order with an open document gets the review. See [docs/invoicing.md](docs/invoicing.md#fresh-and-old-cancellations).
  Upgrade, for a site that had set `orders.cancelled_statuses` itself: a cancellation still in the queue, parked or retried during the update is finished by itself, and so is a correction already sent to Fakturoid. An order cancelled before the update whose cancelling event is over (handled, ignored or dead) is no longer tried again on each edit; a person gets the review instead.
- A cancellation reads the order afresh right before each write and leaves an order alone that was restored or deleted, or that is now of another order source, shop (`orders.commerce_source`) or environment (receipt `order_not_cancelled`). A cancelled order of another shop or environment raises no review (`other_source`, `other_environment`).
- Money of a cancelled order captured in aFina Finance, also in part, but not yet on the document stops the cancellation with `CANCEL_WITH_PAYMENTS`. A payment that is only pending or unknown, such as an abandoned checkout, makes it wait (`AWAITING_PAYMENT_OUTCOME`): it goes on by itself once the payment failed, expired or was cancelled, and the new review `CANCEL_PAYMENT_UNSETTLED` asks a person after `orders.cancel_payment_wait_days` (new, 10 days by default, counted once per cancelled order in the new table `fakturoid_cancellation_waits`), or at aFina's parking deadline when that is earlier. See [docs/invoicing.md](docs/invoicing.md#refunds-and-cancellations).
- A cancelled order's proforma is held for review (`PROFORMA_ORDER_CHANGED`) only when it is not cancelled with the order, not for the moment before it is. While `CANCEL_UNCONFIRMED` asks about it, it is held only once a payment arrives.

### Added

- The rest of an unpaid invoice a cancelled order leaves after a partial refund's correction is held in aFina's ledger (ACC-12fk-b, aFina 0.1.84 and later): reserved as a cancellation of everything left under a key of its own per order and blocked (`second_correction_unsupported`) before the order's `CORRECTION_EXISTS` is raised. That review then offers **Record the correction issued by hand** (`record_external`, recorded as a credit note that cancels the invoice, its credit applied to the invoice while it is unpaid) and **No correction is due** (`no_correction_due`, with a reason), and refuses Resolve and Dismiss, as a refund's does. A repeat of the cancellation finds the same reservation, and once documented holds and raises nothing (`correction_documented`). With an older aFina, or without the ledger, nothing changes. See [docs/invoicing.md](docs/invoicing.md#corrections-in-afinas-ledger).
- A refund the package cannot split over the invoice's lines by itself (`REFUND_MIXED_RATES`, `REFUND_LINE_UNKNOWN`, `REFUND_LINE_AMBIGUOUS`) now parks its delivery on its review, which shows the invoice's lines with what is left of each and offers two decisions: **Split the refund over the invoice lines** (`allocate`, the amount per line as its input, shipping and discount lines included) and **Corrected by hand** (`by_hand`, issues nothing). A split is answered with the proposed correction (each line at its own VAT rate, the rounding difference) and a confirmation code; given again with that code, it is stored on the refund (new column `fakturoid_refunds.allocation`) and the delivery corrects it. Right before the correction is sent, the invoice read afresh and aFina's ledger must give the same proposal, else the new review `REFUND_ALLOCATION_CHANGED` asks again; the ledger holds the correction per invoice line. The input in aFina's Reviews tab needs an aFina whose review actions take values (`ResolvesWithActionInputs`); otherwise `fakturoid:reviews --show=<id>` and `--decide=<id> --action=allocate --input="allocation=1=50.00; 3=12.10" [--input=confirmation=<code>]`. See [docs/invoicing.md](docs/invoicing.md#splitting-a-refund-over-the-invoice-lines).
- A refund's correction Fakturoid does not take as a second one (`CORRECTION_EXISTS`, held blocked in aFina's ledger) stays open until its outcome is documented: Resolve and Dismiss are refused, **Record the correction issued by hand** (`record_external`, the Fakturoid document id as input) checks that document now and records it in aFina by the external route and settles it against the refund that already paid the customer (the Finance refund, or an external refund for one sent back by hand), and **No correction is due** (`no_correction_due`) releases the held amount with a reason. See [docs/invoicing.md](docs/invoicing.md#corrections-in-afinas-ledger).
- Corrections in aFina's correction ledger (aFina 0.1.81, `Documents\Corrections`): a Fakturoid correction is reserved before it is sent, recorded with its credit note after, blocked where Fakturoid cannot issue it (`second_correction_unsupported`, `correction_type_unsupported`) so it stays due for a person, and abandoned when Fakturoid refuses it. A correction aFina refuses, because it would take back more than is left of the invoice or what is left is not known, is the new review `CORRECTION_NOT_CORRECTABLE` and nothing is sent. An aFina refund settles its correction; a bank transfer sent back by hand settles it as an external refund once Fakturoid recorded the payment back. With an older aFina nothing changes. See [docs/invoicing.md](docs/invoicing.md#corrections-in-afinas-ledger).
- The capture pass receipt lists `skipped_closed`: the reviews it meant to close that the operator had already closed while the pass waited for the lock.
- MCP tools for AI agents on aFina's server, when eMCP (evolution-cms/emcp) is installed: `fakturoid.status` (read, `afina_view`), `fakturoid.invoice.issue`, `fakturoid.proforma.issue` and `fakturoid.poll` (`afina_manage`). Issuing needs `confirm=true`; a reason is optional (a missing one is logged as null, never filled in) and the actor `mcp:<id>` is always recorded. They use the same services as `fakturoid:invoice`, `fakturoid:proforma` and `fakturoid:poll`, so the idempotency keys are the same. The settings `mcp.enabled` and `mcp.server` return. See [docs/connection.md](docs/connection.md#mcp-tools-for-ai-agents).
- The connection form asks for the account once: the account key is taken from the account slug (with aFina 0.1.72).
- Manager icon constants `MODULE_ICON` (Tabler, for 3.6) and `MODULE_ICON_FALLBACK` (Font Awesome 5, for 3.5).
- `enabled` follows the common switch-off rule and reads `AFINAFAKTUROID_ENABLED`: when false the package registers nothing in the kernel.
- `subjects.update = on_change` patches the linked Fakturoid contact when the buyer's data differs from what was last sent to it, so a buyer who goes back to earlier data is sent again (`fakturoid_subject_updates` keeps the last sent hash per contact).
- `invoice.lock_after_paid` locks a paid invoice in Fakturoid.
- `docs/configuration.md`: every package option in one place, with where it is set, its default and its precedence.
- The review queue is aFina's review source `fakturoid` (aFina 0.1.19, now the minimum): open items appear in the
  Reviews tab, digest and health with their title and remedy, and are resolved or dismissed there with a reason.
  `fakturoid:reviews` lists them and closes one the same way (actor `console`).
- `POSSIBLE_DUPLICATE_REFUND` on a refund's own row parks its delivery on the item. Resolving it means "both
  refunds are real": the row is marked `both_real` (`fakturoid_refunds.decision`) and the woken delivery corrects
  the refund under its own correction key, once. Dismissing it means "a duplicate", as before. The console asks for
  `--both-real`. A review without a key of its own or a waiting delivery is refused and corrected by hand.
  A delivery whose review was closed while it still ran (before it parked) runs again at once instead of at its
  safety recheck: closing an item leaves an aFina wake signal (aFina 0.1.34, now the minimum), so the package's own
  early rerun and the `fakturoid:poll` re-wake of recently closed items are gone.
  A payment pass closes the reviews it settles (payment back, tax document recorded) after its captures, as aFina
  requires a publish to come before a wake in one transaction.
- Such a duplicate refund review offers its two decisions as aFina review actions: **Duplicate**
  and **Both refunds are real** (with a warning that the refund is corrected) replace Resolve and Dismiss, which
  aFina refuses for it. `fakturoid:reviews --decide=<id> --action=duplicate|both_real` does the same in the console;
  `--resolve --both-real` still works, a plain `--resolve` or `--dismiss` of such an item is answered with a hint.
- Three more reviews name their decisions as aFina review actions, in place of Resolve and Dismiss:
  `POSSIBLE_DUPLICATE_PAYMENT` of a held bank payment offers **Real payment** (`real_payment`: recorded in
  Finance) and **Duplicate** (`duplicate`: never recorded); `CORRECTION_TOTAL_MISMATCH` offers **Accept the total**
  (`accept_total`: the refund payment is recorded on the correction) and **No refund payment**
  (`no_refund_payment`: none is recorded); `PROFORMA_ORDER_CHANGED` offers only **Accept the change**
  (`accept_change`), since any close lets payments through (not accepting means cancelling the order). Each is the
  same close as before; `fakturoid:reviews --decide=<id> --action=…` takes them, and a plain `--resolve` or
  `--dismiss` of such an item is answered with its decisions. Duplicate-payment reviews of other sources keep
  Resolve and Dismiss.

### Removed

- The settings `proforma.email` and `peppol.*`: nothing read them (Peppol is set in the Fakturoid account). `mcp.*` returns with the MCP tools.

### Changed

- `ProformaActions::issue()` and the new `InvoiceActions::issue()` take an optional reason (blank is logged as null); the console commands still require `--reason`. `fakturoid:invoice` and `fakturoid:poll` now run through `InvoiceActions` and `PollRequests`.
- README shortened; the manuals moved to docs pages (connection, routing and mappings, invoicing, webhooks).

### Fixed

- `subjects.update = on_change`: after an update whose answer was lost, the contact's data counts as unknown, so the
  next order sends its data even when it equals what was confirmed before (A, then B lost, then A left the contact on B).
- `subjects.update = on_change`: one order at a time patches a contact. A send claims the contact under its named lock
  (`fakturoid_subject_updates.pending_hash`, `claimed_until` and `claim_token`, new migration); an order that finds it claimed sends
  nothing, and the contact is free again when the send settles or, after a crash, once the HTTP timeout plus
  `operations.absent_margin_seconds` has passed. Two orders at once no longer leave a recorded hash the contact does
  not hold. A retry that finds the same send still running keeps the contact claimed, and each claim is settled only
  by its own token. A refused send keeps the data known before it and is retried under its own key.

### Added

- Package skeleton: service provider, `config/aFinaFakturoid.php` merged under `cms.settings.aFinaFakturoid`,
  English messages, and the four package tables (`fakturoid_quota`, `fakturoid_advances`, `fakturoid_reviews`,
  `fakturoid_payment_intents`).
- Source guard test: `src/` names no shop package, no shop table and no kernel table.
- `FakturoidClient`: API v3 paths, the mandatory User-Agent, a token interface with one renewal on 401, paging by
  40, the `X-RateLimit*` headers, the error taxonomy, PDF downloads that wait while Fakturoid renders, and redacted
  request logs. `OutcomeMapper` turns its errors into kernel delivery outcomes.
- `FakeFakturoid`: an in-process and HTTP fake of the Fakturoid API with a call journal, fault injection and named
  switches for unverified API behaviour (`docs/fakturoid-api-notes.md`).
- The Fakturoid connection kind in the aFina kernel (`FakturoidConnectionSource`): the fields of the connection,
  validation before a save, and a read-only check (credentials, access, account, bank account, plan features,
  quota) with `pending_auth`, `degraded` codes and `needs_reauth`. `FakturoidConnections::find()` by account slug.
- Connecting with the OAuth2 authorization code flow through the aFina kernel's OAuth connect (aFina 0.1.7):
  `FakturoidConnectionSource` declares Fakturoid's profile (no PKCE or scopes, HTTP Basic, the `User-Agent`, no
  refresh token rotation) and *Connect* on the connection's card in aFina does the rest. `KernelTokens` hands the
  client the kernel's access token; a revoked authorization or a 401 that a new token does not fix moves the
  connection to `needs_reauth`. `pending_auth` until connected.
- The account snapshot (plan, limit, VAT mode, currency, bank accounts, number formats) as the connection's
  undeclared setting `account`, written only when it changes.
- The monthly request quota (`QuotaBudget`, table `fakturoid_quota` plus its new `warned_on` column): an atomic count
  per connection and month, raised to Fakturoid's own count hourly, `quota.on_exhausted` `continue` or `defer`, the
  poll interval and the estimate of orders left. A long 429 throttles the connection.
- Console: `fakturoid:accounts` and `fakturoid:doctor`.
- Routing (`Routing\Router`): one Fakturoid connection per order by `routing.rules` (currency, language, domain,
  billing country), else the only connection no rule names; `ROUTING_AMBIGUOUS` for two, a waiting delivery
  (`ROUTING_NO_CONNECTION`) for a target that cannot take orders now, never another account. `pin()` fixes an
  order's connection through a kernel external reference.
- Customers (`Subjects\SubjectResolver`): the linked contact, then `custom_id`, then the exact IČO, then the exact
  email, then a new contact under an idempotent kernel operation (adopted after a lost answer). Czech and Slovak
  company ids (`registration_no`, `vat_no`, `local_vat_no`) taken from the order as stored, never derived; ambiguous
  or conflicting contacts, a deleted linked contact and the free plan's subject limit go to the review queue;
  `subjects.mode` `catch_all` for private buyers; `subjects.country_map` for free-text countries.
- Review queue (`Review\ReviewQueue`, table `fakturoid_reviews`): one open item per connection, code and subject,
  counted on repeat, without personal data; resolve and dismiss. A delivery that raised one settles.
- Line inventory links (`Items\LineItems`): `items.mode` `adhoc`, `sku` or `mapped`, `items.require_inventory`
  (`UNMAPPED_PRODUCT`), ad hoc below Na maximum.
- Mappings: the seven `fakturoid.*` domains with their key and value rules, checked against the account (number
  formats, bank accounts and their currency, inventory items) by `FakturoidMappingValidator`; `FakturoidMappings`
  reads them with the wildcard fallback and the payment method defaults. Console: `fakturoid:mappings:export`,
  `fakturoid:mappings:import` (checked first, written in one transaction, `--dry-run`, `--no-remote`) and `fakturoid:mappings:check`.
- `FakeFakturoid`: a Slovak identified-person account `sk-shop` on Na maximum with inventory, `subjects/{id}.json`,
  `inventory_items.json` (by `sku`) and `inventory_items/{id}.json` (403 `upgrade_required` without inventory),
  `removeSubject()` and `setInventory()`; `route()` with a served method and pattern replaces its handler.
- Defaults: `proforma.variable_symbol` is `fakturoid`; an unset `advance.scenario` means `tax_document` for a VAT
  payer and `final_on_payment` otherwise.
- The invoice payload (`Invoice\InvoiceBuilder`, `Tax\TaxResolver`), built without sending: VAT rates from the
  shop and the `fakturoid.vat_rate` mapping (code, rate, shop, wildcard; never Fakturoid's 0 % default), the price
  mode, sellers without VAT (`non_vat_payer`, `identified_person`), line and order discounts, shipping as a line,
  totals reconciled exactly with a visible rounding line or the review item `TOTAL_MISMATCH`, a fixed exchange rate,
  OSS and reverse charge from `fakturoid.tax_scenario`, `client_*` from the order, and the hook
  `aFinaFakturoid.InvoicePayload` checked again after it runs.
- Mappings: `fakturoid.vat_rate` keys with an OSS destination (`country:DE:rate:21`) checked against that country's
  rates; a tax scenario may not be OSS and reverse charge at once.
- `FakeFakturoid` computes invoice totals by `vat_price_mode`, the account's VAT mode and reverse charge, and keeps
  the tax, `client_*`, note and number format fields of an invoice.
- Issuing invoices and posting payments (FK05). A `payments.v1` consumer per connection (and `orders.v1` under the
  `on_status` trigger) with the package's minimisation allowlist; `invoice.create` through aFina's OperationRunner
  with adoption by `custom_id`; `payment.create` per capture, sharing what is left of its Finance payment after refunds (an attempt never sent and refunded in full is voided), dated by the capture in `fakturoid.timezone`, with the
  payment intent stored before sending; the loop rules (own events, Fakturoid captures, intents, one document per
  order); deposits and partial payments wait for the full payment (captures net of refunds, every Finance page; without Finance only
  the capture's own amount counts); a view without `allocations` is a minimisation error, only an empty list a
  payment of no order; a capture without `fact_id` keyed by its event id, a long key bounded by a hash, never cut; an allocation the view stripped is a minimisation error; claims of one Finance payment serialised by a named lock (`fakturoid_locks`) and summed across connections, an attempt known not sent re-claimed at what is left; the route pinned before the invoice is created; a missing route pin restored for an existing invoice, a conflicting one reviewed (`ROUTE_PIN_CONFLICT`); the first PDF read before the document is recorded and committed with it; payments wait for a pending PDF (`AWAITING_PDF`) until the job stores it or gives up; an incomplete Finance read posts nothing; each order of a multi-order payment on its own (a permanent failure is a review on its order, the event parks on the waiting ones); a lost create decided only after the send window; a lost payment adopted only when exactly one candidate
  is ours once the send window has passed, else `IN_DOUBT_AMBIGUOUS`; the invoice recorded in aFina's legal documents (K44) from what Fakturoid
  issued, with its PDF as issued (the job `fakturoid.pdf`, queued before the order points to the document);
  `fakturoid:invoice <order> --reason=` for the manual trigger. New codes and reviews with English remedies.
- Fake switches `vat_per_rate_summary` and `pdf_marks_paid`.
- Inbound sync (FK06). The webhook verifier and processor on aFina's connector route `afina/webhooks/<public id>`
  (token in the `Authorization` header, compared in constant time; `Idempotency-Key` as the event id; refusals
  fire `aFinaFakturoid.WebhookRejected`); `fakturoid:webhooks:install` and `fakturoid:webhooks:rotate`; the job
  `fakturoid.inbound` (one per document, deduplicated `doc:<invoice id>`) that reads the document again and syncs
  it; the poller `fakturoid.poll` with a checkpoint of Fakturoid's times (`events/paid.json`, then the invoice
  index only when needed, paced by the quota while proformas wait, else daily) and the tick `fakturoid:poll` every
  minute. K44 gets delivery `sent` and lifecycle `cancelled` with Fakturoid's times; a changed, deleted or
  un-cancelled issued invoice is the review `DOCUMENT_CHANGED_AFTER_ISSUE`; payments are sorted by rule 3 (own,
  foreign, ambiguous) with the new reviews `PAYMENT_REMOVED`, `PAYMENT_CHANGED` and `POSSIBLE_DUPLICATE_PAYMENT`.
  New table `fakturoid_documents`. A payment the inbound side binds first is not posted again. The inbound side
  binds a payment only to an intent that was sent, created within its send window (new columns `first_sent_at`
  and `sent_at` of `fakturoid_payment_intents`); an older snapshot never overwrites a newer state; paid events
  page on across runs; a connection's first polls seed documents issued before polling; `Poller::openDocumentCreated()`
  pulls the next poll forward when a proforma is issued (FK07).
- Fake: webhook CRUD, `events.json`, `events/paid.json`, an outbox of deliveries, merchant actions outside the API
  and the switches `webhook_retry_new_key`, `events_omit_related_objects`, `index_omits_payments`,
  `payments_keep_updated_at` and `webhooks_unapproved`.

- Proformas (spec §11): `ProformaExporter` issues one per order and connection, by hand (`fakturoid:proforma
  <order> --reason=…`, `ProformaActions` for the later MCP tool and manager button) or `on_order` for a bank
  transfer where aFina carries the payment method on orders (K45). The advance scenario (`advance.scenario`, by VAT
  status for a non-VAT payer or a Czech VAT payer, refused as `ADVANCE_SCENARIO_UNSET` elsewhere) sends
  `proforma_followup_document` and is stored with the proforma. `proforma.variable_symbol=order` sends the order's
  number as the variable symbol (digits only, at most 10); a symbol used by another unpaid document is the review
  `VS_COLLISION`, another symbol answered `VS_MISMATCH`; until `proforma.vs_search_verified` is set (Fakturoid's
  search is not documented to cover the symbol) such a proforma is refused with `VS_CHECK_UNAVAILABLE`. The proforma is recorded in K44 as an `advance_invoice` in
  its own series with its PDF and is watched for its payment at once. No proforma next to an invoice
  (`ORDER_INVOICED`) and no invoice next to a proforma, both checked again under the order's lock. A proforma that
  may exist is always looked up first, whatever the order says now, even when the shop no longer knows it, and is
  never sent again once anything differs. One hold gate before every recorded proforma and every payment on it
  compares the order with what was sent (payload and buyer fingerprints, payment method, Fakturoid's total, a failed
  build, a cancelled, deleted or unknown order) and keeps a difference on the intent with the review
  `PROFORMA_ORDER_CHANGED` until a person closes it. Captures of an order with a proforma are posted on the
  proforma (partial ones too), parked while it is held (`AWAITING_REVIEW`) or its legal document is missing
  (`LEGAL_DOCUMENT_MISSING`); the paid final invoice and payment tax documents Fakturoid issues are recorded in K44
  (job `fakturoid.followup`) and watched by the poller like the proforma (a missed registration is caught up on
  the proforma's next sync). An order the shop now names under another source holds its proforma in doubt
  (`order_source_changed`) after a lookup, never sending it again: by hand, from order events and captures alike,
  through one lookup (`ProformaExporter::findRecoverable()`); proformas that may exist under several other sources
  or connections are the review `PROFORMA_AMBIGUOUS`. The PDF of a proforma keeps the K44 role of the buyer it was issued to. The orders
  consumer is registered for every connection. A payload listener can no longer change a proforma's follow-up
  document or any payment method. Table `fakturoid_issue_intents` keeps each create intent with the `custom_id` of
  its first attempt and the hold of a changed order. The connection check reports `advance_scenario_invalid`,
  `payment_method_unknown` and `vs_check_unavailable`.
- `FakeFakturoid`: `invoices/search.json`, `proforma_followup_document` (the paid final invoice or a payment's tax
  document after a proforma payment) and the switches `search_omits_variable_symbol`, `variable_symbol_rewritten`,
  `variable_symbol_strict` and `tax_document_on_partial_payment`.

- Bank transfers and advances (FK08): bank payments met on a proforma are recorded in aFina Finance as the internal
  payment source `fakturoid` (`CaptureRecorder`), held under a review for every doubt (`PAYMENT_NOT_CAPTURED`,
  `FINANCE_MISSING`, `POSSIBLE_DUPLICATE_PAYMENT`, the proforma's hold); `fakturoid_advances` keeps own and bank
  payments with their tax document, deadline and status (migration `100010`); job `fakturoid.taxdoc` issues a tax
  document per payment; `fakturoid:advances` (hourly) raises `ADVANCE_DOCUMENT_DUE` / `ADVANCE_DOCUMENT_OVERDUE`;
  the final invoice of a `tax_document` proforma (`final_invoice` with `tax_document_ids`) on supply, by hand
  (`fakturoid:final-invoice`) or on full payment (job `fakturoid.final`).
- `FakeFakturoid`: `create_tax_document.json`, `final_invoice` with `tax_document_ids` and `paid_advances`, bank
  pairing (`FakeMerchant::bankTransfer()`, `/__fake/merchant` action `bank_transfer`), payments by hand that issue
  the proforma's follow-up document, the fault `refused()` and the switches `tax_document_create_existing` and
  `pairing_partial_amounts`.
- Refunds and cancellations (FK09): consumer `refunds.v1` (`PaymentRefunded`) corrects a VAT payer's invoice with
  one Fakturoid correction per invoice (`refunds.mode` `lines` or `single_line`, dated by the refund, its reason in
  the note, K44 `credit_note` linked to the invoice and the refund) and pays it back when the invoice was paid; a
  non-payer's invoice refunded in full is cancelled (`fire.json`), a partial refund corrected where Fakturoid takes it,
  else a review. A cancelled order
  cancels its unpaid proforma, corrects (VAT payer, `invoice.cancel_mode`) or cancels (non-payer) its unpaid invoice,
  and leaves paid documents to their refund. Reviews `CORRECTION_EXISTS`, `CORRECTION_TOTAL_MISMATCH`,
  `REFUND_MIXED_RATES`, `REFUND_LINE_UNKNOWN`, `REFUND_ON_ADVANCE`, `REFUND_BEFORE_INVOICE`, `REFUND_EXCEEDS_INVOICE`,
  `PARTIAL_REFUND_NON_VAT`, `CANCEL_WITH_PAYMENTS`, `CANCEL_REFUSED`, `CANCEL_NEEDS_DECISION`, `REFUND_NOT_IN_SHOP`.
  `fakturoid:refund <order> --amount= --refunded-on= --reason=` records a bank transfer sent back by hand until
  aFina refunds internal payments (KR-17), keeping the reason and stating it on the correction. Config
  `refunds.reason` and `orders.cancel_reason`. Table `fakturoid_refunds` (migration `100011`) keeps each refund with
  its correction deadline; `fakturoid:advances` raises `REFUND_CORRECTION_DUE` / `REFUND_CORRECTION_OVERDUE`. Slovak
  corrections keep the original supply date. Legal basis LB-CZ-VAT-42, LB-CZ-VAT-42-3, LB-CZ-VAT-45-1,
  LB-CZ-VAT-NON-PAYER, LB-CZ-ACC-NO-DELETE, LB-CZ-VAT-35, LB-SK-VAT-25-1, LB-SK-VAT-71-2, LB-SK-VAT-73-1E,
  LB-SK-VAT-74-3C, LB-SK-VAT-85O-6C.
- `FakeFakturoid`: corrections (`document_type=correction`, negative amounts and payments), `fire.json` with the
  cancel rules, payment removal and the switches `correction_multiple`, `correction_payment_positive`,
  `cancel_paid_refused`, `fire_returns_document`, `correction_non_vat_payer` and `correction_ignores_price_mode`.

- `fakturoid:refund --ref=…`: the operator's id of a refund by hand (e.g. the bank transfer's number), so two refunds
  of the same amount and day are recorded as two; without it a run with the same values is a repeat, as before.
- Known limits of refunds by hand and of the correction deadline watch are listed under Refunds in docs/invoicing.md.
- A refund resolved because its review item was closed keeps who closed it, when and why (`resolved_by`,
  `resolved_at`, `resolution_reason`). `fakturoid:advances --unlinked-refunds` lists the order's review items a legacy
  refund may belong to.

### Changed

- The legacy refund backfill (migration 100013) counts a refund made in an item's own second as a claimant of it and
  links no refund that has an item in its own second. Migration `2026_12_10_200001` removes the links its first
  version made where they were not unambiguous; the refund is watched again and resolved by hand.
- A refund under review is resolved once: `fakturoid:advances --resolve-refund` and the hourly pass update it only
  while it is still under review, so a second person is refused (`already_resolved`) and the first reason stays.
- A payment of several orders keys each order's Fakturoid payment by its source as well
  (`<fact>/<source>/<order>`, both url-encoded), so two orders of one local id from two sources get two payments; a
  payment 0.1.10 posted under `<fact>:<order>` is found again on a retry and not posted twice, and never taken for
  another order's payment when a local id holds a colon. These refs are stored apart from single-order fact ids
  (reference type `payment_allocation`), so no fact id, whatever it holds, can be taken for one.
- What sits under a 0.1.10 split ref `<fact>:<order>` (its reference, or its intent on the invoice) is taken as the
  capture's only when its event, or the intent's aFina Finance payment, is the capture's: a split payment of Finance
  replayed under another event id is met again instead of reviewed, and a single-order fact `<fact>:<order>` never
  takes a split payment's (nor the reverse). Anything unproven is `POSSIBLE_DUPLICATE_PAYMENT`, never a second
  payment. Payment intents keep their opening event (`fakturoid_payment_intents.event_id`).
- A refund of several orders keys each order `<fact>/<source>/<order>` (both url-encoded), stored and keyed apart
  from single-order refs (`fakturoid_refunds.split`); a refund handled under the 0.1.13 key `<fact>:<source>:<order>`
  is met again under its row, and a row of another refund under either ref is the new review
  `POSSIBLE_DUPLICATE_REFUND`.
- The correction deadline of a refund under review is dropped only once a person closes its review item, not while
  the item is missing (the process stopped before raising it) or only an earlier refund's item of the order is closed:
  the refund's row keeps the id of the item it raised (`fakturoid_refunds.review_id`).
- The deadline of a tax document for a received payment follows the account's country and the day of receipt:
  CZ 15 days; SK 15 days or the end of the month of receipt, whichever is later, before 2027, 15 days from
  2027-01-01 and 10 days from 2030-07-01; none elsewhere. A deadline alert closes by itself once the tax document
  is recorded; `advance.document_deadlines` overrides it per
  country. Deadline alerts apply to business buyers only unless `advance.deadline_alerts` is `all`. The legal basis
  of each rule is in `docs/legal-basis.md`. `advance.document_days`, added earlier in this release, is removed
  and ignored: set `advance.document_deadlines`, e.g. `['CZ' => ['days' => 10]]`, instead.
- Dates read from Fakturoid and given to commands are checked as real calendar days (`2026-02-30` is refused).
- No tax document is issued automatically after its deadline: the job checks it again right before the POST, the row
  is overdue with `ADVANCE_DOCUMENT_OVERDUE`, and `fakturoid:advances --issue-late=<payment id> --reason=…` issues it
  once (column `late_issue_at`).
- The final invoice waits on a review while a payment differs from its capture or a `PAYMENT_CHANGED` /
  `PAYMENT_REMOVED` is open; a final invoice found after a lost answer is compared with the tax documents sent, and
  a comparison cut short after recording runs on the next attempt (`advances_checked_at` in the intent's terms).
  The job `fakturoid.final` parks on open reviews instead of retrying until its attempts run out; the hourly
  `fakturoid:advances` queues it again once they are closed.
- A removed payment that comes back in Fakturoid is recorded again and its `PAYMENT_REMOVED` closed, or is
  `PAYMENT_CHANGED` when its values differ.
- The poller's index queues a fresh read of a proforma whose payment amount or day changed or whose captured payment
  is gone, and does not mark it synced before that read.
- `tax.allowed_rates.CZ` is `0`, `12` and `21`: the 10 % rate was abolished on 2024-01-01 (LB-CZ-VAT-RATES). A site
  whose `fakturoid.vat_rate` mappings still name `10` gets `MAPPING_INVALID` until it sets `tax.allowed_rates` itself.
- A captured bank payment is never bound to a payment intent or adopted by a gateway capture.
- `FakeFakturoid` serves the authorization code flow (`/oauth`, `oauth/token` with `authorization_code` and
  `refresh_token`, `oauth/revoke`) instead of client credentials, with a seeded refresh grant, `revokeGrants()` and
  the fault `grantRevoked()`. `FakeClientCredentials` is now `FakeRefreshTokens`.
- The OAuth connect moved onto the aFina kernel (FK02b). For a site that ran 0.1.1 to 0.1.3:
  - the redirect URL is now aFina's, `…/modules/<md5 of "aFina">/oauth/callback`: change it in the Fakturoid OAuth
    app (the connection's card and `fakturoid:doctor` show it);
  - a stored authorization is not taken over: the kernel keys a grant to its client by another hash, so the
    connection goes to `pending_auth` at its next check and waits, sending nothing, until it is connected again.
- `TokenProvider` has `refused($token)`, called when Fakturoid answers 401 for the token handed out after
  `invalidate()`. `FakeFakturoid` refuses a `localhost` redirect URL and has the fault `unauthorized()` (401 on an
  API call). `fakturoid:doctor` warns about a `localhost` redirect URL.
- `composer.json` requires aFina `^0.1.7` (or `dev-main` for a path checkout); on an older kernel the provider
  leaves the Fakturoid kind out and logs a warning instead of failing to load it.
- A 429 from Fakturoid's token endpoint is `RateLimited` (the package's default wait of 60 s, as the kernel does not
  pass `Retry-After` on), not an outage; a 5xx stays `Transient`.

### Removed

- The package's own OAuth code: `Auth\Authorization`, `Auth\AuthorizationCodeTokens`, `Auth\OAuthEndpoint`,
  `Auth\OAuthGrant` and `Auth\OAuthStates`, the module **Modules → aFinaFakturoid** (`Manager\ConnectController`,
  `ManagerGate`, `ManagerUrls`, `routes/manager.php`) with its Connect page and callback, and its `oauth_*`
  messages. The table `fakturoid_oauth_states` is dropped by a migration; aFina keeps the states.
