# AGENTS.md — outbox-webhooks-bridge

Guidance for AI agents working on this package. Read before changing code.

## What this is

`rasuvaeff/outbox-webhooks-bridge` bridges `rasuvaeff/outbox` and `rasuvaeff/webhooks`
to deliver durable at-least-once webhook notifications. It converts each
`OutboxMessage` into a `WebhookEvent` and dispatches it to configured endpoints
via an injected `WebhookDispatcher`. Namespace:
`Rasuvaeff\OutboxWebhooksBridge`.

Public API:
- `WebhookEndpointProvider` — interface: returns `list<WebhookEndpoint>` for a
  message type, and `configuredTypes()` — the types that have an endpoint, the
  scope a `Processor` must be given
- `ConfigWebhookEndpointProvider` — array-backed implementation for static config
- `OutboxWebhookPublisher` — implements `PublisherInterface`; the bridge core

The package provides no HTTP client and no Yii3 DI config — wiring is the
application's responsibility, and each app has its own `WebhookDispatcher`
implementation (PSR-18-based or custom).

## Golden rules

1. **Verification is mandatory.** Never claim "done" without a fresh green
   `composer build`. "Should work" does not count.
2. **No suppressions.** No `@psalm-suppress`, no baseline. Fix the root cause.
3. **Fanout is all-or-nothing per outbox message.** If any endpoint delivery
   fails, `OutboxWebhookPublisher::publish()` throws `PublishException` so the
   outbox `Processor` can retry the whole message. Receivers must be
   idempotent (use the event id for dedup). Never silently swallow failures.
4. **Only `Delivered` is a success.** The publisher creates the delivery
   record, the dispatcher records the attempt on it. A record that comes back
   `Pending` — what a dispatcher written for a webhook worker returns after a
   failed attempt — fails the message and is stored as `Failed`: nothing in
   this pipeline would ever retry a `Pending` row.
5. **Preserve the public contract.** Update README + tests with any API change.
- **CI steps live in [`rasuvaeff/ci`](https://github.com/rasuvaeff/ci).** The
  workflows here keep the jobs, their names and the PHP matrix, and call
  `rasuvaeff/ci/<action>@v1`. Fix a step there, not here. Job names are
  required checks and `release.yml` looks them up: do not rename them. Any
  other `uses:` must reference a 40-char commit SHA with a `# vN` comment.
  Verify with `zizmor --persona=auditor .github/`.

## Commands

No PHP/Composer on the host — run in Docker via the `composer:2` image.

```bash
docker run --rm -v "$PWD":/app -w /app composer:2 composer build
docker run --rm -v "$PWD":/app -w /app composer:2 composer cs:fix
docker run --rm -v "$PWD":/app -w /app composer:2 composer psalm
docker run --rm -v "$PWD":/app -w /app composer:2 composer test
docker run --rm -v "$PWD":/app -w /app composer:2 composer release-check
```

Or with Make:

```bash
make build
make cs-fix
make psalm
make test
make test-coverage
make mutation
make release-check
```

`composer.lock` is gitignored (library).
`make test-coverage` and `make mutation` bootstrap `pcov` inside the
`composer:2` container because the base image has no coverage driver.

## Invariants & gotchas

- `OutboxMessage.id` → `WebhookEvent.id` (used for dedup on the receiver side).
  The outbox takes any non-empty id, `WebhookEvent` does not (webhooks 1.0), so
  building the event can throw. That is turned into a **terminal**
  `PublishException`: a raw `InvalidArgumentException` reads as a bug to the
  `Processor`, which rethrows it and aborts the batch — one bad id would stop
  every message behind it, on every pass until its attempts run out. The id is not put into the message:
  it may hold a line break and the `Processor` logs that text.
  `InvalidEventIdTest` runs this through a real `Processor`.
- No endpoints for a type → silent success (zero deliveries, message marked
  published by the outbox `Processor`).
- Failed delivery status or dispatcher exception → `PublishException`; failed
  deliveries are still saved to `WebhookDeliveryStorage` before the exception
  propagates, so a retry-runner can act on them independently.
- This package does NOT bind `PublisherInterface` in a DI config — do not add
  `config/di.php`. The app wires the publisher to the outbox `Processor`.
- Code: `declare(strict_types=1)`, `final readonly class`, `#[\Override]`,
  explicit types.
- `examples/` is part of the public contract: keep scripts runnable and update
  `examples/README.md` when example usage changes.

## When you finish

- Update `README.md` **and `README.ru.md`** (both languages, same commit; and
  `examples/` if usage changed); update `CHANGELOG.md` when releasing.
- Re-run `composer build`; if the change affects the public API or release
  process, also run `make release-check`. Paste the output.
