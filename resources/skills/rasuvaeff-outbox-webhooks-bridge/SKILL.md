---
name: rasuvaeff-outbox-webhooks-bridge
description: >-
  Durable webhook delivery through the outbox with
  rasuvaeff/outbox-webhooks-bridge — OutboxWebhookPublisher,
  WebhookEndpointProvider, ConfigWebhookEndpointProvider, UrlMasker. Use when
  wiring outbox messages to webhook endpoints, writing a WebhookDispatcher for
  the bridge, debugging repeated or missing webhook deliveries, or rendering
  delivery rows in a project that has this package installed.
---

# rasuvaeff/outbox-webhooks-bridge

`OutboxWebhookPublisher` is a `PublisherInterface` of `rasuvaeff/outbox`: it
turns each outbox message into a `WebhookEvent` of `rasuvaeff/webhooks` and
dispatches it to every endpoint configured for the message type. Namespace
`Rasuvaeff\OutboxWebhooksBridge\`.

## Safety rules — verify these on every change

1. **Scope the `Processor` to the types the publisher owns.** A type with no
   endpoints is acknowledged with zero deliveries. An unscoped `Processor`
   claims every type, so on an outbox shared with other consumers it silently
   acknowledges their messages:

   ```php
   new Processor(storage: $storage, publisher: $publisher, retryPolicy: $policy, clock: $clock,
       types: $endpointProvider->configuredTypes());
   ```

2. **Only `Delivered` is a success.** The publisher creates the
   `WebhookDelivery` and passes it to
   `WebhookDispatcher::dispatch($event, $endpoint, $delivery)`. The dispatcher
   must return that delivery `->withAttempt($now)->withStatus(Delivered)` on
   success. Anything else — an exception, `Failed`, or a delivery left
   `Pending` with an error — fails the outbox message and is stored as
   `Failed`.

3. **Fan-out is all-or-nothing.** If one endpoint fails, the outbox retries
   the whole message and healthy endpoints receive it again. Receivers must
   deduplicate on the event id, which is the outbox message id and is stable
   across retries. Do not put a unique constraint on
   `(event_id, endpoint_url)` in the delivery table.

4. **Retry lives in the outbox.** `RetryPolicy` of the `Processor` is the only
   schedule. Do not also run a webhook worker with `WebhookRetryPolicy` over
   the same deliveries.

5. **Mask URLs before showing them.** Endpoint URLs and delivery errors may
   carry credentials. `PublishException` messages are already masked; use
   `UrlMasker::mask()` / `UrlMasker::scrub()` when rendering
   `endpoint_url` and `last_error` yourself.

## Wiring

```php
use Rasuvaeff\OutboxWebhooksBridge\ConfigWebhookEndpointProvider;
use Rasuvaeff\OutboxWebhooksBridge\OutboxWebhookPublisher;
use Rasuvaeff\Webhooks\WebhookEndpoint;

$endpoints = new ConfigWebhookEndpointProvider(map: [
    'order.created' => [new WebhookEndpoint(url: 'https://partner.example.com/hooks', secret: $secret)],
]);

$publisher = new OutboxWebhookPublisher(
    dispatcher: $dispatcher,            // your WebhookDispatcher
    endpointProvider: $endpoints,
    deliveryStorage: $deliveryStorage,  // e.g. DbWebhookDeliveryStorage
);
```

Implement `WebhookEndpointProvider` to load endpoints from a database instead:
`getEndpointsForType()` and `configuredTypes()` — the types that have at least
one endpoint, which is what `Processor(types: ...)` takes. An empty
list claims nothing; leaving `types:` out claims every type.

The outbox message id becomes the webhook event id: 1–255 printable ASCII
characters, no space at either end. A message whose id does not fit fails at
once and requeueing cannot fix it.
