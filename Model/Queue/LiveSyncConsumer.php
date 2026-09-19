<?php

declare(strict_types=1);

namespace Emporiqa\ChatAssistant\Model\Queue;

use Emporiqa\ChatAssistant\Model\Sync\MessageProcessor;
use Emporiqa\ChatAssistant\Model\Sync\SyncMessage;
use Psr\Log\LoggerInterface;

/**
 * Consumer for live product/page changes. The message holds IDs only; the
 * items are loaded and formatted here, so the save that queued them isn't
 * slowed down and the data sent is current when it's sent.
 */
class LiveSyncConsumer
{
    /** How long one message may wait on Emporiqa back-off before it is re-queued. */
    private const BUDGET_SECONDS = 300;

    public function __construct(
        private MessageProcessor $processor,
        private LoggerInterface $logger,
    ) {}

    public function process(string $message): void
    {
        try {
            $syncMessage = SyncMessage::fromString($message);
        } catch (\InvalidArgumentException $e) {
            $this->logger->error('Emporiqa: dropped an unreadable live-sync message', [
                'message' => mb_substr($message, 0, 200),
            ]);
            return;
        }

        $this->processor->process($syncMessage, self::BUDGET_SECONDS);
    }
}
