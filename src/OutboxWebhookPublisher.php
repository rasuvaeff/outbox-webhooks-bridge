<?php

declare(strict_types=1);

namespace Rasuvaeff\OutboxWebhooksBridge;

use Rasuvaeff\Outbox\OutboxMessage;
use Rasuvaeff\Outbox\PublisherInterface;
use Rasuvaeff\Outbox\PublishException;
use Rasuvaeff\Webhooks\WebhookDelivery;
use Rasuvaeff\Webhooks\WebhookDeliveryStatus;
use Rasuvaeff\Webhooks\WebhookDeliveryStorage;
use Rasuvaeff\Webhooks\WebhookDispatcher;
use Rasuvaeff\Webhooks\WebhookEvent;

/**
 * Implements {@see PublisherInterface} by converting each outbox message into
 * a {@see WebhookEvent} and dispatching it to every matching endpoint from the
 * {@see WebhookEndpointProvider}. Each dispatch result is persisted via
 * {@see WebhookDeliveryStorage}.
 *
 * The publisher owns the delivery record: it creates one per endpoint and per
 * call, hands it to the dispatcher for the attempt, and stores what comes
 * back. A delivery that did not come back `Delivered` is a failed one here,
 * whatever status the dispatcher left on it — the retry lives in the outbox,
 * so a record still `Pending` would only wait for a webhook worker that is
 * not part of this pipeline. It is stored as `Failed`.
 *
 * If any endpoint delivery fails the method throws {@see PublishException} so
 * the outbox {@see \Rasuvaeff\Outbox\Processor} can retry later. Because
 * delivery is all-or-nothing per message, already-delivered endpoints receive
 * the event again on retry — use idempotency keys on the receiver side to
 * deduplicate.
 *
 * When no endpoints are configured for a message type the method succeeds
 * silently (the message is treated as published with zero deliveries).
 *
 * Endpoint URLs are put into the {@see PublishException} message through
 * {@see UrlMasker}: the failure message ends up in the worker log, and an
 * endpoint may carry a credential in its query string.
 *
 * @api
 */
final readonly class OutboxWebhookPublisher implements PublisherInterface
{
    public function __construct(
        private WebhookDispatcher $dispatcher,
        private WebhookEndpointProvider $endpointProvider,
        private WebhookDeliveryStorage $deliveryStorage,
    ) {}

    #[\Override]
    public function publish(OutboxMessage $message): void
    {
        $endpoints = $this->endpointProvider->getEndpointsForType($message->getType());

        if ($endpoints === []) {
            return;
        }

        try {
            $event = new WebhookEvent(
                id: $message->getId(),
                type: $message->getType(),
                payload: $message->getPayload(),
                occurredAt: $message->getCreatedAt(),
            );
        } catch (\InvalidArgumentException $e) {
            // The outbox takes any non-empty id, a webhook event does not. No
            // retry changes an id, so the failure is terminal; and anything but
            // a PublishException would read as a bug to the Processor and abort
            // the batch. The id itself stays out of the message: it may hold a
            // line break, and the Processor logs this text.
            throw PublishException::terminal(
                message: 'Outbox message cannot be sent as a webhook event: ' . $e->getMessage(),
                outboxMessage: $message,
                previous: $e,
            );
        }

        $failures = [];

        foreach ($endpoints as $endpoint) {
            try {
                $delivery = $this->dispatcher->dispatch(
                    event: $event,
                    endpoint: $endpoint,
                    delivery: WebhookDelivery::create(event: $event, endpoint: $endpoint),
                );

                if ($delivery->getStatus() === WebhookDeliveryStatus::Delivered) {
                    $this->deliveryStorage->save(delivery: $delivery);

                    continue;
                }

                $this->deliveryStorage->save(delivery: $delivery->withStatus(WebhookDeliveryStatus::Failed));
                $failures[] = $this->describeFailure($endpoint->getUrl(), $delivery->getLastError() ?? 'unknown error');
            } catch (\Throwable $e) {
                $failures[] = $this->describeFailure($endpoint->getUrl(), $e->getMessage());
            }
        }

        if ($failures !== []) {
            throw new PublishException(
                message: sprintf('Webhook delivery failed for %d endpoint(s): %s', count($failures), implode('; ', $failures)),
                outboxMessage: $message,
            );
        }
    }

    /**
     * The upstream half of the line is text this class did not write: a
     * delivery's `getLastError()`, or the message of whatever the dispatcher
     * threw. A PSR-18 client puts the whole request URI into that message, so
     * it is scrubbed rather than trusted — masking only the URL interpolated
     * here would leave the credential in the log anyway.
     */
    private function describeFailure(string $url, string $error): string
    {
        return sprintf('%s: %s', UrlMasker::mask($url), UrlMasker::scrub($error, $url));
    }
}
