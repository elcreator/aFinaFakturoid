# Changelog

All notable changes to this package are recorded here. The format follows
[Keep a Changelog](https://keepachangelog.com/en/1.1.0/).

## [Unreleased]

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
- OAuth2 client credentials (`ClientCredentialsTokens`): one cached access grant per connection in its encrypted
  credentials, renewed five minutes before expiry under the connection's row lock; refused credentials move the
  connection to `needs_reauth`.
- The account snapshot (plan, limit, VAT mode, currency, bank accounts, number formats) as the connection's
  undeclared setting `account`, written only when it changes.
- The monthly request quota (`QuotaBudget`, table `fakturoid_quota` plus its new `warned_on` column): an atomic count
  per connection and month, raised to Fakturoid's own count hourly, `quota.on_exhausted` `continue` or `defer`, the
  poll interval and the estimate of orders left. A long 429 throttles the connection.
- Console: `fakturoid:accounts` and `fakturoid:doctor`.
