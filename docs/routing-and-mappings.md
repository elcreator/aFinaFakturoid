# Routing, customers and mappings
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
