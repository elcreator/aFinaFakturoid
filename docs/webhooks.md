# Inbound: webhooks and polling
## Inbound: webhooks and polling

What changes in Fakturoid after issuing (a payment marked by hand, a send, a cancellation, an edit) comes back in
two ways that end in the same job, `fakturoid.inbound` (one per document, deduplicated `doc:<invoice id>`). The job
reads the document again and decides from that alone, so a repeat, an overlap or events in any order change
nothing twice. Documents the package did not issue are acknowledged and ignored.

- **Polling** works on every plan and needs nothing but aFina's scheduler (`schedule:run` in the site's cron):
  `fakturoid:poll` runs every minute and queues `fakturoid.poll` for each connection that is due. A poll reads
  `events/paid.json` (a pass of more than 5 pages goes on from its page on the next run), and the invoice index
  (`updated_since`, 2 minutes of overlap, at most 5 pages a run) only when events do not name their invoice,
  proformas of the package are open, or the daily reconcile is due. The first polls of a connection also look for
  documents the package issued before polling began (the index of open, sent and overdue documents), so the daily
  reconcile covers those too. A snapshot older than the one already applied is ignored. The
  pace is a share of the quota (`poll.budget_share`, never below `poll.min_minutes`) while proformas wait and no
  webhook is installed; otherwise once a day, when the reconcile also reads up to 20 open documents again, and 5 settled ones, to find a document deleted there. After
  a failed run it waits 15 minutes. `fakturoid:poll <connection> --now` polls at once. A connection the hosted
  service polls is left alone, and a disabled package polls nothing and accepts no webhook.
- **Webhooks** (paid plans) are faster: `php artisan fakturoid:webhooks:install <connection> [--url=https://shop.example]`
  creates the webhook on aFina's route `afina/webhooks/<public id>` with a random token in the connection's
  secrets (never printed) and the invoice events. The site URL comes from the CMS unless `--url` is given; a live
  connection needs https. With the authorization code flow, Fakturoid must approve webhooks for your OAuth app
  first: until then the command says so and polling carries on. `fakturoid:webhooks:rotate <connection>` replaces
  the token; the old one is accepted until Fakturoid takes the new one. aFina already tells aCloudflare to leave
  the route alone (`aCloudflare.CollectBypass`). A refused token answers 401 and fires
  `aFinaFakturoid.WebhookRejected` (`route`, `provider`, `connection_public_id`, `reason`, `ip`, `at`). Use aFina's
  `webhooks.handoff=queued` so the answer stays within Fakturoid's 30 seconds.
- **What is synced.** A send in Fakturoid sets the K44 delivery status `sent`, a cancellation the lifecycle
  `cancelled`, each at Fakturoid's own time. An issued invoice whose number, totals, dates or number format change
  in Fakturoid, one that is deleted there, or a cancellation undone there is the review
  `DOCUMENT_CHANGED_AFTER_ISSUE`; K44 keeps the invoice as issued. Paid, overdue and uncollectible are kept in
  `fakturoid_documents` (K44 has no value for them yet).
- **Payments seen in Fakturoid** are sorted (bank payments on proformas are then recorded, see *Bank transfers and advances*): the package's own
  (bound to its payment intent, or the only payment of the amount and date created while a sent intent's write
  could land, which then binds it once that window has passed; such a payment is not posted again), others' (also
  any made before our payment was sent), and ones that cannot be told apart (`IN_DOUBT_AMBIGUOUS`, nothing bound).
  An own payment removed or changed there is `PAYMENT_REMOVED` or `PAYMENT_CHANGED`; payments beyond the invoice's
  total are `POSSIBLE_DUPLICATE_PAYMENT`, again whenever the overpaid sum changes. Each review is raised once per
  change, not on every poll.
