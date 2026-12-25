# rasuvaeff/outbox-webhooks-bridge

[![Stable Version](https://img.shields.io/packagist/v/rasuvaeff/outbox-webhooks-bridge.svg)](https://packagist.org/packages/rasuvaeff/outbox-webhooks-bridge)
[![Total Downloads](https://img.shields.io/packagist/dt/rasuvaeff/outbox-webhooks-bridge.svg)](https://packagist.org/packages/rasuvaeff/outbox-webhooks-bridge)
[![Build](https://github.com/rasuvaeff/outbox-webhooks-bridge/actions/workflows/build.yml/badge.svg)](https://github.com/rasuvaeff/outbox-webhooks-bridge/actions/workflows/build.yml)
[![Static analysis](https://github.com/rasuvaeff/outbox-webhooks-bridge/actions/workflows/static-analysis.yml/badge.svg)](https://github.com/rasuvaeff/outbox-webhooks-bridge/actions/workflows/static-analysis.yml)
[![Psalm level](https://shepherd.dev/github/rasuvaeff/outbox-webhooks-bridge/level.svg)](https://shepherd.dev/github/rasuvaeff/outbox-webhooks-bridge)
[![License](https://img.shields.io/badge/license-BSD--3--Clause-blue.svg)](LICENSE.md)
[Русская версия](README.ru.md)

Bridges `rasuvaeff/outbox` and `rasuvaeff/webhooks` for durable at-least-once webhook delivery. Each outbox message is converted to a `WebhookEvent` and dispatched to configured endpoints via an injected `WebhookDispatcher`.

> Using an AI coding assistant? [llms.txt](llms.txt) has a compact API reference designed for LLMs.

## Requirements

- PHP 8.3–8.6
- `rasuvaeff/outbox` ^1.0
- `rasuvaeff/webhooks` ^1.0
- A `WebhookDeliveryStorage` implementation (e.g. `yii3-webhooks-db`)

## Installation

```bash
composer require rasuvaeff/outbox-webhooks-bridge
```

## Usage

### 1. Configure endpoints

```php
use Rasuvaeff\OutboxWebhooksBridge\ConfigWebhookEndpointProvider;
use Rasuvaeff\Webhooks\WebhookEndpoint;

$endpointProvider = new ConfigWebhookEndpointProvider(map: [
    'order.created' => [
        new WebhookEndpoint(url: 'https://partner-a.example.com/hooks', secret: 'secret-a'),
        new WebhookEndpoint(url: 'https://partner-b.example.com/hooks', secret: 'secret-b'),
    ],
    'order.paid' => [
        new WebhookEndpoint(url: 'https://partner-a.example.com/hooks', secret: 'secret-a'),
    ],
]);
```

### 2. Wire the publisher

```php
use Rasuvaeff\OutboxWebhooksBridge\OutboxWebhookPublisher;

$publisher = new OutboxWebhookPublisher(
    dispatcher: $dispatcher,        // your WebhookDispatcher impl
    endpointProvider: $endpointProvider,
    deliveryStorage: $deliveryStorage, // e.g. DbWebhookDeliveryStorage
);
```

### 3. Run the outbox processor

```php
use Rasuvaeff\Outbox\Processor;
use Rasuvaeff\Outbox\RetryPolicy;

$processor = new Processor(
    storage: $outboxStorage,
    publisher: $publisher,
    retryPolicy: new RetryPolicy(maxAttempts: 5, delaySeconds: 60),
    clock: $clock,
    types: $endpointProvider->configuredTypes(),   // only what has endpoints
);

// In a background worker or console command:
$result = $processor->process();
```

`process()` takes no arguments; what the processor claims is decided by
`types:` at construction. Leave it out and it claims **every** pending
message in the storage, whatever its type — see the next section before
doing that on an outbox other consumers read from.

### Sharing an outbox with other consumers

`OutboxWebhookPublisher` treats a message type with no configured endpoints
as delivered: `publish()` returns, the `Processor` calls `markPublished()`,
and the message is gone. That is harmless while webhooks are the only
consumer. It is data loss the moment another consumer claims from the same
storage by type — a `ClickHouseOutboxExporter` from
`rasuvaeff/yii3-outbox-clickhouse`, for instance, claims only the types it
routes, but an unscoped `Processor` claims everything, including those, and
the publisher acknowledges them with zero deliveries. Nothing logs it and no
alert fires.

Scope the processor to the types the publisher owns. With
any `WebhookEndpointProvider` that is one call — `configuredTypes()` lists
every type that has at least one endpoint:

```php
$processor = new Processor(
    storage: $outboxStorage,
    publisher: $publisher,
    retryPolicy: $policy,
    clock: $clock,
    types: $endpointProvider->configuredTypes(),
);
```

The scope reaches the storage's `claimReady()`, so a foreign message is never even
seen. Two further lines of defence, for when the scope cannot be trusted to
stay in step with the endpoint map:

- **A dedicated storage.** Give webhook-bound messages their own table
  (`outbox-pdo` takes the name as a constructor argument, `yii3-outbox-db`
  through `OutboxTableName`) and run this `Processor` on that storage only.
- **A guarding publisher.** Wrap `OutboxWebhookPublisher` in a
  `PublisherInterface` that throws `PublishException` for any type outside an
  allow-list. Such a message is retried and eventually marked `Failed` rather
  than silently acknowledged — visible, and recoverable.

```php
final readonly class OwnedTypesPublisher implements PublisherInterface
{
    /** @param list<string> $types */
    public function __construct(
        private PublisherInterface $inner,
        private array $types,
    ) {}

    public function publish(OutboxMessage $message): void
    {
        if (!in_array($message->getType(), $this->types, true)) {
            throw new PublishException(
                message: sprintf('Message type "%s" is not owned by the webhook publisher', $message->getType()),
                outboxMessage: $message,
            );
        }

        $this->inner->publish($message);
    }
}
```

### Behaviour

| Situation | Result |
|---|---|
| Dispatcher returns `Delivered` | Delivery saved; message marked published |
| Dispatcher returns anything but `Delivered`, `Failed` included | Delivery saved as `Failed`; `PublishException` thrown → outbox retries |
| Dispatcher throws | `PublishException` thrown → outbox retries |
| No endpoints for type | Silent success (zero deliveries, message published) — see [Sharing an outbox](#sharing-an-outbox-with-other-consumers) |
| Multiple endpoints, one fails | All dispatched; `PublishException` thrown → all retried |
| The message id cannot be a webhook event id | Nothing dispatched, no delivery record; a terminal `PublishException` → the message is `Failed` at once — see [Message ids](#message-ids) |

The publisher owns the delivery record. For every endpoint and every call it
creates a `WebhookDelivery`, passes it to `WebhookDispatcher::dispatch()` for
the attempt and stores what comes back. A dispatcher written for a webhook
worker leaves a failed attempt `Pending`, for that worker to retry; here the
retry is the outbox's, so such a delivery fails the message and is stored as
`Failed`.

### Message ids

The outbox message id becomes the webhook event id. The outbox takes any
non-empty string; a webhook event takes 1 to 255 printable ASCII characters
with no space at either end, because the id travels in an HTTP header and is
signed. Ids from the default generator, UUIDs, ULIDs and ids like
`order.created:42` all fit.

A message whose id does not fit is marked `Failed` on its first attempt and the
rest of the batch goes on. Requeueing it does not help: the id is what is
wrong. Record the event again under a valid id. With `StandardWebhooksSigner`
an id must not contain a `.` either; the signer refuses it, and the message is
retried until its attempts run out.

### Retry is all-or-nothing across endpoints

Fan-out has no partial state. If a type maps to five endpoints and the fifth
fails, `publish()` throws — and the outbox retries **the message**, not the one
endpoint. The next attempt dispatches to all five again, so the four that already
succeeded receive the event a second time.

This is deliberate: the bridge keeps no per-endpoint delivery cursor, and adding
one would duplicate state that `WebhookDeliveryStorage` already records. But it
has consequences you must design for:

| Consequence | What to do |
|---|---|
| Healthy endpoints get duplicates whenever any sibling fails | Receivers **must** deduplicate on the event id — see below. This is a requirement, not a recommendation |
| `WebhookDeliveryStorage` gets a second row for an endpoint that already succeeded | Do not put a unique constraint on `(event_id, endpoint_url)`. It will raise a duplicate-key error on a perfectly normal retry, and that error surfaces as a delivery failure rather than as the schema problem it is |
| One permanently broken endpoint keeps the whole message retrying | The message reaches `Failed` after `maxAttempts` and stops — but every attempt until then re-delivers to the healthy endpoints. Keep `maxAttempts` low, or give a flaky endpoint its own message type so its failures cannot drag siblings along |

### Event id dedup

The outbox message id is reused as the `WebhookEvent` id, unchanged. On retry —
including the all-or-nothing retry above — the same id is sent again, which is
what makes receiver-side deduplication possible at all.

Receivers must key idempotency on that id. It travels in the `X-Webhook-Id`
header when your dispatcher signs with `HmacSha256Signer` from `rasuvaeff/webhooks`;
with a different dispatcher, make sure the id is transmitted somehow, or
receivers have nothing to deduplicate on.

Two further contract details worth knowing:

- **`occurredAt` is the outbox message's `createdAt`**, not the moment of the
  delivery attempt. A receiver measuring an SLA from `occurredAt` measures from
  when the event happened, which is correct — but on a backlogged outbox a
  perfectly healthy delivery can look overdue. Use the transport timestamp if
  you want delivery latency.
- **Retry lives in the outbox, not in `rasuvaeff/webhooks`.** `WebhookRetryPolicy`
  from that package is not used here; `Processor`'s `RetryPolicy` is the only
  retry loop. Configuring both means two schedules for the same event.

### Custom endpoint provider

Implement `WebhookEndpointProvider` to load endpoints from a database, cache, or
any runtime source:

```php
use Rasuvaeff\OutboxWebhooksBridge\WebhookEndpointProvider;
use Rasuvaeff\Webhooks\WebhookEndpoint;

final readonly class DbWebhookEndpointProvider implements WebhookEndpointProvider
{
    public function __construct(private \PDO $db) {}

    public function getEndpointsForType(string $type): array
    {
        // SELECT url, secret FROM webhook_endpoints WHERE event_type = ? AND active
    }

    public function configuredTypes(): array
    {
        // SELECT DISTINCT event_type FROM webhook_endpoints WHERE active
    }
}
```

`configuredTypes()` is the list of message types that have at least one
endpoint. Pass it to the `Processor` as `types:` — see
[Sharing an outbox](#sharing-an-outbox-with-other-consumers). The processor
reads it once, at construction: a long-running worker picks up a newly
registered event type on its next restart, so build the processor per pass
when the set of types changes at runtime. An empty list claims nothing: the
messages stay `Pending` until a processor is built with a list that names their
type. Leaving `types:` out is different — that claims every type.

## Security

- Secrets are never stored in `WebhookDelivery` (comes from `rasuvaeff/webhooks`).
- Use `HmacSha256Signer` (from `rasuvaeff/webhooks`) as your `WebhookDispatcher`'s
  signer to authenticate outbound requests.
- Receivers should validate the signature via `WebhookVerifier` and use
  `ReplayGuard` against nonce replay.
- Endpoint URLs are masked before they enter a `PublishException` message. The
  outbox `Processor` logs that message verbatim, so an endpoint carrying a
  credential in its query string (`?access_token=…`) or in its userinfo
  component (`https://user:pass@…`) would otherwise end up in every log sink the
  application has. Scheme, host, port, path and query keys survive — the log
  line stays diagnosable; query values, the password and the fragment are
  replaced with `***`. Prefer sending credentials as headers configured on the
  `WebhookDispatcher` all the same: masking is a safety net, not a licence.
- The upstream half of that message is scrubbed too. A failure line is
  `<masked endpoint>: <upstream error>`, and the upstream part is text this
  package did not write — a delivery's `getLastError()`, or the message of
  whatever the dispatcher threw. A PSR-18 client routinely puts the whole
  request URI into it (`cURL error 7: Failed to connect ... for
  https://host/e?access_token=…`), so masking only the endpoint would put the
  credential straight back into the log. Every secret the endpoint URL carries
  is removed from that text wherever it appears, percent-encoded or not. A short
  query value (`?page=1`) makes this over-redact the text around it, which is
  the cheaper of the two mistakes.

### Showing delivery rows: `UrlMasker`

`webhook_deliveries` stores `endpoint_url` and `last_error` — both carry the
endpoint's secrets, and whatever renders them (an operator page, an admin view,
an API) needs the same redaction the bridge applies to its logs. `UrlMasker` is
public API for exactly that; use it instead of a local copy:

```php
use Rasuvaeff\OutboxWebhooksBridge\UrlMasker;

UrlMasker::mask('https://user:pass@host/e?access_token=secret&page=2#frag');
// 'https://user:***@host/e?access_token=***&page=***#***'

UrlMasker::scrub($delivery->lastError, $delivery->endpointUrl);
// every secret the URL carries is removed from the error text,
// percent-encoded or not, and the URL itself appears masked
```

Both are pure static functions; masking keeps scheme, host, port, path and
query keys so the output stays diagnosable, and replaces the userinfo password,
query values and the fragment with `***`.

## Examples

See [`examples/`](examples/) for runnable scripts.

## Development

```bash
docker run --rm -v "$PWD":/app -w /app composer:2 composer build
docker run --rm -v "$PWD":/app -w /app composer:2 composer cs:fix
docker run --rm -v "$PWD":/app -w /app composer:2 composer test
```

## License

BSD-3-Clause. See [LICENSE.md](LICENSE.md).
