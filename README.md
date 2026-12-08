# aFinaFakturoid

Fakturoid (fakturoid.cz) invoicing for Evolution CMS shops, built on the aFina integration kernel. The package talks
to the shop only through aFina: orders through the kernel's order ports, money through aFina Finance, connections,
mappings, operations and webhooks through the kernel.

> **Status: early development.** The package skeleton, the Fakturoid HTTP client, a fake Fakturoid for tests and the
> Fakturoid connection (credentials, account snapshot, health check, monthly quota) exist. Nothing here is ready for
> production use yet.

Documentation lives in [docs/](docs/).

## Connection

A Fakturoid connection is one Fakturoid account in one environment (`live`, or `test` for a developer test account).
It is a kernel connection of the provider `fakturoid` and the type `invoicing`, so it appears in aFina's Connections
tab, in the `afina:connection:*` commands and in the agent tools like any other.

| Field | Kind | Notes |
|---|---|---|
| `label` | setting | Optional name in the manager |
| `account_slug` | setting, required | The account part of your Fakturoid address (`app.fakturoid.cz/<slug>`). It is also the connection's **account key**: create the connection with the slug as its account, and one account has at most one connection per environment. `fakturoid:accounts` lists the slugs your credentials can use |
| `contact_email` | setting, required | Your own technical contact. Fakturoid requires it in the `User-Agent` of every request. Never a customer's address |
| `client_id` | secret, required | Fakturoid: **Settings → User account → API access**. Create the API client there |
| `client_secret` | secret, required | Shown next to the client id. Stored encrypted |
| `webhook_token` | secret, optional | What Fakturoid sends with each webhook; generated when webhooks are installed |
| `vat_payer` | `auto`, `yes`, `no` | `auto` reads the account's VAT mode |
| `plan` | `auto`, `zdarma`, `na_lehko`, `na_kazdy_den`, `na_maximum`, `test` | `auto` reads the account's plan and monthly request limit. Set it when the plan is not recognised. `test` only on a test connection |

The settings are checked before anything is stored: the slug is lower-case letters, digits and dashes, the email is
valid, and `test` is refused on a live connection. A secret passed as a setting is refused by the kernel.

### Creating a connection

Every way goes through the kernel's `ConnectionManager`; the package has no creation commands of its own.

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

  The sync keeps what the package stores itself (the account snapshot and the cached access grant).

### What the check does

"Test connection", every save and `fakturoid:doctor` run the same read-only steps:

1. client id and secret present, else `pending_auth` with what is missing;
2. an access grant from Fakturoid; refused credentials give `needs_reauth`;
3. `account.json` of the slug; a slug the credentials cannot use gives `error` with a pointer to `fakturoid:accounts`;
4. a bank account exists;
5. what the plan offers: webhooks, bank pairing, inventory, Peppol;
6. what is left of the monthly quota.

The result is `active`, or `degraded` with codes: `no_bank_account`, `no_webhooks`, `no_pairing`, `no_inventory`
(only when `items.mode` is `sku` or `items.require_inventory` is on), `quota_low`, `quota_exhausted`,
`advance_scenario_unset` (only when proformas are issued automatically or for payment methods) and
`account_blocked`. When Fakturoid does not answer, the connection stays usable as `degraded`. A connection that needs
new credentials becomes active again only after Fakturoid has granted access with the stored client in that check.

While running, a 401 that a renewal does not fix moves an active connection to `needs_reauth`, and a 402 (account
blocked for an unpaid Fakturoid invoice) to `degraded`. Paused and disabled connections are never moved and never
called.

### Why client credentials

The package uses OAuth2 client credentials: the shop's owner creates an API client in their own Fakturoid account
and the shop uses it for that account only. This is the single-tenant case the flow is meant for. Access grants
last two hours and are renewed five minutes before they expire, once for all processes; one grant per connection is
kept, never one per worker, since it is not documented whether a new grant revokes the previous one.

Fakturoid recommends the authorization code flow for multi-tenant applications and warns that client credentials
there can lead to removal of access. A hosted relay serving many merchants' accounts from one application would be
that case: it would need the authorization code flow with an application registered by the relay's operator, and
webhook management via the API then needs Fakturoid's approval. The package keeps a seam for it (the client asks a
`TokenProvider` for its grant), but does not implement it.

### Why a package connection source

The Fakturoid kind is a package `ConnectionSource`, not a connector manifest. Only a source gives `pending_auth`
until the secrets are entered, settings validation before a save and fields bound after connect. The price: the
kernel validates mapping values only for connector manifests, so Fakturoid mappings are checked when used and by a
package command (a kernel gap). No manifest of the same id is registered, as the kernel's own source answers first
and would hide this one.

### Console

- `php artisan fakturoid:accounts <connection id or slug>`: the accounts the credentials can use, with slug, name
  and company id. Nothing about the user behind the credentials is shown.
- `php artisan fakturoid:doctor [<connection id or slug>]`: tests one or every Fakturoid connection and prints the
  check's steps and codes, the plan, the quota (used, limit, the estimate of orders left, the poll interval) and
  the environment.

## Plans and quotas

| Plan | Requests a month | Webhooks | Bank pairing | Inventory | Peppol |
|---|---|---|---|---|---|
| Zdarma | 1,500 | no | no | no | no |
| Na lehko | 1,500 | yes | no | no | yes |
| Na každý den | 3,000 | yes | yes | no | yes |
| Na maximum | 20,000 | yes | yes | yes | yes |
| Developer test account | 10,000 | assumed yes | assumed yes | assumed yes | assumed yes |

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
