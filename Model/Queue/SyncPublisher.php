<?php

declare(strict_types=1);

namespace Emporiqa\ChatAssistant\Model\Queue;

use Emporiqa\ChatAssistant\Model\Sync\RunTracker;
use Emporiqa\ChatAssistant\Model\Sync\SyncMessage;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\MessageQueue\MessageEncoder;
use Magento\Framework\MessageQueue\PublisherInterface;
use Magento\Framework\ObjectManagerInterface;
use Psr\Log\LoggerInterface;

/**
 * Publishes ID-only sync messages. Full-sync chunks and the finish marker go
 * to the full-sync topic; live changes go to their own topic so a long full
 * sync never delays a price or stock change.
 */
class SyncPublisher
{
    public const TOPIC_FULL = 'emporiqa.sync.full';
    public const TOPIC_LIVE = 'emporiqa.sync.live';

    /** IDs per live message; bulk changes (imports, delta sync) are split. */
    private const LIVE_IDS_PER_MESSAGE = 100;

    /** Rows per multi-row insert when queueing a full sync. */
    private const BULK_INSERT_SIZE = 500;

    /** Magento's MySQL queue storage; resolved at runtime so DI compiles without Magento_MysqlMq. */
    private const MYSQL_QUEUE_MANAGEMENT = 'Magento\MysqlMq\Model\QueueManagement';

    private bool $queuesChecked = false;

    public function __construct(
        private PublisherInterface $publisher,
        private LoggerInterface $logger,
        private MessageEncoder $messageEncoder,
        private ObjectManagerInterface $objectManager,
        private ResourceConnection $resource,
    ) {}

    /**
     * @throws \Throwable When the message can't be queued
     */
    public function publish(SyncMessage $message): void
    {
        $this->ensureQueuesExist();
        $topic = $message->getKind() === SyncMessage::KIND_LIVE ? self::TOPIC_LIVE : self::TOPIC_FULL;
        $this->publisher->publish($topic, $message->toString());
    }

    /**
     * Queue the chunks of a full sync. A large catalog is thousands of
     * chunks, so they are written to the MySQL queue with multi-row inserts
     * instead of one publish (three queries) per chunk. Falls back to regular
     * publishing when Magento's MySQL queue module isn't available.
     *
     * @param SyncMessage[] $messages
     * @throws \Throwable When the messages can't be queued
     */
    public function publishFullSyncBatch(array $messages): void
    {
        $this->ensureQueuesExist();
        if (!class_exists(self::MYSQL_QUEUE_MANAGEMENT)) {
            foreach ($messages as $message) {
                $this->publish($message);
            }
            return;
        }

        $queueManagement = $this->objectManager->get(self::MYSQL_QUEUE_MANAGEMENT);
        foreach (array_chunk($messages, self::BULK_INSERT_SIZE) as $batch) {
            $bodies = array_map(
                fn (SyncMessage $message) => $this->messageEncoder->encode(self::TOPIC_FULL, $message->toString()),
                $batch
            );
            $queueManagement->addMessagesToQueues(self::TOPIC_FULL, $bodies, [RunTracker::FULL_QUEUE]);
        }
    }

    /**
     * Queue changed items for a live update. Never throws: a queueing problem
     * must not break the admin save or import that triggered it.
     *
     * @param int[] $ids
     */
    public function publishLive(
        string $entity,
        array $ids,
        bool $created = false,
        bool $movedVariations = false
    ): void {
        try {
            $this->publishLiveOrFail($entity, $ids, $created, $movedVariations);
        } catch (\Throwable $e) {
            $this->logger->error('Emporiqa: failed to queue live sync', [
                'entity' => $entity,
                'ids' => $ids,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * @param int[] $ids
     * @throws \Throwable When the IDs can't be queued
     */
    public function publishLiveOrFail(
        string $entity,
        array $ids,
        bool $created = false,
        bool $movedVariations = false
    ): void {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));

        foreach (array_chunk($ids, self::LIVE_IDS_PER_MESSAGE) as $chunk) {
            $this->publish(SyncMessage::live($entity, $chunk, $created, $movedVariations));
        }
    }

    /**
     * Magento creates a queue's row in the `queue` table on setup:upgrade.
     * A message published before that (new code deployed without
     * setup:upgrade) is stored but linked to no queue, so nobody would ever
     * consume it. Create the rows if they're missing, once per process.
     */
    private function ensureQueuesExist(): void
    {
        if ($this->queuesChecked) {
            return;
        }
        $this->queuesChecked = true;

        $connection = $this->resource->getConnection();
        $table = $this->resource->getTableName('queue');
        $existing = $connection->fetchCol(
            $connection->select()->from($table, ['name'])->where('name IN (?)', RunTracker::ALL_QUEUES)
        );
        $missing = array_diff(RunTracker::ALL_QUEUES, $existing);
        if (empty($missing)) {
            return;
        }

        $connection->insertOnDuplicate(
            $table,
            array_map(static fn (string $name): array => ['name' => $name], array_values($missing)),
            ['name']
        );
        $this->logger->warning('Emporiqa: created missing message queues; run bin/magento setup:upgrade', [
            'queues' => array_values($missing),
        ]);
    }
}
