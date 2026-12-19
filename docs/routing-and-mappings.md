# Routing, customers and mappings
## Next to other invoicing services

A shop can have several invoicing packages, for example this one and one for Zoho Books. aFina then gives each order to
one of them (its `document_issuers.rules`, see
[One invoicing service per order](https://github.com/elcreator/aFina/blob/main/docs/document-issuers.md)), and that
service issues every document of the order: proforma, tax document, invoice and final invoice. This needs the aFina
release that has document issuers (`DocumentIssuers`). With an older aFina, or when this is the only invoicing package,
nothing changes and nothing has to be set.

`document_issuers.rules` of aFina chooses the **service**, `routing.rules` below only the **connection** inside this
package. Fakturoid's provider id in aFina's rules is `fakturoid`.

- The order is fixed right before its first document, automatic or by hand (`fakturoid:invoice`, `fakturoid:proforma`,
  the manager, the MCP tools). Waiting for a full payment or for a status fixes nothing yet.
- **Another service's order:** its payments, refunds and cancellations end as skipped (`other_issuer` in the receipt),
  no request is sent to Fakturoid and no contact is created. By hand it is refused with `OTHER_ISSUER`. To move an order
  that has no document yet: `php artisan afina:documents:issuer <order> --to=fakturoid`.
- **An undecided order** waits with aFina's code (`ISSUER_NOT_CHOSEN`, `ISSUER_NO_COUNTRY`, `ISSUER_CONFLICT` and others)
  and goes on by itself after the decision.
- **Documents Fakturoid already has** are always finished here, whoever the order belongs to: a payment is posted on its
  invoice or proforma, a refund corrected, a cancellation followed. The follow-up document of a proforma is a new one: when
  the order is not Fakturoid's, the payment is posted without it. When the follow-up would be the final invoice
  (`final_on_payment`) and the order is undecided, the payment waits for the decision.
- **A payment of several orders:** only the shares of Fakturoid's orders are posted.

What Fakturoid tells aFina about an order, from local data only:

| Answer | When |
|---|---|
| yes | A connection takes the order, also one that is paused or needs a new connect (the order then waits for it), and when several connections fit |
| no | `routing.rules` leave no connection for it, or `orders.commerce_source` names another shop on every connection that fits |
| unclear | A malformed `routing.rules`, a rule or an earlier pin that names a missing or disabled connection, or a rule on a field the order does not have (a billing country, for example) when that rule would change the answer, also when a later rule or the connection no rule names fits |

Fakturoid has no legal duty of its own to issue, so it never claims an order ahead of the rules. It counts as having
documents of an order while there is an invoice, proforma or tax document that is not cancelled or deleted, or a creation
whose answer was lost.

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
- Orders no rule matches go to the one connection no rule names. A rule on a field the order does not have does not
  match it.
- A connection that cannot take orders right now (not connected yet, needs a new connect, paused) keeps its orders
  waiting (`ROUTING_NO_CONNECTION`); they are never sent to another account. Disabled connections do not count.
- An order no connection takes waits with the same code only when it is Fakturoid's; another service's is skipped. After a
  change of `routing.rules` or of the connections, orders nobody was chosen for are decided again within a minute
  (`fakturoid:poll`).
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
