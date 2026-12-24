<?php

declare(strict_types=1);

namespace Rasuvaeff\OutboxWebhooksBridge\Tests;

use DateTimeImmutable;
use Rasuvaeff\Outbox\OutboxMessage;
use Rasuvaeff\Outbox\PublishException;
use Rasuvaeff\OutboxWebhooksBridge\ConfigWebhookEndpointProvider;
use Rasuvaeff\OutboxWebhooksBridge\OutboxWebhookPublisher;
use Rasuvaeff\Webhooks\InMemoryDeliveryStorage;
use Rasuvaeff\Webhooks\WebhookDelivery;
use Rasuvaeff\Webhooks\WebhookDeliveryStatus;
use Rasuvaeff\Webhooks\WebhookEndpoint;
use Rasuvaeff\Webhooks\WebhookEvent;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Lifecycle\BeforeTest;
use Testo\Test;

#[Test]
#[Covers(OutboxWebhookPublisher::class)]
final class OutboxWebhookPublisherTest
{
    private InMemoryDeliveryStorage $storage;
    private WebhookEndpoint $endpoint;

    #[BeforeTest]
    public function setUp(): void
    {
        $this->storage = new InMemoryDeliveryStorage();
        $this->endpoint = new WebhookEndpoint(url: 'https://example.com/hooks', secret: 'secret');
    }

    public function succeedsWhenDispatcherReturnsDeliveredDelivery(): void
    {
        $dispatcher = (new FakeWebhookDispatcher())->whenDispatch(
            static fn(WebhookEvent $event, WebhookEndpoint $endpoint, WebhookDelivery $delivery): WebhookDelivery
                => $delivery
                    ->withStatus(WebhookDeliveryStatus::Delivered),
        );

        $provider = new ConfigWebhookEndpointProvider(map: ['order.created' => [$this->endpoint]]);
        $publisher = new OutboxWebhookPublisher(
            dispatcher: $dispatcher,
            endpointProvider: $provider,
            deliveryStorage: $this->storage,
        );

        $publisher->publish($this->makeMessage(type: 'order.created'));

        Assert::count($this->storage, 1);
    }

    public function succeedsSilentlyWhenNoEndpointsConfigured(): void
    {
        $dispatcher = new FakeWebhookDispatcher();

        $publisher = new OutboxWebhookPublisher(
            dispatcher: $dispatcher,
            endpointProvider: new ConfigWebhookEndpointProvider(),
            deliveryStorage: $this->storage,
        );

        $publisher->publish($this->makeMessage(type: 'order.created'));

        Assert::count($this->storage, 0);
    }

    public function throwsPublishExceptionWhenDeliveryStatusIsFailed(): void
    {
        $dispatcher = (new FakeWebhookDispatcher())->whenDispatch(
            static fn(WebhookEvent $event, WebhookEndpoint $endpoint, WebhookDelivery $delivery): WebhookDelivery
                => $delivery
                    ->withStatus(WebhookDeliveryStatus::Failed),
        );

        $provider = new ConfigWebhookEndpointProvider(map: ['order.created' => [$this->endpoint]]);
        $publisher = new OutboxWebhookPublisher(
            dispatcher: $dispatcher,
            endpointProvider: $provider,
            deliveryStorage: $this->storage,
        );

        try {
            $publisher->publish($this->makeMessage(type: 'order.created'));
            Assert::fail('Expected PublishException');
        } catch (PublishException $e) {
            Assert::string($e->getMessage())->contains('Webhook delivery failed for 1 endpoint(s)');
            Assert::same($e->getOutboxMessage()->getType(), 'order.created');
        }
    }

    public function throwsPublishExceptionWhenDispatcherThrows(): void
    {
        $dispatcher = (new FakeWebhookDispatcher())->whenDispatch(
            static fn(): never => throw new \RuntimeException('Connection refused'),
        );

        $provider = new ConfigWebhookEndpointProvider(map: ['order.created' => [$this->endpoint]]);
        $publisher = new OutboxWebhookPublisher(
            dispatcher: $dispatcher,
            endpointProvider: $provider,
            deliveryStorage: $this->storage,
        );

        try {
            $publisher->publish($this->makeMessage(type: 'order.created'));
            Assert::fail('Expected PublishException');
        } catch (PublishException $e) {
            Assert::string($e->getMessage())->contains('Connection refused');
        }
    }

