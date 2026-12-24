<?php

declare(strict_types=1);

namespace Rasuvaeff\OutboxWebhooksBridge\Tests;

use Closure;
use Rasuvaeff\Webhooks\WebhookDelivery;
use Rasuvaeff\Webhooks\WebhookDispatcher;
use Rasuvaeff\Webhooks\WebhookEndpoint;
use Rasuvaeff\Webhooks\WebhookEvent;

/**
 * @internal
 */
final class FakeWebhookDispatcher implements WebhookDispatcher
{
    private ?Closure $dispatchCallback = null;
    private int $dispatchCount = 0;

    public function whenDispatch(Closure $callback): self
    {
        $this->dispatchCallback = $callback;

        return $this;
    }

    #[\Override]
    public function dispatch(WebhookEvent $event, WebhookEndpoint $endpoint, WebhookDelivery $delivery): WebhookDelivery
    {
        $this->dispatchCount++;

        if ($this->dispatchCallback !== null) {
            return ($this->dispatchCallback)($event, $endpoint, $delivery);
        }

        return $delivery
            ->withStatus(\Rasuvaeff\Webhooks\WebhookDeliveryStatus::Delivered);
    }

    public function getDispatchCount(): int
    {
        return $this->dispatchCount;
    }
}
