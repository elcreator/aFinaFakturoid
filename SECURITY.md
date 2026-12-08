# Security policy

## Reporting a vulnerability

Please do **not** open a public issue for a security problem.

Report it privately through GitHub's
[private vulnerability reporting](https://docs.github.com/en/code-security/security-advisories/guidance-on-reporting-and-writing-information-about-vulnerabilities/privately-reporting-a-security-vulnerability)
on this repository (Security tab → "Report a vulnerability"). Include:

- the affected version or commit
- steps to reproduce, or a proof of concept
- the impact you expect (for example disclosure of a Fakturoid client secret or access token, a forged webhook or a
  duplicated invoice or payment)

Do not include real Fakturoid credentials, tokens, account slugs, customer data or payment data in a report. Use
invented values.

## What happens next

The report is acknowledged, investigated and fixed in private. A fix is released before details are published, and
reporters are credited unless they ask not to be.

## Supported versions

aFinaFakturoid is in early development. Only the latest commit on the default branch receives security fixes.

## Scope

In scope: this package's code, including how it keeps and renews Fakturoid access tokens, verifies webhooks, redacts
secrets in logs and enforces manager permissions.

Out of scope: Evolution CMS itself, the aFina kernel, the shop's order source and Fakturoid's own services. Report
those to their own maintainers.
