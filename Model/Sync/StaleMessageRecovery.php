<?php

declare(strict_types=1);

namespace Emporiqa\ChatAssistant\Model\Sync;

use Emporiqa\ChatAssistant\Model\Queue\SyncPublisher;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\FlagManager;
use Psr\Log\LoggerInterface;

/**
 * Re-queues live and stock-sync messages whose consumer died while
 * processing them (killed, out of memory, a deploy).
 *
 * Magento's MySQL queue leaves such a message "in progress" and only retries
 * it after system/mysqlmq/retry_inprogress_after (1440 minutes by default)
 * through the mysqlmq_clean_messages cron, so a price or stock change could
 * reach Emporiqa a day late. Full-sync chunks already get this from their
 * finish message (MessageProcessor); this does the same for the rest:
 *
 * - only `emporiqa.sync.live` and `emporiqa.stock.sync` messages, which
 *   hold IDs and are formatted when processed, so sending one twice only
 *   sends current data twice. `emporiqa.webhook.send` messages hold events
 *   built earlier and could overwrite newer data, so they are left to
 *   Magento's own retry;
 * - a fresh copy is published as a live product or page update and the
 *   stuck message is left as it is (Magento's queue lock would make the next
 *   consumer acknowledge it unprocessed); the highest message ID handled is
 *   kept in a flag so no message is copied twice;
 * - a message that keeps killing its consumer is given up after
 *   MessageProcessor::MAX_ATTEMPTS copies, and logged.
 *
 * Reads Magento's queue tables; writes nothing to them.
 */
class StaleMessageRecovery
{
    public const FLAG_CODE = 'emporiqa_stale_message_id';

    private const BATCH = 100;

    private const QUEUES = [RunTracker::LIVE_QUEUE, RunTracker::STOCK_QUEUE];

    public function __construct(
        private ResourceConnection $resource,
        private SyncPublisher $publisher,
        private FlagManager $flagManager,
        private Clock $clock,
        private LoggerInterface $logger,
    ) {}

    /**
     * @return int how many messages were re-queued
     */
    public function recover(): int
    {
        $lastHandled = (int) $this->flagManager->getFlagData(self::FLAG_CODE);
        $requeued = 0;
        $highest = $lastHandled;

        foreach ($this->findStale($lastHandled) as $row) {
            $messageId = (int) $row['id'];
            $highest = max($highest, $messageId);
            $message = $this->toLiveMessage((string) $row['name'], (string) $row['body']);
            if ($message === null) {
                continue;
            }
            if ($message->getAttempt() + 1 >= MessageProcessor::MAX_ATTEMPTS) {
                $this->logger->error('Emporiqa: a sync message stopped its queue consumer too often; not re-queued', [
                    'queue' => $row['name'],
                    'message_id' => $messageId,
                    'ids' => implode(',', $message->getIds()),
                ]);
                continue;
            }

            $this->publisher->publish($message->withNextAttempt($this->clock->now()));
            $requeued++;
            $this->logger->warning('Emporiqa: re-queued a sync message whose consumer stopped responding', [
                'queue' => $row['name'],
                'message_id' => $messageId,
            ]);
        }

        if ($highest > $lastHandled) {
            $this->flagManager->saveFlag(self::FLAG_CODE, $highest);
        }

        return $requeued;
    }

    /**
     * @return array<int, array{id: string, name: string, body: string}>
     */
    private function findStale(int $afterMessageId): array
    {
        $connection = $this->resource->getConnection();

        return $connection->fetchAll(
            $connection->select()
                ->from(['m' => $this->resource->getTableName('queue_message')], ['id', 'body'])
                ->joinInner(['s' => $this->resource->getTableName('queue_message_status')], 's.message_id = m.id', [])
                ->joinInner(['q' => $this->resource->getTableName('queue')], 'q.id = s.queue_id', ['name'])
                ->where('q.name IN (?)', self::QUEUES)
                ->where('s.status = ?', RunTracker::STATUS_IN_PROGRESS)
                ->where('s.updated_at < NOW() - INTERVAL ? SECOND', MessageProcessor::STALE_AFTER_SECONDS)
                ->where('m.id > ?', $afterMessageId)
                ->order('m.id ASC')
                ->limit(self::BATCH)
        );
    }

    /**
     * The work of a stuck message as a live message. A stock-sync message
     * (a JSON list of product IDs) becomes a live product update, which also
     * carries the stock.
     */
    private function toLiveMessage(string $queue, string $storedBody): ?SyncMessage
    {
        // Magento stores every body JSON-encoded.
        $body = json_decode($storedBody, true);
        if (!is_string($body)) {
            return null;
        }

        if ($queue === RunTracker::STOCK_QUEUE) {
            $ids = json_decode($body, true);
            $ids = is_array($ids) ? array_values(array_filter(array_map('intval', $ids))) : [];

            return $ids === [] ? null : SyncMessage::live(SyncMessage::ENTITY_PRODUCTS, $ids);
        }

        try {
            $message = SyncMessage::fromString($body);
        } catch (\InvalidArgumentException $e) {
            return null;
        }

        return $message->getKind() === SyncMessage::KIND_LIVE && $message->getIds() !== [] ? $message : null;
    }
}
