# Legal basis

Every rule or constant the package takes from a law has one entry here. Code, config comments and docs that depend
on it name the entry's ID, so `grep -rn LB-CZ-VAT-28-8` finds every dependent place when the law changes.

An entry marked **unverified** names a provision that has not been checked against the official text yet. That
provision is a candidate only, and the entry is listed under [Owner questions](#owner-questions). Entries marked
**information** record an option or a special case the package does not implement. Earlier constants of the
package that are not listed here will be covered by a later backfill.

## Czech Republic

### LB-CZ-VAT-28-1D: who must document a received payment

- **Jurisdiction:** CZ
- **Act:** Zákon č. 235/2004 Sb., o dani z přidané hodnoty (ZDPH)
- **Provision:** § 28 odst. 1 písm. d); scope § 28 odst. 2
- **Summary:** a VAT payer (plátce) must issue a tax document for a payment received before the supply when the
  duty to declare VAT arose on receipt. In the ordinary domestic case the duty covers supplies to a taxable person
  or to a non-taxable legal person. Advances from consumers are generally not covered. A non-payer has no such
  duty in the domestic case. § 28 odst. 3 adds duties for taxable persons in some cross-border cases, which the
  package does not handle.
- **Version relied on:** consolidated text in force in 2026
- **Checked:** 2026-12-08
- **Source:** https://e-sbirka.gov.cz/sb/2004/235
- **Used in:** `Advances::statusFor()` (`not_required` for a non-payer), `Advances::alerts()`,
  `advance.deadline_alerts` (config), `Buyer::isBusiness()`, docs/invoicing.md "Tax documents" and "Deadlines"

### LB-CZ-VAT-28-8: deadline of a tax document for a received payment

- **Jurisdiction:** CZ
- **Act:** Zákon č. 235/2004 Sb., o dani z přidané hodnoty (ZDPH)
- **Provision:** § 28 odst. 8
- **Quote:** „Daňový doklad musí být vystaven do 15 dnů ode dne, kdy vznikla povinnost přiznat daň, nebo přiznat
  plnění.“
- **Counting:** 15 calendar days. The day of receipt starts the period and is not counted, so a payment received
  on 10 March is due on 25 March. No weekend extension is assumed.
- **Version relied on:** consolidated text in force in 2026
- **Checked:** 2026-12-08
- **Source:** https://e-sbirka.gov.cz/sb/2004/235
- **Used in:** `Advances::DEADLINES['CZ']`, `Advances::dueOn()`, `Advances::deadline()`, `Advances::late()`,
  `advance.document_deadlines` (config), `AdvanceDeadlines` (DUE and OVERDUE alerts, no retry after the deadline),
  `TaxDocumentJob` (never issues after the deadline), `fakturoid:advances --issue-late`, docs/invoicing.md "Tax documents" and
  "Deadlines", `docs/fakturoid-api-notes.md` (deadline of a tax document)

### LB-CZ-VAT-20A-2: VAT on a payment received before the supply

- **Jurisdiction:** CZ
- **Act:** Zákon č. 235/2004 Sb., o dani z přidané hodnoty (ZDPH)
- **Provision:** § 20a odst. 2
- **Summary:** VAT on a payment received before the taxable supply is declared on the day the payment is received.
  There is no such duty when the supply is not sufficiently certain on that day. Each payment on a proforma, a
  partial one too, therefore gets its own tax document dated by that payment, and its deadline (LB-CZ-VAT-28-8)
  runs from that day.
- **Version relied on:** consolidated text in force in 2026
- **Checked:** 2026-12-08
- **Source:** https://e-sbirka.gov.cz/sb/2004/235
- **Used in:** advance scenario `tax_document`, the default for a Czech VAT payer (`AdvanceScenario`, backfill);
  `TaxDocumentJob` (one tax document per payment); `CaptureRecorder` (queues it); `docs/fakturoid-api-notes.md`
  (Slovak advance rules)

### LB-CZ-VAT-31B: summary tax document (information)

- **Jurisdiction:** CZ
- **Act:** Zákon č. 235/2004 Sb., o dani z přidané hodnoty (ZDPH)
- **Provision:** § 31b odst. 1 písm. b) and odst. 2; also § 31a (payment schedule as a tax document)
- **Summary:** one summary tax document may cover a taxable supply and the advances received for it from the same
  customer in the calendar month of the supply. It is due 15 days after the end of that month, and each payment's
  details are shown separately. This is not a general permission to combine advances alone.
