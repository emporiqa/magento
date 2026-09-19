<?php

declare(strict_types=1);

namespace Emporiqa\ChatAssistant\Cron;

use Emporiqa\ChatAssistant\Model\Sync\DeltaSync as DeltaSyncModel;
use Psr\Log\LoggerInterface;

class DeltaSync
{
    public function __construct(
        private DeltaSyncModel $deltaSync,
        private LoggerInterface $logger,
    ) {}

    public function execute(): void
    {
        try {
            $queued = $this->deltaSync->run();
            if ($queued > 0) {
                $this->logger->info('Emporiqa: queued products changed outside save events', ['count' => $queued]);
            }
        } catch (\Throwable $e) {
            $this->logger->error('Emporiqa: catching up on imported product changes failed', [
                'error' => $e->getMessage(),
            ]);
        }
    }
}
