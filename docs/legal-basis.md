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
- **Used in:** `Advances::DEADLINES['CZ']`, `Advances::dueOn()`, `Advances::deadline()`,
  `advance.document_deadlines` (config), `AdvanceDeadlines` (DUE and OVERDUE alerts), README "Tax documents",
  `docs/fakturoid-api-notes.md` (deadline of a tax document)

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

### LB-CZ-VAT-DUZP: date of taxable supply of the final invoice (unverified)

- **Jurisdiction:** CZ
- **Act:** Zákon č. 235/2004 Sb., o dani z přidané hodnoty (ZDPH)
- **Provision:** candidate § 21 (unverified; the ID names no paragraph, so it stays when this is verified)
- **Summary:** the taxable supply happens on the day the goods are delivered or the service is provided, not on the
  day an invoice is issued. The final invoice that settles the tax documents therefore carries the day of supply
  given by its trigger and is refused when that day is unknown. It is never taken from today.
- **Version relied on:** as in force on 2026-12-08 (not checked)
- **Checked:** not yet
- **Source:** https://e-sbirka.gov.cz/sb/2004/235
- **Used in:** `FinalInvoices::settle()` (`TAXABLE_DATE_UNKNOWN`), `fakturoid:final-invoice --supplied-on`,
  `InvoiceDelivery` (`on_status`, the event's day), `ProformaExporter::finalDraft()`

### LB-CZ-VAT-RATES: Czech VAT rates (unverified)

- **Jurisdiction:** CZ
- **Act:** Zákon č. 235/2004 Sb., o dani z přidané hodnoty (ZDPH), as amended by zákon č. 349/2023 Sb.
- **Provision:** candidate § 47 (unverified)
- **Summary:** the basic rate is 21 % and the single reduced rate is 12 % from 2024-01-01. 0 % stands for exempt
  or reverse-charge lines.
- **Version relied on:** in force from 2024-01-01 (not checked)
- **Checked:** not yet
- **Source:** https://e-sbirka.gov.cz/sb/2004/235
- **Used in:** `tax.allowed_rates.CZ` (config)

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
- **Scheduled change:** zákon č. 385/2025 Z. z. changes the period to 10 days and drops the month-end alternative
  from 2030-07-01 (https://static.slov-lex.sk/static/SK/ZZ/2025/385/20300701.print.html). This change is not
  applied yet.
- **Version relied on:** consolidated text in force from 2026-01-01 (§ 73 as rewritten by zákon č. 102/2024 Z. z.)
- **Checked:** 2026-12-08
- **Source:** https://www.slov-lex.sk/static/pdf/2004/222/ZZ_2004_222_20260101.pdf
- **Used in:** `Advances::DEADLINES['SK']`, `Advances::dueOn()`, `Advances::deadline()`,
  `advance.document_deadlines` (config), `AdvanceDeadlines`, README "Tax documents",
  `docs/fakturoid-api-notes.md` (deadline of a tax document)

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

### LB-SK-VAT-RATES: Slovak VAT rates (unverified)

- **Jurisdiction:** SK
- **Act:** Zákon č. 222/2004 Z. z., o dani z pridanej hodnoty, as amended by zákon č. 278/2024 Z. z.
- **Provision:** candidate § 27 (unverified)
- **Summary:** the basic rate is 23 % and the reduced rates are 19 % and 5 % from 2025-01-01. 0 % stands for
  exempt or reverse-charge lines.
- **Version relied on:** in force from 2025-01-01 (not checked)
- **Checked:** not yet
- **Source:** https://www.slov-lex.sk/static/pdf/2004/222/ZZ_2004_222_20260101.pdf
- **Used in:** `tax.allowed_rates.SK` (config)

## Owner questions

1. LB-CZ-VAT-DUZP: confirm the provision for the date of taxable supply of the final invoice.
2. LB-CZ-VAT-RATES: confirm § 47 ZDPH. `tax.allowed_rates.CZ` still lists `10`, which the 2024 change removed.
   Should it stay, for documents dated before 2024, or go?
3. LB-SK-VAT-RATES: confirm § 27 of zákon č. 222/2004 Z. z. and the rates from 2025-01-01.
4. Slovakia: should a Slovak VAT payer get a default advance scenario (LB-SK-VAT-19-4)? Until then Slovak
   accounts issue no proformas under a VAT payer's default; the deadline rule above applies once a scenario is set.
5. LB-SK-VAT-73-1B: who switches the rule to 10 days on 2030-07-01? A dated rule in code, or an owner card then?