- **Version relied on:** consolidated text in force in 2026
- **Checked:** 2026-12-08
- **Source:** https://e-sbirka.gov.cz/sb/2004/235
- **Used in:** nothing. The package issues one tax document per payment, which is always allowed. A shop that uses
  summary documents sets `advance.scenario` to `manual` or overrides the deadline.

### LB-CZ-VAT-28-9: month-end deadline in cross-border cases (information)

- **Jurisdiction:** CZ
- **Act:** Zákon č. 235/2004 Sb., o dani z přidané hodnoty (ZDPH)
- **Provision:** § 28 odst. 9 (písm. d) for advances)
- **Summary:** for specified cross-border supplies the tax document is due 15 days after the end of the month.
- **Version relied on:** consolidated text in force in 2026
- **Checked:** 2026-12-08
- **Source:** https://e-sbirka.gov.cz/sb/2004/235
- **Used in:** nothing. The built-in Czech rule is the domestic one (LB-CZ-VAT-28-8).

### LB-CZ-VAT-21: date of taxable supply of the final invoice

- **Jurisdiction:** CZ
- **Act:** Zákon č. 235/2004 Sb., o dani z přidané hodnoty (ZDPH)
- **Provision:** § 21 odst. 1, 3, 7 and 8
- **Quote and summary:**
  - Goods, § 21 odst. 1: the supply is made „dnem dodání tohoto zboží“.
  - Services, § 21 odst. 3: „dnem jejího poskytnutí“ or „dnem vystavení daňového dokladu“, whichever is
    earlier. A document for a received payment does not count here.
  - Partial supplies, § 21 odst. 7: „dnem uvedeným ve smlouvě“.
  - Supplies lasting over 12 months, § 21 odst. 8: in some cases the last day of each calendar year after the one in
    which the supply began, with exceptions. It does not set every subscription's date at year end.