    public function includesUnknownErrorInMessageWhenLastErrorIsNull(): void
    {
        $dispatcher = (new FakeWebhookDispatcher())->whenDispatch(
            static fn(WebhookEvent $event, WebhookEndpoint $endpoint, WebhookDelivery $delivery): WebhookDelivery
                => $delivery
                    ->withStatus(WebhookDeliveryStatus::Failed),
        );

        $provider = new ConfigWebhookEndpointProvider(map: ['order.created' => [$this->endpoint]]);
        $publisher = new OutboxWebhookPublisher(
            dispatcher: $dispatcher,
            endpointProvider: $provider,
            deliveryStorage: $this->storage,
        );

        try {
            $publisher->publish($this->makeMessage(type: 'order.created'));
            Assert::fail('Expected PublishException');
        } catch (PublishException $e) {
            Assert::string($e->getMessage())->contains('unknown error');
        }
    }

    public function includesActualLastErrorInMessageWhenSet(): void
    {
        $dispatcher = (new FakeWebhookDispatcher())->whenDispatch(
            static fn(WebhookEvent $event, WebhookEndpoint $endpoint, WebhookDelivery $delivery): WebhookDelivery
                => $delivery
                    ->withAttempt(new DateTimeImmutable(), 'HTTP 503 Service Unavailable')
                    ->withStatus(WebhookDeliveryStatus::Failed),
        );

        $provider = new ConfigWebhookEndpointProvider(map: ['order.created' => [$this->endpoint]]);
        $publisher = new OutboxWebhookPublisher(
            dispatcher: $dispatcher,
            endpointProvider: $provider,
            deliveryStorage: $this->storage,
        );

        try {
            $publisher->publish($this->makeMessage(type: 'order.created'));
            Assert::fail('Expected PublishException');
        } catch (PublishException $e) {
            Assert::string($e->getMessage())->contains('HTTP 503 Service Unavailable');
        }
    }

    public function savesDeliveryBeforeThrowingOnFailedStatus(): void
    {
        $dispatcher = (new FakeWebhookDispatcher())->whenDispatch(
            static fn(WebhookEvent $event, WebhookEndpoint $endpoint, WebhookDelivery $delivery): WebhookDelivery
                => $delivery
                    ->withStatus(WebhookDeliveryStatus::Failed),
        );

        $provider = new ConfigWebhookEndpointProvider(map: ['order.created' => [$this->endpoint]]);
        $publisher = new OutboxWebhookPublisher(
            dispatcher: $dispatcher,
            endpointProvider: $provider,
            deliveryStorage: $this->storage,
        );

        try {
            $publisher->publish($this->makeMessage(type: 'order.created'));
        } catch (PublishException) {
        }

        Assert::count($this->storage, 1);
    }

    public function dispatchesToAllEndpointsAndCollectsFailures(): void
    {
        $ep2 = new WebhookEndpoint(url: 'https://b.example.com/hook', secret: 'secret-b');

        $dispatcher = (new FakeWebhookDispatcher())->whenDispatch(
            static fn(WebhookEvent $event, WebhookEndpoint $endpoint, WebhookDelivery $delivery): WebhookDelivery
                => $delivery
                    ->withStatus(WebhookDeliveryStatus::Delivered),
        );

        $provider = new ConfigWebhookEndpointProvider(map: [
            'order.created' => [$this->endpoint, $ep2],
        ]);
        $publisher = new OutboxWebhookPublisher(
            dispatcher: $dispatcher,
            endpointProvider: $provider,
            deliveryStorage: $this->storage,
        );

        $publisher->publish($this->makeMessage(type: 'order.created'));

        Assert::count($this->storage, 2);
    }

    public function convertsMessageIdToEventId(): void
    {
        $capturedEvent = null;
        $dispatcher = (new FakeWebhookDispatcher())->whenDispatch(
            function (WebhookEvent $event, WebhookEndpoint $endpoint, WebhookDelivery $delivery) use (&$capturedEvent): WebhookDelivery {
                $capturedEvent = $event;

                return $delivery
                    ->withStatus(WebhookDeliveryStatus::Delivered);
            },
        );

        $provider = new ConfigWebhookEndpointProvider(map: ['order.created' => [$this->endpoint]]);
        $publisher = new OutboxWebhookPublisher(
            dispatcher: $dispatcher,
            endpointProvider: $provider,
            deliveryStorage: $this->storage,
        );

        $message = $this->makeMessage(type: 'order.created');
        $publisher->publish($message);

        Assert::notNull($capturedEvent);
        Assert::same($capturedEvent->getId(), $message->getId());
        Assert::same($capturedEvent->getType(), 'order.created');
        Assert::same($capturedEvent->getPayload(), '{"key":"value"}');
    }

