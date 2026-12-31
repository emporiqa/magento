<?php

declare(strict_types=1);

namespace Emporiqa\ChatAssistant\Model\Sync;

use Emporiqa\ChatAssistant\Model\Queue\SyncPublisher;
use Magento\Framework\App\ResourceConnection;

/**
 * Reads full-sync progress straight from Magento's MySQL queue tables
 * (`queue_message` / `queue_message_status`), so no separate bookkeeping can
 * drift from what the consumers actually did.
 *
 * A chunk can have several messages over its life: a retry re-queues it as a
 * new message and acknowledges the old one. The chunk's state is therefore
 * the state of its newest message (highest message ID).
 *
 * Read-only: nothing here writes to Magento's queue tables.
 */
class RunTracker
{
    public const FULL_QUEUE = 'emporiqa.sync.full.queue';
    public const LIVE_QUEUE = 'emporiqa.sync.live.queue';
    public const WEBHOOK_QUEUE = 'emporiqa.webhook.queue';
    public const STOCK_QUEUE = 'emporiqa.stock.sync.queue';

    public const ALL_QUEUES = [
        self::FULL_QUEUE,
        self::LIVE_QUEUE,
        self::WEBHOOK_QUEUE,
        self::STOCK_QUEUE,
    ];

    /** Magento\MysqlMq\Model\QueueManagement status codes. */
    public const STATUS_NEW = 2;
    public const STATUS_IN_PROGRESS = 3;
    public const STATUS_COMPLETE = 4;
    public const STATUS_RETRY_REQUIRED = 5;
    public const STATUS_ERROR = 6;
    public const STATUS_TO_BE_DELETED = 7;

    public function __construct(
        private ResourceConnection $resource,
    ) {}

    /**
     * Chunk counts for a full-sync session, from the newest message of each chunk.
     *
     * @return array{found: int, done: int, failed: int, pending: int, stale: int[]}
     *         `stale` lists message IDs stuck IN_PROGRESS for longer than $staleAfterSeconds
     *         (the consumer that took them most likely died).
     */
    public function getChunkStats(string $entity, string $session, int $staleAfterSeconds): array
    {
        $latest = [];
        foreach ($this->fetchSessionMessages(SyncMessage::KIND_CHUNK, $entity, $session) as $row) {
            $number = $this->parseNumber((string) $row['head']);
            if ($number === null) {
                continue;
            }
            if (!isset($latest[$number]) || (int) $row['id'] > (int) $latest[$number]['id']) {
                $latest[$number] = $row;
            }
        }

        $stats = ['found' => count($latest), 'done' => 0, 'failed' => 0, 'pending' => 0, 'stale' => []];
        foreach ($latest as $row) {
            $status = (int) $row['status'];
            if ($status === self::STATUS_COMPLETE || $status === self::STATUS_TO_BE_DELETED) {
                $stats['done']++;
            } elseif ($status === self::STATUS_ERROR) {
                $stats['failed']++;
            } else {
                $stats['pending']++;
                if ($status === self::STATUS_IN_PROGRESS && (int) $row['age'] > $staleAfterSeconds) {
                    $stats['stale'][] = (int) $row['id'];
                }
            }
        }

        return $stats;
    }

    /**
     * Progress of a run in chunks. Chunks missing from the tables were
     * cleaned up by Magento after completing, so they count as done.
     *
     * @return array{done: int, failed: int, pending: int}
     */
    public function getProgress(string $entity, string $session, int $expectedChunks, int $staleAfterSeconds): array
    {
        $stats = $this->getChunkStats($entity, $session, $staleAfterSeconds);
        $missing = $stats['found'] > 0 ? max(0, $expectedChunks - $stats['found']) : 0;

        return [
            'done' => $stats['done'] + $missing,
            'failed' => $stats['failed'],
            'pending' => $stats['pending'],
        ];
    }

    /**
     * The newest finish message of a session.
     *
     * @return array{id: int, status: int, age: int}|null
     */
    public function getLatestFinish(string $entity, string $session): ?array
    {
        $latest = null;
        foreach ($this->fetchSessionMessages(SyncMessage::KIND_FINISH, $entity, $session) as $row) {
            if ($latest === null || (int) $row['id'] > $latest['id']) {
                $latest = ['id' => (int) $row['id'], 'status' => (int) $row['status'], 'age' => (int) $row['age']];
            }
        }

        return $latest;
    }

    /**
     * The message string stored for a queue message, or null if it's gone.
     */
    public function getMessageBody(int $messageId): ?string
    {
        $connection = $this->resource->getConnection();
        $body = $connection->fetchOne(
            $connection->select()
                ->from($this->resource->getTableName('queue_message'), ['body'])
                ->where('id = ?', $messageId)
        );
        if (!is_string($body) || $body === '') {
            return null;
        }

        $decoded = json_decode($body, true);

        return is_string($decoded) ? $decoded : null;
    }