- **Effect in the package:** the final invoice that settles the tax documents carries the day of supply its trigger
  gives (the supply event's day, the operator's `--supplied-on`, or the last payment's day) and is refused when that
  day is unknown. It is never taken from today. A payment is not a supply: its own tax document follows
  LB-CZ-VAT-20A-2.
- **Version relied on:** consolidated text in force from 2026-01-01 to 2026-12-31
- **Checked:** 2026-12-08
- **Source:** https://e-sbirka.gov.cz/sb/2004/235
- **Used in:** `FinalInvoices::settle()` (`TAXABLE_DATE_UNKNOWN`), `fakturoid:final-invoice --supplied-on`,
  `InvoiceDelivery` (`on_status`, the event's day), `ProformaExporter::finalDraft()`

### LB-CZ-VAT-RATES: Czech VAT rates

- **Jurisdiction:** CZ
- **Act:** Zákon č. 235/2004 Sb., o dani z přidané hodnoty (ZDPH)
- **Provision:** § 47 odst. 1
- **Quote:** „základní sazba daně ve výši 21 %“ and „snížená sazba daně ve výši 12 %“
- **Change relied on:** zákon č. 349/2023 Sb., část 36, čl. LX, body 5–6, in force from 2024-01-01, turned the
  15 % reduced rate into 12 % and abolished the second reduced rate of 10 %. A historical transaction may still fall
  under earlier rules by the transitional provisions; a site that needs 10 % for such a document sets it itself.
- **Effect in the package:** `tax.allowed_rates.CZ` is exactly `0`, `12` and `21`. `0` stands for exempt or
  reverse-charge lines.
- **Version relied on:** consolidated text in force in 2026
- **Checked:** 2026-12-08
- **Source:** https://e-sbirka.gov.cz/sb/2004/235; https://www.zakonyprolidi.cz/cs/2023-349#cast36
- **Used in:** `tax.allowed_rates.CZ` (config), `ConfigTest`

### LB-CZ-VAT-42: correction of the tax base after a refund or a cancellation

- **Jurisdiction:** CZ
- **Act:** Zákon č. 235/2004 Sb., o dani z přidané hodnoty (ZDPH)
- **Provision:** § 42 odst. 1 písm. a), odst. 4 and odst. 5
- **Quote:** odst. 1: the payer corrects the tax base when „ode dne uskutečnění zdanitelného plnění nastala
  skutečnost, na základě které dojde ke změně základu daně,“ (písm. a). Odst. 5: „Plátce je povinen vystavit
  opravný daňový doklad“ … „do 15 dnů ode dne uvedeného v odstavci 3.“
- **Summary:** odst. 4 makes the correction a corrective tax document (opravný daňový doklad), or a record in the
  payer's evidence in the cases it lists. A VAT payer's invoice is therefore never cancelled or deleted after a
  refund or a cancelled order: Fakturoid's correction (`document_type: correction`) takes back the refunded part,
  or the whole invoice. The 15 days run from the day of LB-CZ-VAT-42-3. The package issues the correction when aFina
  reports the refund or the cancellation; a cancellation first waits for an open payment of the order to end, at
  most `orders.cancel_payment_wait_days` (10 days by default, the package's choice inside the 15), then a person is
  asked (`CANCEL_PAYMENT_UNSETTLED`). A refund still to be corrected (parked, or under a review) is alerted
  before and after the deadline (`RefundDeadlines`, business buyers by default; owner default 2026-12-08).
- **Version relied on:** consolidated text in force from 2026-01-01 to 2026-12-31
- **Checked:** 2026-12-08
- **Source:** official text https://e-sbirka.gov.cz/sb/2004/235; the wording was read on the mirror
  https://www.zakonyprolidi.cz/cs/2004-235 (version in force 2026-01-01 to 2026-12-31)
- **Used in:** `Corrections` (one correction per invoice), `Refunds::handle()` (a VAT payer's refund),
  `RefundDeadlines::DEADLINES['CZ']` (15 days from the refund),
  `Cancellations` (an unpaid invoice of a cancelled order), `invoice.cancel_mode` (config),
  `CancellationWaits` and `orders.cancel_payment_wait_days` (the wait before that correction), `fakturoid:refund`

### LB-CZ-VAT-42-3: the day of a correction

- **Jurisdiction:** CZ
- **Act:** Zákon č. 235/2004 Sb., o dani z přidané hodnoty (ZDPH)
- **Provision:** § 42 odst. 3 písm. a)
- **Quote:** the correction is treated as a taxable supply made „dnem, kdy nastaly skutečnosti rozhodné pro provedení
  opravy základu daně,“
- **Effect in the package:** a correction's `taxable_fulfillment_due` is the day of the refund (`refunded_at` in
  `fakturoid.timezone`, or `--refunded-on`), or the day the order's status changed to a cancelled one (as aFina recorded it), also when a later
  event carries it out; never the invoice's day. A cancellation whose day is not known is left to a person
  (`CANCEL_UNCONFIRMED`); one already sent to Fakturoid is finished under the day it was sent. A Slovak correction keeps the original
  supply date instead (LB-SK-VAT-74-3C).
- **Version relied on:** consolidated text in force from 2026-01-01 to 2026-12-31
- **Checked:** 2026-12-08
- **Source:** official text https://e-sbirka.gov.cz/sb/2004/235; the wording was read on the mirror
  https://www.zakonyprolidi.cz/cs/2004-235 (version in force 2026-01-01 to 2026-12-31)
- **Used in:** `Corrections::issue()`, `Refund::day()`, `CancellationOrigins`, `InvoiceDelivery::cancelled()`, `fakturoid:refund --refunded-on`

### LB-CZ-VAT-45-1: particulars of a corrective tax document

- **Jurisdiction:** CZ
- **Act:** Zákon č. 235/2004 Sb., o dani z přidané hodnoty (ZDPH)
- **Provision:** § 45 odst. 1 písm. a) to k)
- **Quote and summary:** the corrective tax document carries, among others, „důvod opravy,“ (písm. g) and „den uvedený
  v § 42 odst. 3.“ (písm. k), besides the parties, its number, the corrected document's number and the differences
  of the tax base and the tax. Fakturoid prints the parties, the numbers and the differences; the package sends the
  reason as the correction's `note` and the day as its `taxable_fulfillment_due`.
