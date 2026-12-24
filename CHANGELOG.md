# Changelog

## Unreleased

Version 0.1.0: `rasuvaeff/yii3-outbox-webhooks-bridge` 1.2.2 under a new name, on the neutral cores. See UPGRADE.md.

- **Breaking:** package `rasuvaeff/outbox-webhooks-bridge`, namespace `Rasuvaeff\OutboxWebhooksBridge`; requires `rasuvaeff/outbox` ^0.1 and `rasuvaeff/webhooks` ^0.1.
- **Breaking:** the publisher creates the `WebhookDelivery` and passes it to `WebhookDispatcher::dispatch()`, as the new webhooks core requires.
- Fixed: a delivery the dispatcher returned as `Pending` with an error was stored and the message acknowledged, so the webhook was never sent again. Anything but `Delivered` now fails the message, and the record is stored as `Failed`.
