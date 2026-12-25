<?php

declare(strict_types=1);

namespace Rasuvaeff\OutboxWebhooksBridge\Tests;

use DateTimeImmutable;
use Psr\Clock\ClockInterface;
use Rasuvaeff\Outbox\InMemoryStorage;
use Rasuvaeff\Outbox\OutboxMessage;
use Rasuvaeff\Outbox\OutboxStatus;
use Rasuvaeff\Outbox\Processor;
use Rasuvaeff\Outbox\PublishException;
use Rasuvaeff\Outbox\RetryPolicy;
use Rasuvaeff\OutboxWebhooksBridge\ConfigWebhookEndpointProvider;
use Rasuvaeff\OutboxWebhooksBridge\OutboxWebhookPublisher;
use Rasuvaeff\Webhooks\InMemoryDeliveryStorage;
use Rasuvaeff\Webhooks\WebhookDelivery;
use Rasuvaeff\Webhooks\WebhookDeliveryStatus;
use Rasuvaeff\Webhooks\WebhookEndpoint;
use Rasuvaeff\Webhooks\WebhookEvent;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Data\DataProvider;
use Testo\Test;

/**
 * The outbox accepts any non-empty message id; a webhook event does not,
 * because its id travels in a header and is signed. A message whose id cannot
 * be an event id must fail alone: anything but a `PublishException` reads as a
 * bug to the `Processor`, which then aborts the batch.
 */
#[Test]
#[Covers(OutboxWebhookPublisher::class)]
final class InvalidEventIdTest
{
    #[DataProvider('invalidIdProvider')]
    public function theMessageFailsAtOnceAndTheRestOfTheBatchIsDelivered(string $id): void
    {
        $dispatched = [];
        $deliveries = new InMemoryDeliveryStorage();
        $outbox = new InMemoryStorage();
        $outbox->save($this->message($id, createdAt: '2026-06-01 10:00:00'));
        $outbox->save($this->message('order-2', createdAt: '2026-06-01 10:00:01'));

        $result = $this->processor($outbox, $deliveries, $dispatched)->process();

        Assert::same([$result->published, $result->failed], [1, 1]);
        // failed on the first attempt, not after the three the policy allows
        Assert::same($outbox->getById($id)?->getStatus(), OutboxStatus::Failed);
        Assert::same($outbox->getById($id)?->getAttempts(), 1);
        Assert::same($outbox->getById('order-2')?->getStatus(), OutboxStatus::Published);
        Assert::same($dispatched, ['order-2']);
        Assert::count($deliveries, 1);
    }

    public static function invalidIdProvider(): iterable
    {
        yield 'a non-ASCII letter' => ['заказ-1'];
        yield 'a space at the end' => ['order-1 '];
        yield 'a line break' => ["order-1\r\nX-Injected: 1"];
        yield '256 characters' => [str_repeat('a', 256)];
    }

    public function theFailureIsTerminalNamesTheReasonAndNotTheId(): void
    {
        $dispatched = [];
        $message = $this->message("order-1\r\nforged log line");
        $thrown = null;

        try {
            $this->publisher(new InMemoryDeliveryStorage(), $dispatched)->publish($message);
        } catch (PublishException $e) {
            $thrown = $e;
        }

        Assert::instanceOf($thrown, PublishException::class);
        Assert::true($thrown->isTerminal());
        Assert::same($thrown->getOutboxMessage(), $message);
        Assert::instanceOf($thrown->getPrevious(), \InvalidArgumentException::class);
        Assert::same(
            $thrown->getMessage(),
            'Outbox message cannot be sent as a webhook event: Event id must be 1 to 255 printable ASCII characters with no space at either end',
        );
    }

    /**
     * With no endpoint there is no event to build, so the id does not matter.
     */
    public function aTypeWithoutEndpointsIsStillAcknowledgedWhateverTheId(): void
    {
        $dispatched = [];
        $deliveries = new InMemoryDeliveryStorage();

        $this->publisher($deliveries, $dispatched)->publish($this->message('заказ-1', type: 'order.archived'));

        Assert::same($dispatched, []);
        Assert::count($deliveries, 0);
    }

    /**
     * @param list<string> $dispatched collects the event ids that reached the dispatcher
     */
    private function processor(InMemoryStorage $outbox, InMemoryDeliveryStorage $deliveries, array &$dispatched): Processor
    {
        return new Processor(
            storage: $outbox,
            publisher: $this->publisher($deliveries, $dispatched),
            retryPolicy: new RetryPolicy(maxAttempts: 3, delaySeconds: 0),
            clock: new class implements ClockInterface {
                #[\Override]
                public function now(): DateTimeImmutable
                {
                    return new DateTimeImmutable('2026-06-01 12:00:00');
                }
            },
        );
    }

    /**
     * @param list<string> $dispatched
     */
    private function publisher(InMemoryDeliveryStorage $deliveries, array &$dispatched): OutboxWebhookPublisher
    {
        return new OutboxWebhookPublisher(
            dispatcher: (new FakeWebhookDispatcher())->whenDispatch(
                static function (WebhookEvent $event, WebhookEndpoint $endpoint, WebhookDelivery $delivery) use (&$dispatched): WebhookDelivery {
                    $dispatched[] = $event->getId();

                    return $delivery->withStatus(WebhookDeliveryStatus::Delivered);
                },
            ),
            endpointProvider: new ConfigWebhookEndpointProvider(map: [
                'order.created' => [new WebhookEndpoint(url: 'https://example.com/hooks', secret: 'secret')],
            ]),
            deliveryStorage: $deliveries,
        );
    }

    private function message(string $id, string $type = 'order.created', string $createdAt = '2026-06-01 10:00:00'): OutboxMessage
    {
        return new OutboxMessage(
            id: $id,
            type: $type,
            payload: '{}',
            status: OutboxStatus::Pending,
            createdAt: new DateTimeImmutable($createdAt),
        );
    }
}