    /**
     * Messages waiting to be picked up (NEW or RETRY_REQUIRED) in a queue.
     */
    public function countWaiting(string $queueName): int
    {
        $connection = $this->resource->getConnection();
        $select = $connection->select()
            ->from(['s' => $this->resource->getTableName('queue_message_status')], ['c' => 'COUNT(*)'])
            ->joinInner(['q' => $this->resource->getTableName('queue')], 'q.id = s.queue_id', [])
            ->where('q.name = ?', $queueName)
            ->where('s.status IN (?)', [self::STATUS_NEW, self::STATUS_RETRY_REQUIRED]);

        return (int) $connection->fetchOne($select);
    }

    /**
     * Which of $productIds a live product message not yet taken by a consumer
     * (NEW or RETRY_REQUIRED) will send. A message in progress is not counted:
     * it may have read the product already.
     *
     * @param int[] $productIds
     * @return int[]
     */
    public function findWaitingLiveProductIds(array $productIds): array
    {
        $wanted = array_fill_keys(array_filter(array_map('intval', $productIds)), true);
        if (empty($wanted)) {
            return [];
        }

        $connection = $this->resource->getConnection();
        // JSON-quoted, like every stored body; no LIKE wildcard to escape in it.
        $prefix = '"' . implode('|', [SyncMessage::VERSION, SyncMessage::KIND_LIVE, SyncMessage::ENTITY_PRODUCTS])
            . '|%';
        $idMatches = [];
        foreach (array_keys($wanted) as $id) {
            // The ID list is the last field: "...|<flag>|12,34,56" (JSON-quoted).
            foreach (['%|' . $id . '"', '%|' . $id . ',%', '%,' . $id . ',%', '%,' . $id . '"'] as $pattern) {
                $idMatches[] = $connection->quoteInto('m.body LIKE ?', $pattern);
            }
        }

        $bodies = $connection->fetchCol(
            $connection->select()
                ->from(['m' => $this->resource->getTableName('queue_message')], ['body'])
                ->joinInner(['s' => $this->resource->getTableName('queue_message_status')], 's.message_id = m.id', [])
                ->joinInner(['q' => $this->resource->getTableName('queue')], 'q.id = s.queue_id', [])
                ->where('q.name = ?', self::LIVE_QUEUE)
                ->where('s.status IN (?)', [self::STATUS_NEW, self::STATUS_RETRY_REQUIRED])
                ->where('m.body LIKE ?', $prefix)
                ->where(implode(' OR ', $idMatches))
        );

        $found = [];
        foreach ($bodies as $body) {
            try {
                $message = SyncMessage::fromString((string) json_decode((string) $body, true));
            } catch (\InvalidArgumentException $e) {
                continue;
            }
            foreach ($message->getIds() as $id) {
                if (isset($wanted[$id])) {
                    $found[$id] = $id;
                }
            }
        }

        return array_values($found);
    }

    /**
     * Which of $ids a consumer sent, or is sending, on its own since $seconds
     * ago: changes on the live queue, stock and deletes on the webhook queue.
     *
     * @param string $entity
     * @param int[] $ids
     * @param int $seconds
     * @return int[]
     */
    public function findIdsSentSince(string $entity, array $ids, int $seconds): array
    {
        if (empty($ids)) {
            return [];
        }

        $connection = $this->resource->getConnection();
        $rows = $connection->fetchAll(
            $connection->select()
                ->from(['s' => $this->resource->getTableName('queue_message_status')], [])
                ->joinInner(['q' => $this->resource->getTableName('queue')], 'q.id = s.queue_id', ['name'])
                ->joinInner(['m' => $this->resource->getTableName('queue_message')], 'm.id = s.message_id', ['body'])
                ->where('q.name IN (?)', [self::LIVE_QUEUE, self::WEBHOOK_QUEUE])
                ->where('s.status IN (?)', [self::STATUS_IN_PROGRESS, self::STATUS_COMPLETE])
                // One second more: updated_at has no fractions.
                ->where('s.updated_at >= NOW() - INTERVAL ? SECOND', $seconds + 1)
        );

        $number = '/identification_number\W+' . ($entity === SyncMessage::ENTITY_PAGES ? 'page' : '(?:product|variation)')
            . '-(\d+)/';
        $sent = [];
        foreach ($rows as $row) {
            if ($row['name'] === self::WEBHOOK_QUEUE) {
                preg_match_all($number, (string) $row['body'], $matches);
                array_push($sent, ...array_map('intval', $matches[1]));
                continue;
            }
            try {
                $message = SyncMessage::fromString((string) json_decode((string) $row['body'], true));
            } catch (\InvalidArgumentException $e) {
                continue;
            }
            if ($message->getEntity() === $entity) {
                array_push($sent, ...$message->getIds());
            }
        }

        return array_values(array_intersect($ids, $sent));
    }

