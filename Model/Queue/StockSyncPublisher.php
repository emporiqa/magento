<?php

declare(strict_types=1);

namespace Emporiqa\ChatAssistant\Model\Queue;

use Magento\Framework\MessageQueue\PublisherInterface;
use Psr\Log\LoggerInterface;

/**
 * Publishes product IDs to the stock sync queue for deferred processing.
 * The consumer (StockSyncConsumer) will load, format, and send the webhook.
 */
class StockSyncPublisher
{
    private const TOPIC = 'emporiqa.stock.sync';

    public function __construct(
        private PublisherInterface $publisher,
        private LoggerInterface $logger,
    ) {}

    /**
     * @param int[] $productIds
     */
    public function publish(array $productIds): void
    {
        if (empty($productIds)) {
            return;
        }

        try {
            $message = json_encode($productIds, JSON_THROW_ON_ERROR);
            $this->publisher->publish(self::TOPIC, $message);

            $this->logger->debug('Emporiqa stock sync queued', [
                'product_ids' => $productIds,
            ]);
        } catch (\Throwable $e) {
            $this->logger->error('Failed to queue Emporiqa stock sync', [
                'error' => $e->getMessage(),
            ]);
        }
    }
}