- **Version relied on:** consolidated text in force from 2026-01-01 to 2026-12-31
- **Checked:** 2026-12-08
- **Source:** official text https://e-sbirka.gov.cz/sb/2004/235; the wording was read on the mirror
  https://www.zakonyprolidi.cz/cs/2004-235 (version in force 2026-01-01 to 2026-12-31)
- **Used in:** `refunds.reason` and `orders.cancel_reason` (config), `Corrections::issue()`, lang keys
  `correction_reason_refund` and `correction_reason_cancel`

### LB-CZ-VAT-NON-PAYER: a non-payer's invoice is not a tax document; its follow-up documents

- **Jurisdiction:** CZ
- **Acts:** Zákon č. 235/2004 Sb., o dani z přidané hodnoty (ZDPH); zákon č. 563/1991 Sb., o účetnictví; zákon
  č. 586/1992 Sb., o daních z příjmů (ZDP)
- **Provisions:** ZDPH § 26 odst. 1, § 28 odst. 1; zákon o účetnictví § 11 odst. 1 písm. a) až f) and odst. 2;
  ZDP § 7b odst. 1 písm. a) and b), odst. 5
- **Quote:** „Daňovým dokladem je písemnost, která splňuje podmínky stanovené v tomto zákoně.“ (ZDPH § 26 odst. 1);
  „Plátce je povinen vystavit daňový doklad v případě“ (ZDPH § 28 odst. 1); „Poplatník je povinen uschovávat daňovou
  evidenci za všechna zdaňovací období, pro která neuplynula lhůta pro stanovení daně.“ (ZDP § 7b odst. 5)
- **Summary:** only a payer must issue tax documents, so a non-payer issues no corrective tax document under § 42
  and § 45. The original invoice stays, and the change is documented by a follow-up document. For a full
  cancellation or refund, that is a document for the whole amount, which may be called storno or dobropis. For a partial
  refund, it is a document for just that amount and the reason. An accounting entity follows § 11 odst. 1 and 2 (the
  contents of an accounting document, made without undue delay). For a non-payer keeping tax records, § 7b ZDP
  prescribes no form; linking the documents and the money supports the records. The package cancels the whole
  invoice in Fakturoid (its storno) and issues a correction for a partial refund. Fakturoid may offer corrections to
  VAT payers only (A.18, unverified); then the partial refund is `PARTIAL_REFUND_NON_VAT` and a person issues the
  document.
- **Version relied on:** ZDPH and zákon o účetnictví in force from 2026-01-01; ZDP in force from 2026-08-01
- **Checked:** 2026-12-08
- **Source:** https://www.zakonyprolidi.cz/cs/2004-235; https://www.zakonyprolidi.cz/cs/1991-563#p11;
  https://www.zakonyprolidi.cz/cs/1992-586#p7b
- **Used in:** `Refunds::correct()` (cancel of a full refund, correction of a partial one, `PARTIAL_REFUND_NON_VAT`),
  `Cancellations` (cancel of a non-payer's unpaid invoice)

### LB-CZ-ACC-NO-DELETE: issued documents are kept and corrected, not deleted

- **Jurisdiction:** CZ
- **Act:** Zákon č. 563/1991 Sb., o účetnictví
- **Provision:** § 31 odst. 1 and odst. 2 písm. b) (retention); § 35 odst. 2 and 3 (corrections)
- **Quote and summary:** accounting documents are kept for five years from the end of the accounting period they
  concern (§ 31; longer in the cases of § 32). A wrong record is corrected without undue delay (§ 35 odst. 2). The
  correction must show the person, the time and „jak obsah opravovaného účetního záznamu před opravou, tak jeho obsah
  po opravě.“ (§ 35 odst. 3). There is no literal "do not delete" sentence; deleting an issued document would lose
  the content before the correction. § 33a (provability, signature records) is not the correction rule.
- **Effect in the package:** a Fakturoid document is never deleted; a cancelled order cancels or corrects it, and
  the package never deletes its own payments. Fakturoid's own rule that deleting releases the number (A.23) points
  the same way.
