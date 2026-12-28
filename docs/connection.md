# Connection and plans
## Connection

A Fakturoid connection is one Fakturoid account in one environment (`live`, or `test` for a developer test account).
It is a kernel connection of the provider `fakturoid` and the type `invoicing`, so it appears in aFina's Connections
tab, in the `afina:connection:*` commands and in the agent tools like any other.

| Field | Kind | Notes |
|---|---|---|
| `label` | setting | Optional name in the manager |
| `account_slug` | setting, required | The account part of your Fakturoid address (`app.fakturoid.cz/<slug>`). It is also the connection's **account key**: create the connection with the slug as its account, and one account has at most one connection per environment. `fakturoid:accounts` lists the slugs your credentials can use |
| `contact_email` | setting, required | Your own technical contact. Fakturoid requires it in the `User-Agent` of every request. Never a customer's address |
| `client_id` | secret, required | Of your own OAuth 2 app (integration) in Fakturoid, registered as Fakturoid's help "OAuth 2 pro tvůrce aplikací" describes, with the redirect URL shown on the connection's card in aFina → Connections |
| `client_secret` | secret, required | Shown next to the client id. Stored encrypted |
| `vat_payer` | `auto`, `yes`, `no`, `identified` | `auto` reads the account's VAT mode. `identified` is an identified person (registered for VAT on trade with other EU countries only): no VAT at home, reverse charge possible abroad |
| `plan` | `auto`, `zdarma`, `na_lehko`, `na_kazdy_den`, `na_maximum`, `test` | `auto` reads the account's plan and monthly request limit. Set it when the plan is not recognised. `test` only on a test connection |

The settings are checked before anything is stored: the slug is lower-case letters, digits and dashes, the email is
valid, and `test` is refused on a live connection. A secret passed as a setting is refused by the kernel.

### Creating and connecting

A connection is created with its settings and the OAuth app's client id and secret, then **connected**: a manager
with the aFina permission `afina_manage` clicks **Connect** on the connection's card in **aFina → Connections** and
approves the app on Fakturoid's page. Until then the connection is `pending_auth` and nothing is sent for it. Creating goes through
the kernel's `ConnectionManager` every way; connecting needs the manager, whatever way created the connection.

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

  The sync keeps the account snapshot the package stores and the authorization the kernel keeps from Connect.

### What the check does

"Test connection", every save and `fakturoid:doctor` run the same read-only steps:

1. the OAuth app's client id and secret present, else `pending_auth` with what is missing;
2. the authorization from Connect present, else `pending_auth` (`missing: authorization`);
3. an access grant refreshed from it; a revoked authorization or a refused app gives `needs_reauth`;
4. `account.json` of the slug; a slug the authorization cannot use gives `error` with a pointer to `fakturoid:accounts`;
5. a bank account exists;
6. what the plan offers: webhooks, bank pairing, inventory, Peppol, emailed documents;
7. what is left of the monthly quota.

The result is `active` also when the only codes are `no_webhooks`, `no_pairing`, `no_messages` (the plan Zdarma sends
no emails; shown only when Fakturoid is to email documents: in aFina's E-mail tab, or before aFina 0.1.91 with `invoice.email`,
`proforma.email` or `refunds.email`) and `old_email_settings` (one of those settings or `payments.thank_you_email` is on, but
the E-mail tab decides): the plan, the bank account or the setting leaves them out, the message says what happens instead, and invoicing works. It is `degraded` with any of these codes:
`no_bank_account`, `no_inventory`
(only when `items.mode` is `sku` or `items.require_inventory` is on), `quota_low`, `quota_exhausted`,
`advance_scenario_unset` (only when proformas are issued automatically or for payment methods, `advance.scenario`
is not set and the account's VAT status is unknown), `vs_check_unavailable` (`proforma.variable_symbol` is `order`
and `proforma.vs_search_verified` is not set) and `account_blocked`. The check also shows the advance scenario
in effect: `tax_document` for a VAT payer, `final_on_payment` otherwise, unless `advance.scenario` says otherwise.
When Fakturoid does not answer, the connection stays usable as `degraded`. A connection that needs to be connected
again becomes active only after its authorization was refreshed at Fakturoid in that check.

While running, a refused refresh (the owner revoked the access in Fakturoid) or a 401 that a refresh does not fix
moves an active connection to `needs_reauth`, and a 402 (account blocked for an unpaid Fakturoid invoice) to
`degraded`. Only active and degraded connections send requests; paused and disabled ones are never moved.

### Connecting: the authorization code flow

The package uses Fakturoid's OAuth2 authorization code flow, which Fakturoid asks for in integrations used by many
accounts, such as a shop plugin; access through client credentials can be removed there. Connecting is the aFina
kernel's OAuth connect (see "Connecting with OAuth" in aFina's README): the package only declares how Fakturoid
speaks OAuth. Each shop registers its own OAuth app in its Fakturoid account, with aFina's redirect URL:

