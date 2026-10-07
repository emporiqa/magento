<?php

declare(strict_types=1);

namespace Emporiqa\ChatAssistant\Cron;

use Emporiqa\ChatAssistant\Model\Actions\RequestGuard;
use Emporiqa\ChatAssistant\Model\Sync\RunWatchdog;
use Emporiqa\ChatAssistant\Model\Sync\StaleMessageRecovery;
use Emporiqa\ChatAssistant\Model\Sync\SyncMessage;
use Psr\Log\LoggerInterface;

class SyncWatchdog
{
    public function __construct(
        private RunWatchdog $watchdog,
        private RequestGuard $requestGuard,
        private LoggerInterface $logger,
        private StaleMessageRecovery $staleMessages,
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

        try {
            $this->staleMessages->recover();
        } catch (\Throwable $e) {
            $this->logger->error('Emporiqa: re-queuing stuck sync messages failed', ['error' => $e->getMessage()]);
        }

        try {
            $this->requestGuard->purgeExpired();
        } catch (\Throwable $e) {
            $this->logger->error('Emporiqa: purging expired action rows failed', ['error' => $e->getMessage()]);
        }
    }
}