- **Version relied on:** consolidated text in force from 2026-01-01
- **Checked:** 2026-12-08
- **Source:** https://www.zakonyprolidi.cz/cs/1991-563#p31; https://www.zakonyprolidi.cz/cs/1991-563#p35
- **Used in:** `Cancellations` (cancel through `fire.json`, never `DELETE`), `PaymentIntents` (a removed payment is a
  review, not something the package does)

### LB-CZ-VAT-35: retention of issued tax documents (information)

- **Jurisdiction:** CZ
- **Act:** Zákon č. 235/2004 Sb., o dani z přidané hodnoty (ZDPH)
- **Provision:** § 35 odst. 1 písm. a) and odst. 2
- **Summary:** issued tax documents are kept for 10 years from the end of the tax period of the supply. This does not
  make a non-payer's invoice a tax document. Fakturoid keeps the documents; the package only never deletes them
  (LB-CZ-ACC-NO-DELETE) and keeps their originals in aFina's legal documents.
- **Version relied on:** consolidated text in force from 2026-01-01
- **Checked:** 2026-12-08
- **Source:** https://www.zakonyprolidi.cz/cs/2004-235#p35
- **Used in:** nothing beyond LB-CZ-ACC-NO-DELETE; retention of K44 originals is the kernel's

## Slovakia

### LB-SK-VAT-72: who must invoice a received payment

- **Jurisdiction:** SK
- **Act:** Zákon č. 222/2004 Z. z., o dani z pridanej hodnoty
- **Provision:** § 72 (ods. 1 písm. a) for domestic supplies); exemptions in § 72 ods. 8
- **Summary:** the invoice duty for a payment received before the supply covers domestic supplies to taxable
  persons and to non-taxable legal persons. Advances from consumers are generally not covered. Exempt supplies
  under §§ 28–42 need no invoice. Taxable non-payers have duties in some cross-border cases, which the package does
  not handle.
- **Version relied on:** consolidated text in force from 2026-01-01
- **Checked:** 2026-12-08
- **Source:** https://www.slov-lex.sk/static/pdf/2004/222/ZZ_2004_222_20260101.pdf
- **Used in:** `Advances::alerts()`, `advance.deadline_alerts` (config), `Buyer::isBusiness()`,
  `Advances::statusFor()` (`not_required` for a non-payer)

### LB-SK-VAT-73-1B: deadline of an invoice for a received payment

- **Jurisdiction:** SK
- **Act:** Zákon č. 222/2004 Z. z., o dani z pridanej hodnoty
- **Provision:** § 73 ods. 1 písm. b)
- **Quote:** the invoice is made out within 15 days „odo dňa prijatia platby pred dodaním tovaru alebo služby alebo
  do konca kalendárneho mesiaca“
- **Counting:** either alternative is allowed, so the later one is the outer limit: 15 calendar days from the day
  after receipt, or the last day of the month of receipt. A payment received on 5 March is due on 31 March; one
  received on 25 March is due on 9 April. No weekend extension is assumed.
- **Applies in the package to:** payments received before 2027-01-01. Later ones follow LB-SK-VAT-85O-6, and from
  2030-07-01 LB-SK-VAT-73-2030.
- **Version relied on:** consolidated text in force from 2026-01-01 (§ 73 as rewritten by zákon č. 102/2024 Z. z.)
- **Checked:** 2026-12-08
- **Source:** https://www.slov-lex.sk/static/pdf/2004/222/ZZ_2004_222_20260101.pdf
- **Used in:** `Advances::DEADLINES['SK']`, `Advances::dueOn()`, `Advances::deadline()`, `Advances::late()`,
  `advance.document_deadlines` (config), `AdvanceDeadlines`, `TaxDocumentJob`, `fakturoid:advances --issue-late`,
  docs/invoicing.md "Tax documents" and "Deadlines", `docs/fakturoid-api-notes.md` (deadline of a tax document)

### LB-SK-VAT-85O-6: deadline in the transitional e-invoicing regime, 2027-01-01 to 2030-06-30

- **Jurisdiction:** SK
- **Act:** Zákon č. 222/2004 Z. z., o dani z pridanej hodnoty, as amended by zákon č. 385/2025 Z. z.
- **Provision:** § 85o ods. 6 (summary invoices: ods. 7)
- **Summary:** for the mandatory domestic e-invoices of the transitional regime (B2B under § 85o ods. 2–3), the
  invoice is made out generally within 15 days from the supply or from receipt of an advance. There is no month-end
  alternative.
