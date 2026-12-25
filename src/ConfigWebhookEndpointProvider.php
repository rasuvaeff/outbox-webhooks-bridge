<?php

declare(strict_types=1);

namespace Rasuvaeff\OutboxWebhooksBridge;

use Rasuvaeff\Webhooks\WebhookEndpoint;

/**
 * Endpoint provider backed by a plain PHP array. Suitable for static
 * configuration — use a database-backed provider when endpoints change at
 * runtime.
 *
 * @api
 */
final readonly class ConfigWebhookEndpointProvider implements WebhookEndpointProvider
{
    /**
     * @param array<string, list<WebhookEndpoint>> $map  message-type → endpoints
     */
    public function __construct(
        private array $map = [],
    ) {}

    #[\Override]
    public function getEndpointsForType(string $type): array
    {
        return $this->map[$type] ?? [];
    }

    /**
     * The keys of the map whose list of endpoints is not empty.
     */
    #[\Override]
    public function configuredTypes(): array
    {
        $types = [];

        foreach ($this->map as $type => $endpoints) {
            if ($endpoints !== []) {
                $types[] = $type;
            }
        }

        return $types;
    }
}
