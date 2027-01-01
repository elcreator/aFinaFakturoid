# aFinaFakturoid

aFinaFakturoid helps Czech Evolution CMS shop owners get Fakturoid invoices, proformas and tax documents for their
orders without retyping them, by taking orders, payments and connections from the aFina integration kernel and
sending them to the Fakturoid API.

> **Status: early development.** Nothing here is ready for production use yet.

## What it does

A Fakturoid connection is one Fakturoid account in one environment. The package routes each order to Fakturoid or
elsewhere, matches the customer, maps products, taxes and currencies, issues the invoice and records payments, and
reads Fakturoid's webhooks and polling back. It talks to the shop only through aFina: orders through the kernel's
order ports, money through aFina Finance, connections, mappings, operations and webhooks through the kernel.

## Features

- [Connection](docs/connection.md): OAuth connect, account snapshot, health check, console commands.
- [Plans and quotas](docs/connection.md#plans-and-quotas): the monthly request limit of the Fakturoid plan.
- [Routing](docs/routing-and-mappings.md#routing): which orders go to Fakturoid.
- [Customers](docs/routing-and-mappings.md#customers-subjects) and [mappings](docs/routing-and-mappings.md#mappings).
- [Tax and the invoice](docs/invoicing.md#tax-and-the-invoice), [issuing and payments](docs/invoicing.md#issuing-invoices-and-payments).
- [Proformas](docs/invoicing.md#proformas) and [bank transfers and advances](docs/invoicing.md#bank-transfers-and-advances).
- [Refunds and cancellations](docs/invoicing.md#refunds-and-cancellations).
- [Next to other invoicing services](docs/routing-and-mappings.md#next-to-other-invoicing-services): one service issues all documents of an order.
- [Inbound webhooks and polling](docs/webhooks.md).
- [Operator reviews](docs/connection.md#operator-reviews): what needs a person, in aFina's Reviews tab and `fakturoid:reviews`.
- [AI agent tools](docs/connection.md#mcp-tools-for-ai-agents) (eMCP, optional): `fakturoid.status`, `fakturoid.invoice.issue`, `fakturoid.proforma.issue`, `fakturoid.poll`.

## Requirements

- PHP 8.3 or newer, Evolution CMS with [aFina](https://github.com/elcreator/aFina) 0.1.34 or later (its OAuth connect, Reviews tab and wake signals are used). Cancelled orders are handled without a person only with the aFina release that has the order status history (`OrderStatusHistoryInterface`). A shop with a second invoicing package needs the aFina release that has document issuers (`DocumentIssuers`).
- A Fakturoid account and your own OAuth 2 app (integration) in it.

## Install

```sh
cd core
php artisan package:installrequire elcreator/afinafakturoid "*"
php artisan migrate
```

The CMS's own command adds the package to `core/custom/composer.json` and puts the previous state back when the
installation fails.

## Quick start

1. In the manager open aFina, then Connections, New, Fakturoid. Fill in the account slug, the contact e-mail, the
   OAuth app's client id and client secret.
2. Click **Connect** on the connection's card and approve the app on Fakturoid's page.
3. Check the connection with the health check; see [Connection](docs/connection.md) for every field and the console.

## Turning the package off

`AFINAFAKTUROID_ENABLED=false` (or `enabled => false` in the settings file) stops the package: it registers no
connection kind, event consumers, jobs, webhook verifier, review source, console commands or schedules. Migrations,
the published config and translations stay. The package keeps no subject-data listener of its own, so there is none
to leave running. Events published while it is off are not queued for it and do not arrive after it is turned back
on. To pause only temporarily, pause the package's consumer in the manager (Deliveries): the queue keeps filling. For a staging copy of a site set
`AFINAFAKTUROID_ENABLED=false`.

## Documentation

- [Configuration reference](docs/configuration.md): every option and where it is set
- [Connection and plans](docs/connection.md)
- [Routing, customers and mappings](docs/routing-and-mappings.md)
- [Tax, invoices, proformas and advances](docs/invoicing.md)
- [Inbound: webhooks and polling](docs/webhooks.md)
- [Legal basis](docs/legal-basis.md)
- [Fakturoid API notes](docs/fakturoid-api-notes.md)

## Support, security, license

See [CONTRIBUTING.md](CONTRIBUTING.md), [SECURITY.md](SECURITY.md) and [LICENSE](LICENSE).
