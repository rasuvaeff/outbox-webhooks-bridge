<?php

declare(strict_types=1);

namespace Rasuvaeff\OutboxWebhooksBridge;

use Rasuvaeff\Webhooks\WebhookEndpoint;

/**
 * Returns the webhook endpoints that should receive delivery for a given
 * outbox message type. An empty list means the message type has no webhook
 * subscribers; the publisher treats this as a no-op and succeeds silently.
 *
 * @api
 */
interface WebhookEndpointProvider
{
    /**
     * @return list<WebhookEndpoint>
     */
    public function getEndpointsForType(string $type): array;

    /**
     * The message types that have at least one endpoint — what a `Processor`
     * over a shared storage must be scoped to (`types:`), so it never claims a
     * message the publisher would acknowledge with zero deliveries.
     *
     * A type listed here may still have lost its endpoints by the time its
     * message is published; the reverse — an endpoint for a type that is not
     * listed — must not happen, or that type is never delivered.
     *
     * An empty list means nothing is served. Do not pass an empty list on as
     * `Processor(types: [])`: there it means "every type".
     *
     * @return list<string>
     */
    public function configuredTypes(): array;
}
