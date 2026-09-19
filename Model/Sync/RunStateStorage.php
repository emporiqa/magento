<?php

declare(strict_types=1);

namespace Emporiqa\ChatAssistant\Model\Sync;

use Magento\Framework\App\ResourceConnection;

/**
 * The small amount of full-sync state the queue itself can't hold: which
 * session is current for an entity, how many chunks it has, and how it ended.
 * Progress (done / failed / pending chunks) is read from the queue tables by
 * RunTracker, not stored here.
 *
 * Stored as JSON in Magento's `flag` table, one row per entity. Several
 * processes update it at once (consumers, the finish step, the watchdog, an
 * admin cancelling), so update() is a compare-and-swap: a concurrent change
 * is never overwritten, and a run that has ended can't be revived.
 */
class RunStateStorage
{
    public const STATUS_QUEUEING = 'queueing';
    public const STATUS_RUNNING = 'running';
    public const STATUS_COMPLETED = 'completed';
    public const STATUS_FAILED = 'failed';
    public const STATUS_CANCELLED = 'cancelled';
    public const STATUS_EXPIRED = 'expired';

    private const ACTIVE_STATUSES = [self::STATUS_QUEUEING, self::STATUS_RUNNING];

    private const FLAG_PREFIX = 'emporiqa_full_sync_';
    private const MAX_UPDATE_TRIES = 10;

    public function __construct(
        private ResourceConnection $resource,
    ) {}

    /**
     * @return array<string, mixed>|null
     */
    public function load(string $entity): ?array
    {
        $row = $this->fetchRow($entity);

        return $row === null ? null : $this->decode($row['flag_data']);
    }

    /**
     * Replace the state of $entity (used when a new run starts).
     *
     * @param array<string, mixed> $state
     */
    public function save(string $entity, array $state): void
    {
        $connection = $this->resource->getConnection();
        $table = $this->resource->getTableName('flag');
        $data = json_encode($state, JSON_THROW_ON_ERROR);

        $row = $this->fetchRow($entity);
        if ($row === null) {
            $connection->insert($table, ['flag_code' => self::FLAG_PREFIX . $entity, 'flag_data' => $data]);
            return;
        }

        $connection->update($table, ['flag_data' => $data], ['flag_id = ?' => (int) $row['flag_id']]);
    }

    /**
     * Merge changes into the stored state, only while it still belongs to
     * $session and never moving an ended run back to an active status.
     *
     * @param array<string, mixed> $changes
     * @return array<string, mixed>|null The updated state, or null when the change was refused
     */
    public function update(string $entity, string $session, array $changes): ?array
    {
        $connection = $this->resource->getConnection();
        $table = $this->resource->getTableName('flag');

        for ($try = 0; $try < self::MAX_UPDATE_TRIES; $try++) {
            $row = $this->fetchRow($entity);
            $state = $row === null ? null : $this->decode($row['flag_data']);
            if ($state === null || $state['session'] !== $session) {
                return null;
            }

            if (isset($changes['status'])
                && !self::isActive($state)
                && in_array($changes['status'], self::ACTIVE_STATUSES, true)
            ) {
                return null;
            }

            $newState = array_merge($state, $changes);
            $updated = $connection->update(
                $table,
                ['flag_data' => json_encode($newState, JSON_THROW_ON_ERROR)],
                ['flag_id = ?' => (int) $row['flag_id'], 'flag_data = ?' => $row['flag_data']]
            );
            if ($updated > 0 || $row['flag_data'] === json_encode($newState)) {
                return $newState;
            }
            // Someone else changed it between our read and write: re-read and re-apply.
        }

        throw new \RuntimeException('Emporiqa: could not update the sync state (too many concurrent changes).');
    }

    /**
     * @param array<string, mixed>|null $state
     */
    public static function isActive(?array $state): bool
    {
        return $state !== null && in_array($state['status'] ?? null, self::ACTIVE_STATUSES, true);
    }

    /**
     * The session ID of the full sync currently in flight for $entity, if any.
     */
    public function getActiveSession(string $entity): ?string
    {
        $state = $this->load($entity);

        return self::isActive($state) ? (string) $state['session'] : null;
    }

    /**
     * @return array{flag_id: string, flag_data: string}|null
     */
    private function fetchRow(string $entity): ?array
    {
        $connection = $this->resource->getConnection();
        $row = $connection->fetchRow(
            $connection->select()
                ->from($this->resource->getTableName('flag'), ['flag_id', 'flag_data'])
                ->where('flag_code = ?', self::FLAG_PREFIX . $entity)
                ->order('flag_id ' . \Magento\Framework\DB\Select::SQL_ASC)
                ->limit(1)
        );

        return is_array($row) ? ['flag_id' => (string) $row['flag_id'], 'flag_data' => (string) $row['flag_data']] : null;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function decode(string $data): ?array
    {
        $state = json_decode($data, true);

        return is_array($state) && !empty($state['session']) ? $state : null;
    }
}
