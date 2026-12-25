# Upgrade guide

## 0.2 → 0.3

Both cores are now 1.0. The storages released before them require the 0.x
cores, so everything has to move in one command. With the PDO storages:

```bash
composer require -W rasuvaeff/outbox-webhooks-bridge:^0.3 rasuvaeff/outbox:^1.0 rasuvaeff/webhooks:^1.0 \
    rasuvaeff/outbox-pdo:^0.2 rasuvaeff/webhooks-pdo:^0.2
```

With the Yii storages:

```bash
composer require -W rasuvaeff/outbox-webhooks-bridge:^0.3 rasuvaeff/outbox:^1.0 rasuvaeff/webhooks:^1.0 \
    rasuvaeff/yii3-outbox-db:^4.0 rasuvaeff/yii3-webhooks-db:^6.0
```

The classes of this package did not change. Two things behave differently:

- **`Processor(types: [])` claims nothing.** If you skip the pass when
  `configuredTypes()` is empty, you can drop that check.
- **A message whose id cannot be a webhook event id fails at once.** An event
  id is 1 to 255 printable ASCII characters with no space at either end. Look
  for such ids among pending messages before upgrading; record those events
  again under a valid id.

## 0.1 → 0.2

`WebhookEndpointProvider` has a second method, `configuredTypes(): array` — the
message types that have at least one endpoint. `ConfigWebhookEndpointProvider`
already had it; an implementation of your own has to add it:

```php
public function configuredTypes(): array
{
    // SELECT DISTINCT event_type FROM webhook_endpoints WHERE active
}
```

Then give the list to the processor, if you were not scoping it yet:
`new Processor(..., types: $endpointProvider->configuredTypes())`. When the
list can be empty, skip the pass instead: `types: []` means "every type".

Nothing else changed.

## From rasuvaeff/yii3-outbox-webhooks-bridge 1.x

```bash
composer remove rasuvaeff/yii3-outbox-webhooks-bridge rasuvaeff/yii3-outbox rasuvaeff/yii3-webhooks
composer require rasuvaeff/outbox-webhooks-bridge:^0.1
```

The new cores cannot be installed beside the old ones, so take the storages in
the same step: `rasuvaeff/yii3-outbox-db:^3.0`, `rasuvaeff/yii3-webhooks-db:^5.0`.

| Before | Now |
|---|---|
| `Rasuvaeff\Yii3OutboxWebhooksBridge\…` | `Rasuvaeff\OutboxWebhooksBridge\…` |
| `Rasuvaeff\Yii3Outbox\…`, `Rasuvaeff\Yii3Webhooks\…` | `Rasuvaeff\Outbox\…`, `Rasuvaeff\Webhooks\…` |
| `dispatch(WebhookEvent $event, WebhookEndpoint $endpoint)` creates the delivery | `dispatch($event, $endpoint, WebhookDelivery $delivery)` records the attempt on the delivery it is given and returns it |

### Your dispatcher

Stop calling `WebhookDelivery::create()` inside `dispatch()`. Return the passed
delivery `->withAttempt($now)->withStatus(WebhookDeliveryStatus::Delivered)` on
success and `->withAttempt($now, $error)` on failure. Signing changed in the
webhooks core as well (the signer returns the request headers); see its
UPGRADE.md.

### Behaviour to review

A delivery returned without the `Delivered` status now fails the outbox message
whatever status it carries, and is stored as `Failed`. Before, only an explicit
`Failed` did; a dispatcher that left the delivery `Pending` after an HTTP error
had its message acknowledged.