`https://<your site>/<manager>/modules/<md5 of "aFina">/oauth/callback` (or aFina's `oauth.callback_url`)

The connection's card in aFina → Connections and `fakturoid:doctor` print it. Fakturoid refuses `localhost` as a
redirect URL; for development open the site under a host on nip.io, such as `shop.127.0.0.1.nip.io`, which resolves
to your machine.

- **Connect** sends the browser to Fakturoid's authorize page with aFina's one-time `state` (bound to the connection,
  the manager who clicked and the redirect URL, valid for 10 minutes, usable once), without PKCE or scopes, which
  Fakturoid does not use.
- aFina's callback runs inside the manager (session, `afina_manage`) and only for the manager who started. It
  exchanges the code within Fakturoid's 5 minutes with HTTP Basic and the connection's `User-Agent`, keeps the
  refresh token (it does not expire and is never rotated) and the first access token encrypted with the
  connection, then tests the connection.
- Access tokens last two hours and the kernel refreshes them five minutes before they expire, once for all
  processes; one token per connection is kept, never one per worker. A 401 on a call gets one new token and one
  repeat; a 401 for that token too moves the connection to `needs_reauth` and drops the token.
- A refused refresh moves the connection to `needs_reauth`; **Connect again** fixes it. A new secret of the same app
  keeps the authorization; another app needs a new connect.

A future hosted relay reuses the same flow with its own registered app. The client asks a `TokenProvider` for its
grant, so another source of grants can be plugged in.

### Why a package connection source

The Fakturoid kind is a package `ConnectionSource`, not a connector manifest. Only a source gives `pending_auth`
until the secrets are entered, settings validation before a save and fields bound after connect. The price: the
kernel validates mapping values only for connector manifests, so Fakturoid mappings are checked when used and by a
package command (a kernel gap). No manifest of the same id is registered, as the kernel's own source answers first
and would hide this one.

### Console

- `php artisan fakturoid:accounts <connection id or slug>`: the accounts the authorization can use, with slug,
  name and company id. Nothing about the user behind it is shown.
- `php artisan fakturoid:doctor [<connection id or slug>]`: tests one or every Fakturoid connection and prints the
  check's steps and codes, the plan, the quota (used, limit, the estimate of orders left, the poll interval), the
  environment and aFina's redirect URL to register in the Fakturoid OAuth app.
- `php artisan fakturoid:invoice <order> --reason="…"`: issues the invoice of an order now in its routed connection
  (the manual trigger; see [Issuing invoices and payments](invoicing.md#issuing-invoices-and-payments)).

## Operator reviews

What the package cannot decide on its own (a possible duplicate, an amount that does not add up, a document changed
in Fakturoid) becomes a review item in `fakturoid_reviews`. With aFina 0.1.19 or later the open items appear in
aFina's **Reviews** tab (source *Fakturoid*), its daily digest and health, each with what to do; **Resolve** and
**Dismiss** there ask for a reason and keep it with the item, with the manager as the actor.

- `php artisan fakturoid:reviews [--code=CODE] [--page=N]`: lists the open items (50 per page). `created_at` names its
  time zone: the website's when the item was raised.
- `php artisan fakturoid:reviews --resolve=<id> --reason="…"` or `--dismiss=<id> --reason="…"`: closes one, exactly
  as the tab does, with the actor `console`.

A `POSSIBLE_DUPLICATE_REFUND` the package can correct itself (an order of a refund of several, or a return recorded in
the shop that may repeat a `fakturoid:refund`) shows two decisions instead of **Resolve** and
**Dismiss** (aFina review actions; the generic buttons are refused for it):

- **Both refunds are real** (`both_real`, asks for a confirmation): the refund is corrected in Fakturoid under its
  own correction key when its delivery, parked on the item, runs again.
- **Duplicate** (`duplicate`): the item is dismissed and nothing is corrected.

In the console: `php artisan fakturoid:reviews --decide=<id> --action=both_real|duplicate --reason="…"`
(`--resolve=<id> --both-real` still means `both_real`); a plain `--resolve` or `--dismiss` of such an item is
answered with this hint. A duplicate refund that must be corrected by hand offers no decisions: resolving it is
refused, so correct the missing refund in Fakturoid and dismiss the item. See
[Refunds and cancellations](invoicing.md#refunds-and-cancellations).

Recording the outcome of a correction held in aFina needs a person with the permission `afina_refund`; see
[Settling a recorded correction by hand](invoicing.md#settling-a-recorded-correction-by-hand).

Decisions that take values get them with `--input=key=value`, once per value: a refund split over the invoice lines
(`--action=allocate --input="allocation=2=112.00; 3=60.50"`, then again with `--input=confirmation=<code>`; see
[Splitting a refund over the invoice lines](invoicing.md#splitting-a-refund-over-the-invoice-lines)) and a correction
issued by hand (`--action=record_external --input=document=<Fakturoid id>`). `--show=<id>` prints the invoice lines of
a refund to split, what is left of each, the invoice's corrections in aFina and the correction deadline.

### Times and time zones

With aFina 0.1.89 and later the package keeps moments as whole seconds since 1970 UTC beside the older columns, as
aFina's integration guide describes. The older columns are still written as before.

| Table | Moments | Time zone |
| --- | --- | --- |
| `fakturoid_payment_intents` | `first_sent_ts`, `sent_ts` | none: technical times |
| `fakturoid_cancellation_waits` | `cancelled_ts`, `waiting_since_ts` | `day_zone`: of the cancellation |
| `fakturoid_refunds` | `resolved_ts` | `resolved_zone`: of the decision. `refunded_on` is a day in `fakturoid.timezone` |
| `fakturoid_reviews` | `created_ts`, `updated_ts` | `day_zone`: of the raising, once closed of the decision |

- `sent_at` of `fakturoid_issue_intents` always was in UTC and is read so.
- **Older rows** get the website's time zone (`site_timezone`) of the day the migration runs, marked `assumed` in the
  `…_from` column. A time in the hour the clocks repeat in autumn can mean two moments: its seconds stay empty and the
  migration names the rows in the log. Until then such a payment has the wider send window, so it is never taken for a
  bank payment, and such a cancellation is asked about instead of run twice.
- **Update.** Stop the workers and the scheduler, put the website in maintenance, update the code, run the migrations
  with an aFina of 0.1.89 or later, then start them again. A worker of the older version writes only the older columns.
  Where the two disagree, the package takes the side on which nothing is sent or captured twice.
- With an older aFina the columns stay empty and everything works as before. They are filled only for rows written
  after aFina is updated; older ones are read in the website's time zone.

### The zone of Fakturoid's days

`fakturoid.timezone` is the zone of the days Fakturoid tells and of the dates the package writes. It is neither the
website's time zone nor the time zone of the business, and none of the three is taken from another.

- **Bank payments.** With an aFina that takes the zone of a movement, the day of a bank payment is reported together with
  `fakturoid.timezone`, and aFina keeps both. The payment is recorded once its day has begun there and at the website.
  A movement recorded before keeps its zone, and nothing is reported again. A value that is no IANA name, such as an
  offset, is not passed on: the website's zone is kept.
- **Invoices** keep taking `issued_on` in `fakturoid.timezone`. With an aFina that has the setting *Time zone of the
  business*, its setup check `business_zone` names a connection whose days can differ from the business's. Nothing is
  changed or held back.
- With an older aFina all stays as it was.

## MCP tools for AI agents

With eMCP (evolution-cms/emcp, optional) installed, the package adds four tools to aFina's MCP server. They are not registered when the package (`enabled`) or `mcp.enabled` is false, and a site without eMCP loads nothing of them. `mcp.server` names another eMCP server.

| Tool | Permission | What it does |
|---|---|---|
| `fakturoid.status` | `afina_view` | Per connection: account, environment, status, plan, the monthly quota, polling, deliveries by status and open reviews by code. Reads stored state only: no request to Fakturoid |
| `fakturoid.invoice.issue` | `afina_manage` | Issues the invoice of an order (the same as `fakturoid:invoice`). Needs `confirm=true` |
| `fakturoid.proforma.issue` | `afina_manage` | Issues the proforma of an order (the same as `fakturoid:proforma`). Needs `confirm=true` |
| `fakturoid.poll` | `afina_manage` | Queues a poll (the same as `fakturoid:poll --now`) |

- The reviews queue is served by aFina's `afina.review.list` (read) and `afina.review.act` (the decisions a review offers, such as the two for a possible duplicate refund); the package adds no tools for it. aFina offers no MCP tool to resolve or dismiss a plain review: the owner does that in aFina's Reviews tab or with `fakturoid:reviews`.
- An action's `reason` is optional: the agent passes the owner's own words, or leaves it out when the owner said to skip it. A missing reason is logged as null, never replaced by a filler text. The actor `mcp:<id>` is always logged and kept on the document's issue intent.
- Issuing goes through the services of the console commands, with the same keys: a document is never issued twice for an order, whichever way it was asked for.
- Answers hold ids, numbers, codes and counts. They never hold credentials, tokens, raw Fakturoid answers or a buyer's name, email or address. A refusal carries its code (such as `PROFORMA_DISABLED`) and the remedy, and a review the order raises is answered as a conflict with its code.

## Plans and quotas

| Plan | Requests a month | Webhooks | Bank pairing | Inventory | Peppol |
|---|---|---|---|---|---|
| Zdarma | 1,500 | no | no | no | no |
| Na lehko | 1,500 | yes | no | no | yes |
| Na každý den | 3,000 | yes | yes | no | yes |
| Na maximum | 20,000 | yes | yes | yes | yes |
| Developer test account | 10,000 | assumed yes | assumed yes | assumed yes | assumed yes |

The package works from **Zdarma** up, with Zdarma's limits: 1,500 requests a month, 5 subjects (customers), no
webhooks (Fakturoid is polled) and no bank pairing, so payments are marked by hand. **Na každý den** is recommended.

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