    public function masksTheEndpointQueryStringInTheFailureMessage(): void
    {
        $endpoint = new WebhookEndpoint(url: 'https://hooks.example.com/e?access_token=s3cret-token', secret: 'secret');

        $dispatcher = (new FakeWebhookDispatcher())->whenDispatch(
            static fn(WebhookEvent $event, WebhookEndpoint $endpoint, WebhookDelivery $delivery): WebhookDelivery
                => $delivery
                    ->withAttempt(new DateTimeImmutable(), 'HTTP 500')
                    ->withStatus(WebhookDeliveryStatus::Failed),
        );

        $publisher = new OutboxWebhookPublisher(
            dispatcher: $dispatcher,
            endpointProvider: new ConfigWebhookEndpointProvider(map: ['order.created' => [$endpoint]]),
            deliveryStorage: $this->storage,
        );

        try {
            $publisher->publish($this->makeMessage(type: 'order.created'));
            Assert::fail('Expected PublishException');
        } catch (PublishException $e) {
            Assert::string($e->getMessage())
                ->contains('https://hooks.example.com/e?access_token=***')
                ->contains('HTTP 500');
            Assert::false(str_contains($e->getMessage(), 's3cret-token'));
        }
    }

    public function masksTheEndpointUrlWhenTheDispatcherThrows(): void
    {
        // A credential in the query string: webhooks 2.0 rejects userinfo
        // credentials at construction, so a 2.x application can only carry
        // them here. The userinfo masking itself is covered by UrlMaskerTest.
        $endpoint = new WebhookEndpoint(url: 'https://hooks.example.com/e?access_token=s3cret-token', secret: 'secret');

        $dispatcher = (new FakeWebhookDispatcher())->whenDispatch(
            static fn(): never => throw new \RuntimeException('Connection refused'),
        );

        $publisher = new OutboxWebhookPublisher(
            dispatcher: $dispatcher,
            endpointProvider: new ConfigWebhookEndpointProvider(map: ['order.created' => [$endpoint]]),
            deliveryStorage: $this->storage,
        );

        try {
            $publisher->publish($this->makeMessage(type: 'order.created'));
            Assert::fail('Expected PublishException');
        } catch (PublishException $e) {
            Assert::string($e->getMessage())->contains('https://hooks.example.com/e?access_token=***');
            Assert::false(str_contains($e->getMessage(), 's3cret-token'));
        }
    }

    public function scrubsTheCredentialOutOfTheUpstreamDeliveryError(): void
    {
        // The endpoint this class interpolates is masked, but getLastError() is
        // text the dispatcher wrote, and a PSR-18 client puts the whole request
        // URI into it. Appending it verbatim put the credential back in the log.
        $url = 'https://hooks.example.com/e?access_token=s3cret-token';
        $endpoint = new WebhookEndpoint(url: $url, secret: 'secret');

        $dispatcher = (new FakeWebhookDispatcher())->whenDispatch(
            static fn(WebhookEvent $event, WebhookEndpoint $endpoint, WebhookDelivery $delivery): WebhookDelivery
                => $delivery
                    ->withAttempt(new DateTimeImmutable(), 'cURL error 7: Failed to connect for ' . $url)
                    ->withStatus(WebhookDeliveryStatus::Failed),
        );

        $publisher = new OutboxWebhookPublisher(
            dispatcher: $dispatcher,
            endpointProvider: new ConfigWebhookEndpointProvider(map: ['order.created' => [$endpoint]]),
            deliveryStorage: $this->storage,
        );

        try {
            $publisher->publish($this->makeMessage(type: 'order.created'));
            Assert::fail('Expected PublishException');
        } catch (PublishException $e) {
            Assert::false(str_contains($e->getMessage(), 's3cret-token'));
            Assert::string($e->getMessage())
                ->contains('cURL error 7: Failed to connect')
                ->contains('hooks.example.com');
        }
    }