- **Decision (owner, 2026-12-08):** outside that scope § 73 ods. 1 písm. b) still applies, but this earlier deadline
  is the safe choice, so the package uses it for every Slovak payment received from 2027-01-01 to 2030-06-30:
  `paid_on` + 15 days. A site may override it with `advance.document_deadlines`.
- **Version relied on:** consolidated text in force from 2027-01-01
- **Checked:** 2026-12-08
- **Source:** https://static.slov-lex.sk/static/SK/ZZ/2004/222/20270101.print.html
- **Used in:** `Advances::DEADLINES['SK']`, `Advances::dueOn()`, `Advances::deadline()`, `Advances::late()`,
  `advance.document_deadlines` (config), `AdvanceDeadlines`, `TaxDocumentJob`, `fakturoid:advances --issue-late`,
  docs/invoicing.md "Tax documents" and "Deadlines", `docs/fakturoid-api-notes.md` (deadline of a tax document)

### LB-SK-VAT-73-2030: 10-day deadline from 2030-07-01

- **Jurisdiction:** SK
- **Act:** Zákon č. 385/2025 Z. z., amending zákon č. 222/2004 Z. z.
- **Provision:** čl. I body 36–40 (amending § 73), in force from 2030-07-01
- **Summary:** the 15-day period of § 73 becomes 10 days and the month-end alternative is dropped. The package applies
  `paid_on` + 10 days to Slovak payments received from 2030-07-01. A site may override it with
  `advance.document_deadlines`.
- **Version relied on:** the published act and its commencement provision
- **Checked:** 2026-12-08
- **Source:** https://static.slov-lex.sk/static/SK/ZZ/2025/385/vyhlasene_znenie.print.html;
  https://static.slov-lex.sk/static/SK/ZZ/2025/385/20300701.print.html
- **Used in:** `Advances::DEADLINES['SK']`, `Advances::dueOn()`, `Advances::deadline()`, `Advances::late()`,
  `advance.document_deadlines` (config), `AdvanceDeadlines`, `TaxDocumentJob`, `fakturoid:advances --issue-late`,
  docs/invoicing.md "Tax documents" and "Deadlines", `docs/fakturoid-api-notes.md` (deadline of a tax document);
  `RefundDeadlines::DEADLINES['SK']` (corrections, month end + 10 days; the starting point is unverified)

### LB-SK-VAT-19-4: VAT on a payment received before the supply (information)

- **Jurisdiction:** SK
- **Act:** Zákon č. 222/2004 Z. z., o dani z pridanej hodnoty
- **Provision:** § 19 ods. 4
- **Summary:** for an ordinary domestic supply, VAT arises on receipt of a payment before delivery, to the extent
  received.
- **Version relied on:** consolidated text in force from 2026-01-01
- **Checked:** 2026-12-08
- **Source:** https://www.slov-lex.sk/static/pdf/2004/222/ZZ_2004_222_20260101.pdf
- **Used in:** nothing yet. A Slovak VAT payer gets no default advance scenario (`AdvanceScenario`, backfill).

### LB-SK-VAT-75-1: summary invoice for advances (information)

- **Jurisdiction:** SK
- **Act:** Zákon č. 222/2004 Z. z., o dani z pridanej hodnoty
- **Provision:** § 75 ods. 1
- **Summary:** one summary invoice may cover the advances of at most one calendar month, due 15 days after the end of
  that month. An advance and the delivery in the same month may share one summary invoice.
- **Version relied on:** consolidated text in force from 2026-01-01
- **Checked:** 2026-12-08
- **Source:** https://www.slov-lex.sk/static/pdf/2004/222/ZZ_2004_222_20260101.pdf
- **Used in:** nothing. The package documents each payment on its own.

### LB-SK-VAT-73-1D: month-end deadline for cross-border services (information)

- **Jurisdiction:** SK
- **Act:** Zákon č. 222/2004 Z. z., o dani z pridanej hodnoty
- **Provision:** § 73 ods. 1 písm. d)
- **Summary:** for a service with its place of supply in another member state under § 15 ods. 1, the invoice is
  due 15 days after the end of the month in which the service was supplied or the advance received.
