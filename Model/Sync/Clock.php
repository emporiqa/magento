<?php

declare(strict_types=1);

namespace Emporiqa\ChatAssistant\Model\Sync;

/**
 * Time source for the sync layer, injectable so retry/back-off logic can be
 * tested without real waiting.
 */
class Clock
{
    public function now(): int
    {
        return time();
    }

    public function sleep(int $seconds): void
    {
        if ($seconds > 0) {
            // phpcs:ignore Magento2.Functions.DiscouragedFunction
            sleep($seconds);
        }
    }
}
