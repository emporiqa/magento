<?php

declare(strict_types=1);

namespace Emporiqa\ChatAssistant\Model\Sync;

use Emporiqa\ChatAssistant\Model\Queue\SyncPublisher;
use Magento\Framework\MessageQueue\MessageEncoder;
use Magento\Framework\MessageQueue\QueueRepository;

/**
 * Processes queued sync messages inside the current process, so a sync
 * started from the CLI or the admin dashboard also makes progress where the
 * cron queue consumers aren't running. Cooperates safely with running
 * consumers: the MySQL queue hands each message to exactly one taker.
 */
class QueueDrainer
{
    public function __construct(
        private QueueRepository $queueRepository,
        private MessageEncoder $messageEncoder,
        private MessageProcessor $processor,
    ) {}

    /**
     * Take one waiting message off $queueName and process it.
     *
     * @return array{processed: bool, retry_after: int|null, error: string|null}
     *         processed is false when nothing was waiting.
     */
    public function processOne(string $queueName, int $budgetSeconds, int $finishWaitSeconds): array
    {
        $queue = $this->queueRepository->get('db', $queueName);
        $envelope = $queue->dequeue();
        if ($envelope === null) {
            return ['processed' => false, 'retry_after' => null, 'error' => null];
        }

        $topic = (string) ($envelope->getProperties()['topic_name'] ?? SyncPublisher::TOPIC_FULL);

        try {
            $body = $this->messageEncoder->decode($topic, $envelope->getBody());
            $message = SyncMessage::fromString((string) $body);
            $retryAfter = $this->processor->process($message, $budgetSeconds, $finishWaitSeconds);
            $queue->acknowledge($envelope);

            return ['processed' => true, 'retry_after' => $retryAfter, 'error' => null];
        } catch (\Throwable $e) {
            $queue->reject($envelope, false, $e->getMessage());

            return ['processed' => true, 'retry_after' => null, 'error' => $e->getMessage()];
        }
    }
}
