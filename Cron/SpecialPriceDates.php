<?php

declare(strict_types=1);

namespace Emporiqa\ChatAssistant\Cron;

use Emporiqa\ChatAssistant\Model\Sync\SpecialPriceDates as SpecialPriceDatesModel;
use Psr\Log\LoggerInterface;

class SpecialPriceDates
{
    public function __construct(
        private SpecialPriceDatesModel $specialPriceDates,
        private LoggerInterface $logger,
    ) {}

    public function execute(): void
    {
        try {
            $queued = $this->specialPriceDates->run();
            if ($queued > 0) {
                $this->logger->info('Emporiqa: queued products whose special or catalog rule price changed today', ['count' => $queued]);
            }
        } catch (\Throwable $e) {
            $this->logger->error('Emporiqa: queueing scheduled price changes failed', ['error' => $e->getMessage()]);
        }
    }
}
