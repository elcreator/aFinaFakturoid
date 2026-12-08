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
  `advance.deadline_alerts` (config), `Buyer::isBusiness()`, README "Tax documents" and "Deadlines"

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
  `TaxDocumentJob` (never issues after the deadline), `fakturoid:advances --issue-late`, README "Tax documents" and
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
  reports the refund or the cancellation, and does not alert on the deadline.
- **Version relied on:** consolidated text in force from 2026-01-01 to 2026-12-31
- **Checked:** 2026-12-08
- **Source:** official text https://e-sbirka.gov.cz/sb/2004/235; the wording was read on the mirror
  https://www.zakonyprolidi.cz/cs/2004-235 (version in force 2026-01-01 to 2026-12-31)
- **Used in:** `Corrections` (one correction per invoice), `Refunds::handle()` (a VAT payer's refund),
  `Cancellations` (an unpaid invoice of a cancelled order), `invoice.cancel_mode` (config), `fakturoid:refund`

### LB-CZ-VAT-42-3: the day of a correction

- **Jurisdiction:** CZ
- **Act:** Zákon č. 235/2004 Sb., o dani z přidané hodnoty (ZDPH)
- **Provision:** § 42 odst. 3 písm. a)
- **Quote:** the correction is treated as a taxable supply made „dnem, kdy nastaly skutečnosti rozhodné pro provedení
  opravy základu daně,“
- **Effect in the package:** a correction's `taxable_fulfillment_due` is the day of the refund (`refunded_at` in
  `fakturoid.timezone`, or `--refunded-on`), or the day of the order's cancellation event; never the invoice's day.
  Today is used only when the cancellation event's time is not readable.
- **Version relied on:** consolidated text in force from 2026-01-01 to 2026-12-31
- **Checked:** 2026-12-08
- **Source:** official text https://e-sbirka.gov.cz/sb/2004/235; the wording was read on the mirror
  https://www.zakonyprolidi.cz/cs/2004-235 (version in force 2026-01-01 to 2026-12-31)
- **Used in:** `Corrections::issue()`, `Refund::day()`, `InvoiceDelivery::cancelled()`, `fakturoid:refund --refunded-on`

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

### LB-CZ-VAT-NON-PAYER: a non-payer's invoice is not a tax document (partly unverified)

- **Jurisdiction:** CZ
- **Act:** Zákon č. 235/2004 Sb., o dani z přidané hodnoty (ZDPH)
- **Provision:** § 26 odst. 1; § 28 odst. 1
- **Quote:** „Daňovým dokladem je písemnost, která splňuje podmínky stanovené v tomto zákoně.“ (§ 26 odst. 1);
  „Plátce je povinen vystavit daňový doklad v případě“ (§ 28 odst. 1).
- **Summary:** only a payer must issue tax documents, so a non-payer issues no corrective tax document under § 42
  and § 45, and Fakturoid offers corrections to VAT payers only. The package cancels a non-payer's invoice that is
  refunded in full or whose order is cancelled unpaid, and asks a person about a partial refund. **Unverified:**
  that cancelling (rather than another accounting document) is the right way for a non-payer is an accounting
  question that has not been checked against the accounting rules.
- **Version relied on:** consolidated text in force from 2026-01-01 to 2026-12-31
- **Checked:** 2026-12-08 (the quotes); the conclusion is unverified
- **Source:** official text https://e-sbirka.gov.cz/sb/2004/235; the wording was read on the mirror
  https://www.zakonyprolidi.cz/cs/2004-235 (version in force 2026-01-01 to 2026-12-31)
- **Used in:** `Refunds::handle()` (`PARTIAL_REFUND_NON_VAT`), `Cancellations` (cancel of a non-payer's invoice)

### LB-CZ-ACC-NO-DELETE: issued documents are not deleted (unverified)

- **Jurisdiction:** CZ
- **Act:** Zákon č. 563/1991 Sb., o účetnictví (candidate)
- **Provision:** not identified; **unverified**
- **Summary:** an issued accounting document is corrected or cancelled, never deleted, and its number stays used.
  The package never deletes a Fakturoid document or one of its own payments; a cancelled order cancels or corrects.
  Fakturoid's own rule that deleting releases the number (A.23) is followed either way.
- **Checked:** not checked
- **Used in:** `Cancellations` (cancel through `fire.json`, never `DELETE`), `PaymentIntents` (a removed payment is a
  review, not something the package does)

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
  README "Tax documents" and "Deadlines", `docs/fakturoid-api-notes.md` (deadline of a tax document)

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
  README "Tax documents" and "Deadlines", `docs/fakturoid-api-notes.md` (deadline of a tax document)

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
  README "Tax documents" and "Deadlines", `docs/fakturoid-api-notes.md` (deadline of a tax document)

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
- **Summary:** a refund or a cancelled order of a Slovak VAT payer also corrects, and the package issues the same
  Fakturoid correction for it, with the Czech day (LB-CZ-VAT-42-3) and reason (LB-CZ-VAT-45-1) by default.
  **Unverified:** the particulars of the Slovak corrective invoice (candidate § 71) and its deadline (candidate
  § 73) have not been read, so whether those defaults fit is an open decision.
- **Version relied on:** consolidated text in force from 2026-01-01 to 2026-12-31 (the HTML text is informative,
  the PDF is binding)
- **Checked:** 2026-12-08 (§ 25 ods. 1); § 71 and § 73 for corrections unverified
- **Source:** https://static.slov-lex.sk/static/SK/ZZ/2004/222/20260101.html
- **Used in:** `Corrections` (Slovak accounts too)

## Owner questions

1. Slovakia: should a Slovak VAT payer get a default advance scenario (LB-SK-VAT-19-4)? Until then Slovak
   accounts issue no proformas under a VAT payer's default; the deadline rules above apply once a scenario is set.
2. Czech corrections (LB-CZ-VAT-42): the 15 days to issue a correction run from the refund. A refund parked until
   its invoice exists, or a review raised instead of a correction, can pass that deadline. Should the package alert
   on such refunds, as it does on advance deadlines?
3. A non-VAT payer (LB-CZ-VAT-NON-PAYER): is cancelling the whole invoice the right answer to a full refund or a
   cancelled order, and what should a partial refund produce (today a review)?
4. Slovakia (LB-SK-VAT-25-1): which particulars and deadline does a Slovak corrective invoice have (candidates
   § 71 and § 73), and does Fakturoid's correction meet them?
5. LB-CZ-ACC-NO-DELETE: which provision of the accounting act forbids deleting an issued document?
