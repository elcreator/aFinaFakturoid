# Configuration reference

Every option of this package in one place. Details stay in the linked sections. Options of the aFina kernel
(queues, review digest, retention and so on) are in
[aFina's configuration reference](https://github.com/elcreator/aFina/blob/main/docs/configuration.md).

## Where options live

| Place | What goes there | Changed in |
|---|---|---|
| Connection fields | `label`, `account_slug`, `contact_email`, `vat_payer`, `plan` | The manager (aFina, Connections), `afina:connection:*` commands, agent tools, or the `config` of a connections file |
| Connection credentials | `client_id`, `client_secret` | The manager, the console (standard input), or an environment variable named by `credentials_env` |
| Package settings | Every key in the tables below | `core/custom/config/cms/settings/aFinaFakturoid.php` |
| Connection `overrides` | The same keys, for one connection only | The connection's `overrides` setting |
| Environment variables | Only `FAKTUROID_FAKE_STATE` (tests) | The process environment |

The package has no tab or form of its own in the manager. Its settings are files, and its connection fields are in
the manager's connection form.

## Precedence

1. The connection's `overrides`, key by key.
2. `core/custom/config/cms/settings/aFinaFakturoid.php`, key by key.
3. The defaults in `config/aFinaFakturoid.php`.

Nested arrays merge key by key, so overriding `http.timeout` keeps `http.reserve`. A list or a scalar replaces the
default whole. An `overrides` value is a PHP array under the connection setting `overrides`, for example
`'config' => ['overrides' => ['invoice' => ['due_days' => 30]]]` in a connections file.

Three keys are read for the whole site: `enabled`, `routing.rules` and `site`. Set them in the file only; an
`overrides` value for them is not used (`site` is read per connection in one place, so do not rely on it).

## When a change applies

- The settings file is read when the application boots. Restart queue workers and PHP-FPM after a change, and clear
  the configuration cache if your deployment keeps one.
- `overrides` and the connection fields are stored with the connection and read on each use. No restart is needed.
- Connection fields are checked when saved (see [What the check does](connection.md#what-the-check-does)).

## Connection fields

Details: [Connection](connection.md#connection).

| Field | Where | Values | Meaning |
|---|---|---|---|
| `label` | Connection form | text, optional | Name in the manager |
| `account_slug` | Connection form | lower-case letters, digits, dashes; required | The Fakturoid account, and the connection's account key |
| `contact_email` | Connection form | e-mail; required | Technical contact sent in the `User-Agent` |
| `vat_payer` | Connection form | `auto` (default), `yes`, `no`, `identified` | `auto` reads the account's VAT mode, also an identified person |
| `plan` | Connection form | `auto` (default), `zdarma`, `na_lehko`, `na_kazdy_den`, `na_maximum`, `test` | `auto` reads the account's plan. `test` only on a test connection |
| `client_id` | Credential | secret; required | Of your OAuth 2 app in Fakturoid |
| `client_secret` | Credential | secret; required | Stored encrypted |

A secret is never a package setting. For `credentials_env`, the variable names are yours, for example
`FAKTUROID_CLIENT_ID` and `FAKTUROID_CLIENT_SECRET` in the [Connection](connection.md#creating-and-connecting)
example.

## Environment variables

| Variable | Where | Meaning |
|---|---|---|
| `FAKTUROID_FAKE_STATE` | Process environment | Path of the state file of the fake Fakturoid HTTP server (`src/Testing`); default `afinafakturoid-fake.json` in the system temp directory. Used by the test suite and local stands only; see [Fakturoid API notes](fakturoid-api-notes.md#control-endpoints-of-the-http-mode) |

The package reads no other environment variable. Credentials from `credentials_env` are read by the aFina kernel.

## Package settings

All keys are in `config/aFinaFakturoid.php`. "Per connection" means `overrides` works for the key.

### General

| Key | Type, default | Per connection | Meaning |
|---|---|---|---|
| `enabled` | bool, `true` (env `AFINAFAKTUROID_ENABLED`) | no | `false` registers nothing in the kernel: no connection kind, consumers, jobs, webhook verifier, review source, console commands or schedules. Nothing is sent to Fakturoid |
| `site` | text, `default` | no | Part of every `custom_id`: `evo:<site>:<order source>:order:<id>`. Do not change it once documents exist. See [Customers](routing-and-mappings.md#customers-subjects) |
| `fakturoid.timezone` | time zone, `Europe/Prague` | yes | The zone of Fakturoid dates and months, an IANA name: invoices are dated in it and a bank payment's day is a day of it. See [Plans and quotas](connection.md#plans-and-quotas) and [Times and time zones](connection.md#times-and-time-zones) |
| `operations.absent_margin_seconds` | int, `120` | yes | Added to `http.timeout` before a send of unknown outcome is decided. See [Fakturoid API notes](fakturoid-api-notes.md) |
| `mcp.enabled` | bool, `true` | no | `false` registers no `fakturoid.*` MCP tool. They are also absent when eMCP (evolution-cms/emcp) is not installed. See [MCP tools](connection.md#mcp-tools-for-ai-agents) |
| `mcp.server` | text or `null` | no | The eMCP server the tools join; `null` is aFina's server (`cms.settings.aFina.mcp.server`) |

### HTTP

| Key | Type, default | Per connection | Meaning |
|---|---|---|---|
| `http.timeout` | seconds, `30` | yes | Request timeout |
| `http.connect_timeout` | seconds, `10` | yes | Connection timeout; at least 1 |
| `http.reserve` | int, `5` | yes | At or below this many requests left in the rate window, the client waits for the reset (up to 10 s) or defers |
| `http.base_url` | text or `null` | yes | Replaces Fakturoid's address. For the fake server only; refused on a live connection unless `http.allow_custom_base_url` is `true` |
| `http.allow_custom_base_url` | bool, `false` | yes | Allows `http.base_url` on a live connection |
| `http.app_name` | text, `aFinaFakturoid` | yes | Application name in the `User-Agent`, `<app_name> (<contact email>)`. An empty name is a configuration error |

### Routing, orders and customers

See [Routing](routing-and-mappings.md#routing) and [Customers](routing-and-mappings.md#customers-subjects).

| Key | Type, default | Per connection | Meaning |
|---|---|---|---|
| `routing.rules` | list, `[]` | no | Which connection takes an order when several are active. First match wins. Which invoicing **service** takes it is aFina's `document_issuers.rules` ([Next to other invoicing services](routing-and-mappings.md#next-to-other-invoicing-services)) |
| `orders.cancelled_statuses` | list of status codes, `[9]` | yes | The shop's statuses that mean a cancelled order; 9 is sCommerce's. A list you set replaces the default, and an explicit `[]` means no status cancels an order. An order that had the status before it was listed is left to a person. See [Fresh and old cancellations](invoicing.md#fresh-and-old-cancellations) |
| `orders.commerce_source` | text or `null` | yes | The order source id of the shop |
| `orders.cancel_reason` | map language to text, `['en' => 'Order cancelled']` | yes | Reason on the full correction of a cancelled order, per invoice language |
| `orders.cancel_payment_wait_days` | whole number from 1, `10` | yes | Days a cancelled order waits for a payment that is still open before the review `CANCEL_PAYMENT_UNSETTLED` asks a person. Any other value counts as `10`. It only shortens the wait: aFina's parking deadline (`delivery.park.max_days`) ends it when that is earlier. See [Refunds and cancellations](invoicing.md#refunds-and-cancellations) |
| `subjects.mode` | `per_customer` (default), `catch_all` | yes | One Fakturoid contact per buyer, or one for all private buyers |
| `subjects.catch_all_subject_id` | int or `null` | yes | The contact used in `catch_all` mode |
| `subjects.update` | text, `never` | yes | `never` never changes a contact that exists; `on_change` patches the linked or newly adopted contact when the buyer's data of an order differs from what was sent before (not when the data is what the contact was last sent; data that goes back to an earlier version, A then B then A, is sent again). One order at a time patches a contact; an order that finds another one's update in flight leaves the contact as it is. A failed or skipped update never stops an invoice |
| `subjects.ares` | text, `inherit` | yes | Sent as the contact's `setting_update_from_ares` |
| `subjects.country_map` | map, `[]` | yes | Maps a country stored as free text to a country code |

### Items, tax and money

See [Tax and the invoice](invoicing.md#tax-and-the-invoice) and [Mappings](routing-and-mappings.md#mappings).

| Key | Type, default | Per connection | Meaning |
|---|---|---|---|
| `items.mode` | `adhoc` (default), `sku`, `mapped` | yes | How lines link to Fakturoid inventory |
| `items.require_inventory` | bool, `false` | yes | A line without an inventory item is `UNMAPPED_PRODUCT` |
| `items.unit_name` | text, `ks` | yes | Unit written on lines |
| `items.discount_line_name` | map language to text, `['en' => 'Discount']` | yes | Name of the order discount line |
| `tax.allowed_rates` | map country to list of rates | yes | VAT rates accepted per country. Default CZ `0, 12, 21`; SK `0, 5, 19, 23`. Add destination rates under OSS |
| `tax.prices_include_tax_default` | bool or `null` | yes | Used when the order does not say whether prices include VAT. `null` refuses such orders |
| `rounding.tolerance_minor` | int, `1` | yes | Difference in minor units that is ignored |
| `rounding.tolerance_max_minor` | int, `5` | yes | A larger difference up to this value becomes a visible rounding line; more is refused |
| `rounding.line_name` | map language to text, `['en' => 'Rounding']` | yes | Name of the rounding line |
| `currency.rate_source` | `none` (default), `fixed` | yes | Where the rate of a foreign currency comes from |
| `currency.fixed` | map currency to rate, `[]` | yes | For `fixed`: units of the account currency per unit, for example `'EUR' => '25.10'` |
| `shipping.line_name` | map language to text, `[]` | yes | Name of the shipping line; else the shop's method name |

### Invoices and payments

See [Issuing invoices and payments](invoicing.md#issuing-invoices-and-payments).

| Key | Type, default | Per connection | Meaning |
|---|---|---|---|
| `invoice.trigger` | `on_payment` (default), `on_status`, `manual` | yes | When the invoice is issued |
| `invoice.taxable_date` | `payment_date` (default), `trigger_date`, `issue_date`, `order_date` | yes | Source of the taxable date; pick one the trigger provides |
| `invoice.supply_statuses` | list of status codes, `[]` | yes | For `on_status`: statuses that issue the invoice |
| `invoice.due_days` | int, `14` | yes | Days until due |
| `invoice.note` | map language to text, `[]` | yes | Note printed on the invoice |
| `invoice.lock_after_paid` | bool, `false` | yes | Lock the invoice in Fakturoid (`fire.json?event=lock`) once it is paid in full; a locked invoice takes no more cancel. Not for proformas |
| `invoice.cancel_mode` | `correction` (default), `review` | yes | What happens to a cancelled order's unpaid invoice of a VAT payer |
| `invoice.email` | bool, `false` | yes | No effect with aFina 0.1.91 or later: [aFina decides](invoicing.md#emails-through-afina). Before it: Fakturoid emails each new invoice, a final invoice too, to its contact. Needs a paid plan. See [Emailing documents](invoicing.md#emailing-documents-before-afina-0191) |
| `payments.thank_you_email` | bool, `false` | yes | No effect with aFina 0.1.91 or later: [aFina decides](invoicing.md#emails-through-afina). Before it: Sent as `send_thank_you_email` on a payment |

### Proformas and advances

See [Proformas](invoicing.md#proformas) and [Bank transfers and advances](invoicing.md#bank-transfers-and-advances).

| Key | Type, default | Per connection | Meaning |
|---|---|---|---|
| `proforma.trigger` | `manual` (default), `on_order`, `off` | yes | When a proforma is issued; `off` refuses even a manual one |
| `proforma.methods` | list of payment methods, `[]` | yes | Methods that get a proforma |
| `proforma.variable_symbol` | `fakturoid` (default), `order` | yes | The number Fakturoid gives, or the order number when it is 1 to 10 digits |
| `proforma.vs_search_verified` | bool, `false` | yes | `order` needs `true`; until then order-mode proformas are refused |
| `proforma.due_days` | int, `7` | yes | Days until due |
| `proforma.deposit_from_schedule` | bool, `false` | yes | Use a deposit in the order's payment schedule |
| `proforma.email` | bool, `false` | yes | No effect with aFina 0.1.91 or later: [aFina decides](invoicing.md#emails-through-afina). Before it: Fakturoid emails each new proforma to its contact. See [Emailing documents](invoicing.md#emailing-documents-before-afina-0191) |
| `advance.scenario` | `final_on_payment`, `tax_document`, `manual` or `null` | yes | `null` picks by VAT status and account country; the accountant confirms it |
| `advance.final_trigger` | text, `on_status` | yes | When the final invoice is issued |
| `advance.document_deadlines` | map country to rule, `[]` | yes | Overrides the built-in deadline of a tax document for a received payment, for example `['DE' => ['days' => 10]]`. See [Legal basis](legal-basis.md) |
| `advance.deadline_alerts` | `business` (default), `all` | yes | Which buyers get DUE and OVERDUE alerts |
| `advance.alert_days` | int, `3` | yes | Days before a deadline when the alert is raised |

### Refunds

See [Refunds and cancellations](invoicing.md#refunds-and-cancellations).

| Key | Type, default | Per connection | Meaning |
|---|---|---|---|
| `refunds.mode` | `lines` (default), `single_line` | yes | Refunded order lines, or one line at the invoice's single VAT rate |
| `refunds.line_name` | map language to text, `['en' => 'Refund']` | yes | Name of the single refund line |
| `refunds.reason` | map language to text, `['en' => 'Refund of a payment']` | yes | Reason a correction states, per invoice language |
| `refunds.email` | bool, `false` | yes | No effect with aFina 0.1.91 or later: [aFina decides](invoicing.md#emails-through-afina). Before it: Fakturoid emails every new correction, also a cancelled order's, to its contact. See [Emailing documents](invoicing.md#emailing-documents-before-afina-0191) |

### Polling, quota and others

See [Plans and quotas](connection.md#plans-and-quotas) and [Inbound](webhooks.md).

| Key | Type, default | Per connection | Meaning |
|---|---|---|---|
| `poll.min_minutes` | int, `5` | yes | Shortest poll interval |
| `poll.budget_share` | float, `0.2` | yes | Share of the remaining monthly requests that polling may spend |
| `quota.monthly` | `auto` (default) or a number | yes | The monthly request limit; `auto` reads the account's limit |
| `quota.on_exhausted` | `continue` (default), `defer` | yes | What happens at 100 % of the quota |

Peppol sending through Fakturoid is set in the Fakturoid account; the package has no Peppol settings and does not see it.
