<?php

declare(strict_types=1);

namespace Emporiqa\ChatAssistant\Model\Queue;

use Emporiqa\ChatAssistant\Model\StockSyncService;
use Psr\Log\LoggerInterface;

/**
 * Queue consumer for deferred stock sync.
 *
 * Receives product IDs from StockSyncPublisher, then delegates to
 * StockSyncService::syncByProductIds() which does the expensive
 * product loading, formatting, and webhook publishing.
 */
class StockSyncConsumer
{
    public function __construct(
        private StockSyncService $stockSyncService,
        private LoggerInterface $logger,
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

        $this->stockSyncService->syncByProductIds($productIds);
    }
}
