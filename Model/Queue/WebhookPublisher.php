<?php

declare(strict_types=1);

namespace Emporiqa\ChatAssistant\Model\Queue;

use Magento\Framework\MessageQueue\PublisherInterface;
use Psr\Log\LoggerInterface;

/**
 * Queues ready-made webhook events: deletions (the item is gone by the time
 * a consumer runs), stock-only availability updates and order events.
 *
 * Message format: {"attempt": n, "since": t, "events": [...]}. WebhookConsumer also
 * accepts the bare event list queued by versions before 1.3.0.
 */
class WebhookPublisher
{
    private const TOPIC = 'emporiqa.webhook.send';

    public function __construct(
        private PublisherInterface $publisher,
        private LoggerInterface $logger,
    ) {}

    /**
     * Queue events. Never throws: a queueing problem must not break the
     * checkout, save or delete that produced the events.
     *
     * @param array<int, array<string, mixed>|object> $events
     */
    public function publish(array $events): void
    {
        if (empty($events)) {
            return;
        }

        try {
            $this->publishOrFail($events, 0, 0);

            $this->logger->debug('Emporiqa webhook events queued', [
                'events_count' => count($events),
            ]);
        } catch (\Throwable $e) {
            $this->logger->error('Failed to queue Emporiqa webhook events', [
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Queue events for another attempt. Throws when that fails, so the
     * consumer marks the current message as an error instead of dropping it.
     *
     * @param array<int, array<string, mixed>|object> $events
     * @param int $since Unix time of the first failure, 0 when it hasn't failed
     * @throws \Throwable
     */
    public function publishOrFail(array $events, int $attempt, int $since): void
    {
        $message = json_encode(
            ['attempt' => $attempt, 'since' => $since, 'events' => array_values($events)],
            JSON_THROW_ON_ERROR
        );
        $this->publisher->publish(self::TOPIC, $message);
    }
}
