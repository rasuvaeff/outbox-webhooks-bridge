# Changelog

## 0.3.0 — 2026-12-25

See UPGRADE.md.

- **Breaking: needs `rasuvaeff/outbox` ^1.0 and `rasuvaeff/webhooks` ^1.0.**
- A message whose id cannot be a webhook event id fails at once, and the rest of the batch is delivered. `rasuvaeff/webhooks` 1.0 validates the id, the outbox takes any non-empty one; without this the exception would have aborted the whole batch on every pass until the message ran out of attempts. Nothing is dispatched for such a message, and requeueing cannot fix it.
- An empty `configuredTypes()` can be passed to `Processor` as it is: since `rasuvaeff/outbox` 1.0 an empty scope claims nothing. The warnings about it are gone from the documentation.

## 0.2.0 — 2026-12-25

See UPGRADE.md.

- **Breaking: `WebhookEndpointProvider::configuredTypes()`.** The interface now says which message types have at least one endpoint — the list a `Processor` must be scoped to, so that on a shared outbox it never claims a message the publisher would acknowledge with zero deliveries. Until now only `ConfigWebhookEndpointProvider` had the method, so code written against the interface could not build the scope and a provider over a database gave no hint that one is needed. A custom implementation of the interface has to add the method (#2).

## 0.1.0 — 2026-12-24

`rasuvaeff/yii3-outbox-webhooks-bridge` 1.2.2 under a new name, on the neutral cores. See UPGRADE.md.

- **Breaking:** package `rasuvaeff/outbox-webhooks-bridge`, namespace `Rasuvaeff\OutboxWebhooksBridge`; requires `rasuvaeff/outbox` ^0.1 and `rasuvaeff/webhooks` ^0.1.
- **Breaking:** the publisher creates the `WebhookDelivery` and passes it to `WebhookDispatcher::dispatch()`, as the new webhooks core requires.
- Fixed: a delivery the dispatcher returned as `Pending` with an error was stored and the message acknowledged, so the webhook was never sent again. Anything but `Delivered` now fails the message, and the record is stored as `Failed`.