- **Version relied on:** consolidated text in force from 2026-01-01
- **Checked:** 2026-12-08
- **Source:** https://www.slov-lex.sk/static/pdf/2004/222/ZZ_2004_222_20260101.pdf
- **Used in:** nothing. The built-in Slovak rule is the domestic one (LB-SK-VAT-73-1B).

### LB-SK-VAT-RATES: Slovak VAT rates

- **Jurisdiction:** SK
- **Act:** Zákon č. 222/2004 Z. z., o dani z pridanej hodnoty
- **Provision:** § 27 ods. 1 (basic rate 23 %), ods. 2 (reduced rate 19 %), ods. 3 (reduced rate 5 %)
- **Change relied on:** the 23 % basic rate comes from zákon č. 278/2024 Z. z., čl. VII, in force from 2025-01-01.
  The consolidated text in force from 2027-01-01 keeps the same rates.
- **Effect in the package:** `tax.allowed_rates.SK` is `0`, `5`, `19` and `23`. `0` stands for exempt or
  reverse-charge lines.
- **Version relied on:** consolidated texts in force from 2026-01-01 and from 2027-01-01
- **Checked:** 2026-12-08
- **Source:** https://www.slov-lex.sk/static/pdf/2004/222/ZZ_2004_222_20260101.pdf;
  https://static.slov-lex.sk/static/SK/ZZ/2004/222/20270101.print.html
- **Used in:** `tax.allowed_rates.SK` (config)

### LB-SK-VAT-19-2: date of supply of a service (information)

- **Jurisdiction:** SK
- **Act:** Zákon č. 222/2004 Z. z., o dani z pridanej hodnoty
- **Provision:** § 19 ods. 2; repeated and partial supplies § 19 ods. 3
- **Quote and summary:** „Daňová povinnosť vzniká dňom dodania služby“. A partial or repeated supply is generally
  treated as delivered „najneskôr posledným dňom obdobia“ to which its payment relates, with exceptions for periods
  over 12 months. An advance triggers VAT on receipt separately (LB-SK-VAT-19-4).
- **Version relied on:** consolidated text in force in 2026
- **Checked:** 2026-12-08
- **Source:** https://www.slov-lex.sk/static/pdf/2004/222/ZZ_2004_222_20260101.pdf
- **Used in:** nothing yet. A Slovak final invoice takes its date of supply from the same triggers as a Czech one.

### LB-SK-VAT-25-1: correction of the tax base (Slovakia)

- **Jurisdiction:** SK
- **Act:** Zákon č. 222/2004 Z. z., o dani z pridanej hodnoty
- **Provision:** § 25 ods. 1 písm. a) and b)
- **Quote:** the tax base is corrected „pri úplnom alebo čiastočnom zrušení dodávky tovaru alebo služby a pri úplnom
  alebo čiastočnom vrátení dodávky tovaru,“ (písm. a) and „pri znížení ceny tovaru alebo služby po vzniku daňovej
  povinnosti,“ (písm. b).
- **Summary:** a refund or a cancelled order of a Slovak VAT payer also corrects; the package issues a Fakturoid
  correction, a corrective invoice under LB-SK-VAT-71-2, dated as LB-SK-VAT-74-3C says, due by LB-SK-VAT-73-1E.
- **Version relied on:** consolidated text in force from 2026-01-01 to 2026-12-31 (the HTML text is informative,
  the PDF is binding)
- **Checked:** 2026-12-08
- **Source:** https://static.slov-lex.sk/static/SK/ZZ/2004/222/20260101.html
- **Used in:** `Corrections` (Slovak accounts too)

### LB-SK-VAT-71-2: a document changing an invoice is an invoice

- **Jurisdiction:** SK
- **Act:** Zákon č. 222/2004 Z. z., o dani z pridanej hodnoty
- **Provision:** § 71 ods. 2, first sentence
- **Quote:** „Za faktúru sa považuje aj každý doklad alebo oznámenie, ktoré mení pôvodnú faktúru a osobitne a
  jednoznačne sa na ňu vzťahuje.“ The second sentence sets apart the corrective document of § 25a (bad debts).
- **Effect in the package:** a Slovak correction is an invoice of its own: dated by its issue (`issued_on` today),
  its reason in `note`, `correction_id` naming the original.
