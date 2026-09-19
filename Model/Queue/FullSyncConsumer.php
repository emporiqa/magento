<?php

declare(strict_types=1);

namespace Emporiqa\ChatAssistant\Model\Queue;

use Emporiqa\ChatAssistant\Model\Sync\MessageProcessor;
use Emporiqa\ChatAssistant\Model\Sync\SyncMessage;
use Psr\Log\LoggerInterface;

/**
 * Consumer for the full-sync topic (chunks and the finish message).
 * See MessageProcessor for the retry and failure rules.
 */
class FullSyncConsumer
{
    /** How long one message may wait on Emporiqa back-off before it is re-queued. */
    private const BUDGET_SECONDS = 600;

    public function __construct(
        private MessageProcessor $processor,
        private LoggerInterface $logger,
    ) {}

    public function process(string $message): void
    {
        try {
            $syncMessage = SyncMessage::fromString($message);
        } catch (\InvalidArgumentException $e) {
            $this->logger->error('Emporiqa: dropped an unreadable full-sync message', [
                'message' => mb_substr($message, 0, 200),
            ]);
            return;
        }

        $this->processor->process($syncMessage, self::BUDGET_SECONDS);
    }
}
