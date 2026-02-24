<?php

declare(strict_types=1);

namespace Emporiqa\ChatAssistant\Model\Queue;

use Magento\Framework\MessageQueue\PublisherInterface;
use Psr\Log\LoggerInterface;

class WebhookPublisher
{
    private const TOPIC = 'emporiqa.webhook.send';

    public function __construct(
        private PublisherInterface $publisher,
        private LoggerInterface $logger,
    ) {}

    /**
     * Publish a batch of webhook events to the queue.
     */
    public function publish(array $events): void
    {
        if (empty($events)) {
            return;
        }

        try {
            $message = json_encode($events, JSON_THROW_ON_ERROR);
            $this->publisher->publish(self::TOPIC, $message);

            $this->logger->debug('Emporiqa webhook events queued', [
                'events_count' => count($events),
            ]);
        } catch (\Throwable $e) {
            $this->logger->error('Failed to queue Emporiqa webhook events', [
                'error' => $e->getMessage(),
            ]);
        }
    }
}