- **Version relied on:** consolidated text in force from 2026-01-01
- **Checked:** 2026-12-08
- **Source:** https://www.slov-lex.sk/static/pdf/2004/222/ZZ_2004_222_20260101.pdf#page=113
- **Used in:** `Corrections::issue()`

### LB-SK-VAT-73-1E: deadline of a corrective invoice

- **Jurisdiction:** SK
- **Act:** Zákon č. 222/2004 Z. z., o dani z pridanej hodnoty
- **Provision:** § 73 ods. 1 písm. e)
- **Quote:** the invoice is made out within 15 days „od konca kalendárneho mesiaca, v ktorom nastala skutočnosť
  rozhodná pre vykonanie opravy základu dane podľa § 25 ods. 1.“
- **Counting:** 15 calendar days after the last day of the month of the refund: a refund on 20 December is due on
  15 January. The package takes the refund's day as the decisive fact.
- **Version relied on:** consolidated text in force from 2026-01-01
- **Checked:** 2026-12-08
- **Source:** https://www.slov-lex.sk/static/pdf/2004/222/ZZ_2004_222_20260101.pdf#page=115
- **Used in:** `RefundDeadlines::DEADLINES['SK']`, `RefundDeadlines::dueOn()`

### LB-SK-VAT-74-3C: particulars and date of a corrective invoice

- **Jurisdiction:** SK
- **Act:** Zákon č. 222/2004 Z. z., o dani z pridanej hodnoty
- **Provision:** § 74 ods. 3 písm. c); date of issue § 74 ods. 1 písm. e)
- **Quote:** a corrective invoice under § 71 ods. 2 may be simplified and contains „poradové číslo pôvodnej faktúry
  … a údaje, ktoré sa menia.“
- **Effect in the package:** the correction names the original (`correction_id`, which Fakturoid prints as its
  number), carries the changed lines, is dated by its actual issue and keeps the original supply date
  (`taxable_fulfillment_due` of the invoice); the reason goes in `note`. **Unverified:** whether every simplified
  corrective invoice must carry its date of issue under all applicable rules; the package sends it anyway.
- **Version relied on:** consolidated text in force from 2026-01-01
- **Checked:** 2026-12-08
- **Source:** https://www.slov-lex.sk/static/pdf/2004/222/ZZ_2004_222_20260101.pdf#page=116
- **Used in:** `Corrections::issue()` (Slovak `taxable_fulfillment_due`)

### LB-SK-VAT-85O-6C: corrections in the e-invoicing regime from 2027-01-01 (unverified)

- **Jurisdiction:** SK
- **Act:** Zákon č. 222/2004 Z. z., as amended by zákon č. 385/2025 Z. z.
- **Provision:** § 85o ods. 6 písm. c) — **unverified** for the exact text
- **Summary:** for the mandatory domestic e-invoices of 2027-01-01 to 2030-06-30, the period of a tax-base correction
  runs, as reported, from the end of the month of the corrective event. The package keeps month end + 15 days for
  Slovak refunds from 2027-01-01, dated by the refund's day like LB-SK-VAT-85O-6, and 10 days from 2030-07-01
  (LB-SK-VAT-73-2030; its starting point for corrections is also unverified).
- **Checked:** 2026-12-08 (the summary only)
- **Source:** https://static.slov-lex.sk/static/SK/ZZ/2004/222/20270101.print.html#paragraf-85o
- **Used in:** `RefundDeadlines::DEADLINES['SK']`

## Owner questions

1. Slovakia: should a Slovak VAT payer get a default advance scenario (LB-SK-VAT-19-4)? Until then Slovak
   accounts issue no proformas under a VAT payer's default; the deadline rules above apply once a scenario is set.
2. LB-SK-VAT-85O-6C: the exact text of § 85o ods. 6 písm. c), and from 2030-07-01 the starting point of the 10
   days for corrections (LB-SK-VAT-73-2030).

Owner defaults of 2026-12-08, until the owner decides otherwise: refunds still to be corrected raise deadline alerts
(business buyers only, as advances); a full refund of an invoice at several rates is corrected by taking back its
lines; a proforma hold (`PROFORMA_ORDER_CHANGED`) closes when the package cancels the proforma.
