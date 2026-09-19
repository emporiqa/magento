<?php

declare(strict_types=1);

namespace Emporiqa\ChatAssistant\Cron;

use Emporiqa\ChatAssistant\Model\Sync\RunWatchdog;
use Emporiqa\ChatAssistant\Model\Sync\SyncMessage;
use Psr\Log\LoggerInterface;

class SyncWatchdog
{
    public function __construct(
        private RunWatchdog $watchdog,
        private LoggerInterface $logger,
    ) {}

    public function execute(): void
    {
        foreach ([SyncMessage::ENTITY_PRODUCTS, SyncMessage::ENTITY_PAGES] as $entity) {
            try {
                $this->watchdog->check($entity);
            } catch (\Throwable $e) {
                $this->logger->error('Emporiqa: full sync watchdog failed', [
                    'entity' => $entity,
                    'error' => $e->getMessage(),
                ]);
            }
        }
    }
}
