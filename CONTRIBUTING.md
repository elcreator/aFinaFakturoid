# Contributing

Thanks for helping. Please read this before opening a pull request.

## Developer Certificate of Origin

This project uses the [Developer Certificate of Origin 1.1](https://developercertificate.org/) (DCO) instead of a
contributor licence agreement. Every commit must be signed off. A sign-off certifies that you wrote the change, or
otherwise have the right to submit it, under the project's licence (GPL-3.0-or-later):

```
Signed-off-by: Your Name <you@example.com>
```

`git commit -s` adds the line for you. Use your real name. Pull requests with unsigned commits cannot be merged.

## Ground rules

- Use English in code, comments and commit messages. Commit messages say *why*.
- Every PHP file starts with `// SPDX-License-Identifier: GPL-3.0-or-later` (a test enforces it).
- The package talks to the shop only through aFina. `src/` names no shop package, no shop table and no `afina_*`
  table; `tests/Unit/SourceGuardTest.php` enforces it. What the kernel cannot do yet becomes a kernel card, never a
  direct dependency.
- User-visible text goes through `aFinaFakturoid::global.*` keys. Only `lang/en/global.php` is edited by hand; the
  other locales are produced from it in a separate translation pass.
- Never add secrets, real credentials, tokens, account slugs, customer data or payment data to code, fixtures, docs
  or issues. Use invented values (`example.test`, fictitious company ids). Tests never call Fakturoid: they run
  against the fake in `src/Testing`.
- Production code must run on PHP 8.3.

## Tests

Every change comes with tests. The suite borrows an Evolution CMS core's autoloader and loads aFina (0.1.7 or
later) from a checkout; never run Composer inside that core. The kernel's OAuth client needs
`elcreator/hybridauth`, found as aFina's own suite finds it: `HYBRIDAUTH_PATH_TEST`, or the `vendor/` of a
checkout next to aFina's.

```sh
export AFINA_PATH_TEST=/path/to/aFina EVO_CORE_PATH_TEST=/path/to/evolution/core
export HYBRIDAUTH_PATH_TEST=/path/to/hybridauth   # when no checkout next to aFina has it
php8.3 "$EVO_CORE_PATH_TEST/vendor/pestphp/pest/bin/pest" --no-coverage
php8.4 "$EVO_CORE_PATH_TEST/vendor/pestphp/pest/bin/pest" --no-coverage
```

## Security

Report vulnerabilities privately as described in [SECURITY.md](SECURITY.md), not in a public issue or pull request.