    public function scrubsTheCredentialOutOfTheThrownExceptionMessage(): void
    {
        $url = 'https://hooks.example.com/e?access_token=s3cret-token';
        $endpoint = new WebhookEndpoint(url: $url, secret: 'secret');

        $dispatcher = (new FakeWebhookDispatcher())->whenDispatch(
            static fn(): never => throw new \RuntimeException('cURL error 6: Could not resolve host for ' . $url),
        );

        $publisher = new OutboxWebhookPublisher(
            dispatcher: $dispatcher,
            endpointProvider: new ConfigWebhookEndpointProvider(map: ['order.created' => [$endpoint]]),
            deliveryStorage: $this->storage,
        );

        try {
            $publisher->publish($this->makeMessage(type: 'order.created'));
            Assert::fail('Expected PublishException');
        } catch (PublishException $e) {
            Assert::false(str_contains($e->getMessage(), 's3cret-token'));
            Assert::string($e->getMessage())
                ->contains('cURL error 6: Could not resolve host')
                ->contains('hooks.example.com');
        }
    }

    /**
     * The record of a delivery is the publisher's: the dispatcher gets a fresh
     * pending one for exactly this event and endpoint, and what is stored is
     * that same record with the attempt the dispatcher wrote on it.
     */
    public function handsTheDispatcherAFreshDeliveryAndStoresThatRecord(): void
    {
        $received = [];
        $dispatcher = (new FakeWebhookDispatcher())->whenDispatch(
            static function (WebhookEvent $event, WebhookEndpoint $endpoint, WebhookDelivery $delivery) use (&$received): WebhookDelivery {
                $received[] = $delivery;

                return $delivery
                    ->withAttempt(new \DateTimeImmutable('2026-06-11 12:00:05'))
                    ->withStatus(WebhookDeliveryStatus::Delivered);
            },
        );
        $publisher = new OutboxWebhookPublisher(
            dispatcher: $dispatcher,
            endpointProvider: new ConfigWebhookEndpointProvider(map: ['order.created' => [$this->endpoint]]),
            deliveryStorage: $this->storage,
        );
        $message = $this->makeMessage(type: 'order.created');

        $publisher->publish($message);

        Assert::count($received, 1);
        Assert::same($received[0]->getEventId(), $message->getId());
        Assert::same($received[0]->getEventType(), 'order.created');
        Assert::same($received[0]->getEndpointUrl(), 'https://example.com/hooks');
        Assert::same($received[0]->getStatus(), WebhookDeliveryStatus::Pending);
        Assert::same($received[0]->getAttempts(), 0);
        $stored = $this->storage->getById($received[0]->getId());
        Assert::same($stored?->getStatus(), WebhookDeliveryStatus::Delivered);
        Assert::same($stored?->getAttempts(), 1);
    }

    /**
     * A dispatcher written for a webhook worker leaves a failed attempt
     * `Pending` for that worker to retry. Here the retry is the outbox's, so
     * anything short of `Delivered` fails the message, and the record is
     * closed as `Failed` rather than left for a worker that does not exist.
     */
    public function aDeliveryLeftPendingByTheDispatcherFailsTheMessage(): void
    {
        $dispatcher = (new FakeWebhookDispatcher())->whenDispatch(
            static fn(WebhookEvent $event, WebhookEndpoint $endpoint, WebhookDelivery $delivery): WebhookDelivery
                => $delivery->withAttempt(new \DateTimeImmutable('2026-06-11 12:00:05'), 'HTTP 503'),
        );
        $publisher = new OutboxWebhookPublisher(
            dispatcher: $dispatcher,
            endpointProvider: new ConfigWebhookEndpointProvider(map: ['order.created' => [$this->endpoint]]),
            deliveryStorage: $this->storage,
        );

        $thrown = null;

        try {
            $publisher->publish($this->makeMessage(type: 'order.created'));
        } catch (PublishException $e) {
            $thrown = $e;
        }

        Assert::same($thrown?->getMessage(), 'Webhook delivery failed for 1 endpoint(s): https://example.com/hooks: HTTP 503');
        Assert::same($this->storage->findPending(), []);
        $stored = iterator_to_array($this->storage);
        Assert::count($stored, 1);
        Assert::same(array_values($stored)[0]->getStatus(), WebhookDeliveryStatus::Failed);
        Assert::same(array_values($stored)[0]->getLastError(), 'HTTP 503');
    }

    private function makeMessage(string $type): OutboxMessage
    {
        return OutboxMessage::create(
            type: $type,
            payload: '{"key":"value"}',
            createdAt: new DateTimeImmutable('2026-06-19 12:00:00'),
        );
    }
}