    /**
     * Per-queue snapshot for the dashboard.
     *
     * @param string[] $queueNames
     * @return array<string, array{waiting: int, oldest_waiting_age: int|null, last_activity_age: int|null, failed_recent: int}>
     *         Keyed by queue name. `last_activity_age` is seconds since a consumer last took, finished or
     *         failed a message in that queue.
     */
    public function getQueueHealth(array $queueNames = self::ALL_QUEUES): array
    {
        $connection = $this->resource->getConnection();
        $statusTable = $this->resource->getTableName('queue_message_status');
        $queueTable = $this->resource->getTableName('queue');

        $health = [];
        foreach ($queueNames as $name) {
            $health[$name] = ['waiting' => 0, 'oldest_waiting_age' => null, 'last_activity_age' => null, 'failed_recent' => 0];
        }

        $waiting = $connection->fetchAll(
            $connection->select()
                ->from(['s' => $statusTable], [
                    'c' => 'COUNT(*)',
                    'age' => new \Zend_Db_Expr('TIMESTAMPDIFF(SECOND, MIN(s.updated_at), NOW())'),
                ])
                ->joinInner(['q' => $queueTable], 'q.id = s.queue_id', ['name'])
                ->where('q.name IN (?)', $queueNames)
                ->where('s.status IN (?)', [self::STATUS_NEW, self::STATUS_RETRY_REQUIRED])
                ->group('q.name')
        );
        foreach ($waiting as $row) {
            $health[$row['name']]['waiting'] = (int) $row['c'];
            $health[$row['name']]['oldest_waiting_age'] = $row['age'] !== null ? (int) $row['age'] : null;
        }

        $activity = $connection->fetchAll(
            $connection->select()
                ->from(['s' => $statusTable], [
                    'age' => new \Zend_Db_Expr('TIMESTAMPDIFF(SECOND, MAX(s.updated_at), NOW())'),
                ])
                ->joinInner(['q' => $queueTable], 'q.id = s.queue_id', ['name'])
                ->where('q.name IN (?)', $queueNames)
                ->where('s.status IN (?)', [self::STATUS_IN_PROGRESS, self::STATUS_COMPLETE, self::STATUS_ERROR])
                ->group('q.name')
        );
        foreach ($activity as $row) {
            $health[$row['name']]['last_activity_age'] = $row['age'] !== null ? (int) $row['age'] : null;
        }

        $failed = $connection->fetchAll(
            $connection->select()
                ->from(['s' => $statusTable], ['c' => 'COUNT(*)'])
                ->joinInner(['q' => $queueTable], 'q.id = s.queue_id', ['name'])
                ->where('q.name IN (?)', $queueNames)
                ->where('s.status = ?', self::STATUS_ERROR)
                ->where('s.updated_at > NOW() - INTERVAL 1 DAY')
                ->group('q.name')
        );
        foreach ($failed as $row) {
            $health[$row['name']]['failed_recent'] = (int) $row['c'];
        }

        return $health;
    }

    /**
     * @return array<int, array{id: string, head: string, status: string, age: string}>
     */
    private function fetchSessionMessages(string $kind, string $entity, string $session): array
    {
        $connection = $this->resource->getConnection();
        $prefix = addcslashes(SyncMessage::sessionPrefix($kind, $entity, $session), '%_\\');

        $select = $connection->select()
            ->from(
                ['m' => $this->resource->getTableName('queue_message')],
                ['id', 'head' => new \Zend_Db_Expr('SUBSTRING(m.body, 1, 160)')]
            )
            ->joinInner(
                ['s' => $this->resource->getTableName('queue_message_status')],
                's.message_id = m.id',
                ['status', 'age' => new \Zend_Db_Expr('TIMESTAMPDIFF(SECOND, s.updated_at, NOW())')]
            )
            ->joinInner(['q' => $this->resource->getTableName('queue')], 'q.id = s.queue_id', [])
            ->where('q.name = ?', self::FULL_QUEUE)
            ->where('m.topic_name = ?', SyncPublisher::TOPIC_FULL)
            // Magento stores the message JSON-encoded, so the body starts with a quote.
            ->where('m.body LIKE ?', '"' . $prefix . '%');

        return $connection->fetchAll($select);
    }

    private function parseNumber(string $head): ?int
    {
        $parts = explode('|', ltrim($head, '"'));

        return isset($parts[4]) && ctype_digit($parts[4]) ? (int) $parts[4] : null;
    }
}
