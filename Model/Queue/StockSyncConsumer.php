<?php

declare(strict_types=1);

namespace Emporiqa\ChatAssistant\Model\Queue;

use Emporiqa\ChatAssistant\Model\StockSyncService;
use Emporiqa\ChatAssistant\Model\Sync\CacheCleaner;
use Psr\Log\LoggerInterface;

/**
 * Queue consumer for deferred stock sync.
 *
 * Receives product IDs from StockSyncPublisher, then delegates to
 * StockSyncService::syncAvailabilityByProductIds() which loads each product
 * and emits a lightweight `product.availability` event (availability + qty
 * only, not the full product).
 */
class StockSyncConsumer
{
    public function __construct(
        private StockSyncService $stockSyncService,
        private LoggerInterface $logger,
        private CacheCleaner $cacheCleaner,
    ) {}

    public function process(string $message): void
    {
        try {
            $productIds = json_decode($message, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            $this->logger->error('Failed to decode queued Emporiqa stock sync message', [
                'error' => $e->getMessage(),
            ]);
            return;
        }

        if (!is_array($productIds) || empty($productIds)) {
            return;
        }

        // The consumer process outlives many messages; read stock fresh.
        $this->cacheCleaner->clean();
        $this->stockSyncService->syncAvailabilityByProductIds($productIds);
    }
}
