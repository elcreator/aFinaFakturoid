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
