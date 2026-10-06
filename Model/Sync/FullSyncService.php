<?php

declare(strict_types=1);

namespace Emporiqa\ChatAssistant\Model\Sync;

use Emporiqa\ChatAssistant\Model\Config;
use Emporiqa\ChatAssistant\Model\Queue\SyncPublisher;
use Magento\Framework\App\CacheInterface;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\MessageQueue\Consumer\ConfigInterface as ConsumerConfig;
use Magento\Framework\MessageQueue\Publisher\ConfigInterface as PublisherConfig;

/**
 * Starts, cancels and reports on full syncs.
 *
 * Starting a sync opens a session with Emporiqa, lists the item IDs, and
 * queues them as chunks followed by one finish message. Queue consumers do
 * the formatting and sending; the finish message closes the session once
 * every chunk was delivered. Nothing here sends product data itself.
 */
class FullSyncService
{
    public const FULL_CONSUMER = 'emporiqa.sync.full.consumer';

    /** Items per queued chunk. Kept small so one chunk also fits in an admin request. */
    private const CHUNK_SIZES = [
        SyncMessage::ENTITY_PRODUCTS => 50,
        SyncMessage::ENTITY_PAGES => 25,
    ];

    private const START_BUDGET_SECONDS = 60;
    private const WATCHDOG_INTERVAL_SECONDS = 60;
    private const WATCHDOG_CACHE_KEY = 'emporiqa_sync_watchdog_';

    private const XML_NEW_MESSAGES_LIFETIME = 'system/mysqlmq/new_messages_lifetime';
    private const XML_RETRY_IN_PROGRESS_AFTER = 'system/mysqlmq/retry_inprogress_after';

    public function __construct(
        private Config $config,
        private RunStateStorage $runState,
        private RunTracker $runTracker,
        private RunWatchdog $watchdog,
        private ItemIdProvider $idProvider,
        private SyncPublisher $publisher,
        private EventSender $eventSender,
        private PublisherConfig $publisherConfig,
        private ConsumerConfig $consumerConfig,
        private CacheInterface $cache,
        private Clock $clock,
        private ScopeConfigInterface $scopeConfig,
    ) {}

    /**
     * @return array<string, mixed> The new run's status (see getStatus())
     * @throws LocalizedException When the sync can't be started
     */
    public function start(string $entity): array
    {
        $this->assertCanSync($entity);
        $this->assertDbQueue();
        $this->assertQueueCleanupKeepsPendingMessages();

        $current = $this->runState->load($entity);
        if (RunStateStorage::isActive($current)) {
            throw new LocalizedException(__(
                'A %1 sync is already running. Wait for it to finish, or cancel it first.',
                $this->label($entity)
            ));
        }

        if (!$this->idProvider->hasAny($entity)) {
            throw new LocalizedException(__('There is nothing to sync: no enabled %1 were found.', $entity));
        }

        $session = $entity . '-' . bin2hex(random_bytes(8));
        $report = $this->eventSender->send(
            [['type' => 'sync.start', 'data' => ['session_id' => $session, 'entity' => $entity]]],
            self::START_BUDGET_SECONDS
        );
        if (!$report->isDelivered() || !empty($report->getRejected())) {
            throw new LocalizedException(__(
                'Emporiqa did not accept the new sync: %1',
                $report->getError() ?? implode('; ', $report->getRejected()) ?: 'unknown error'
            ));
        }

        // Save the run before listing IDs: from here on, live changes are
        // tagged with this session, so an item created during the listing is
        // either in the list or counted as seen through its live update.
        $this->runState->save($entity, [
            'session' => $session,
            'status' => RunStateStorage::STATUS_QUEUEING,
            'items' => 0,
            'chunks' => null,
            'started_at' => $this->clock->now(),
            'finished_at' => null,
            'nonce' => null,
            'error' => null,
            'failed_chunks' => [],
        ]);

        try {
            $ids = $this->idProvider->getAllIds($entity);
            if (empty($ids)) {
                throw new \RuntimeException('no enabled items were found');
            }

            $chunks = [];
            $number = 0;
            foreach (array_chunk($ids, self::CHUNK_SIZES[$entity]) as $chunkIds) {
                $chunks[] = SyncMessage::chunk($entity, $session, ++$number, $chunkIds);
            }
            $this->publisher->publishFullSyncBatch($chunks);

            // Mark the run as running before the finish message exists: the
            // finish handler ignores a run that isn't running yet. The update
            // is refused if the run was cancelled meanwhile.
            $nonce = bin2hex(random_bytes(4));
            $running = $this->runState->update($entity, $session, [
                'status' => RunStateStorage::STATUS_RUNNING,
                'items' => count($ids),
                'chunks' => $number,
                'nonce' => $nonce,
            ]);
            if ($running !== null) {
                $this->publisher->publish(SyncMessage::finish($entity, $session, $number, $nonce));
            }
        } catch (\Throwable $e) {
            $this->runState->update($entity, $session, [
                'status' => RunStateStorage::STATUS_FAILED,
                'finished_at' => $this->clock->now(),
                'error' => 'Queueing the sync failed: ' . $e->getMessage(),
            ]);
            throw new LocalizedException(
                __('Could not queue the sync: %1', $e->getMessage()),
                $e instanceof \Exception ? $e : null
            );
        }

        return $this->getStatus($entity);
    }

    /**
     * @return array<string, mixed> The cancelled run's status
     * @throws LocalizedException When no sync is running
     */
    public function cancel(string $entity): array
    {
        $state = $this->runState->load($entity);
        if (!RunStateStorage::isActive($state)) {
            throw new LocalizedException(__('No %1 sync is running.', $this->label($entity)));
        }

        $this->runState->update($entity, (string) $state['session'], [
            'status' => RunStateStorage::STATUS_CANCELLED,
            'finished_at' => $this->clock->now(),
            'final' => $this->runTracker->getProgress(
                $entity,
                (string) $state['session'],
                (int) ($state['chunks'] ?? 0),
                MessageProcessor::STALE_AFTER_SECONDS
            ),
            'error' => 'Cancelled. Emporiqa keeps what it already received and nothing was removed. '
                . 'It accepts a new sync once the cancelled one has been idle for an hour.',
        ]);

        return $this->getStatus($entity);
    }

    /**
     * Status of the current or most recent run of $entity.
     *
     * @return array<string, mixed> status (idle|queueing|running|completed|failed|cancelled|expired),
     *         session, items, chunks, done, failed, pending, progress (0-100), started_at,
     *         finished_at, error
     */
    public function getStatus(string $entity): array
    {
        $this->runWatchdogIfDue($entity);

        $state = $this->runState->load($entity);
        if ($state === null) {
            return ['entity' => $entity, 'status' => 'idle'];
        }

        $status = [
            'entity' => $entity,
            'status' => (string) $state['status'],
            'session' => (string) $state['session'],
            'items' => (int) ($state['items'] ?? 0),
            'chunks' => (int) ($state['chunks'] ?? 0),
            'done' => 0,
            'failed' => 0,
            'pending' => 0,
            'progress' => 0,
            'started_at' => (int) ($state['started_at'] ?? 0),
            'finished_at' => isset($state['finished_at']) ? (int) $state['finished_at'] : null,
            'error' => $state['error'] ?? null,
            // Set while a chunk waits to be retried after a server or network error.
            'retry_error' => RunStateStorage::isActive($state) ? ($state['retry_error'] ?? null) : null,
            'retry_attempt' => (int) ($state['retry_attempt'] ?? 0),
        ];

        if ($status['chunks'] > 0) {
            // A run that ended keeps the numbers it ended with: chunks it
            // left behind are acknowledged unprocessed later, and would
            // otherwise read as done.
            $progress = is_array($state['final'] ?? null)
                ? $state['final']
                : $this->runTracker->getProgress(
                    $entity,
                    $status['session'],
                    $status['chunks'],
                    MessageProcessor::STALE_AFTER_SECONDS
                );
            $status['done'] = (int) ($progress['done'] ?? 0);
            $status['failed'] = (int) ($progress['failed'] ?? 0);
            $status['pending'] = (int) ($progress['pending'] ?? 0);
            $status['progress'] = (int) floor(100 * ($status['done'] + $status['failed']) / $status['chunks']);
        }

        if ($status['status'] === RunStateStorage::STATUS_COMPLETED) {
            $status['progress'] = 100;
        }

        return $status;
    }

    /**
     * @throws LocalizedException
     */
    private function assertCanSync(string $entity): void
    {
        if (!in_array($entity, [SyncMessage::ENTITY_PRODUCTS, SyncMessage::ENTITY_PAGES], true)) {
            throw new LocalizedException(__('Unknown sync entity "%1".', $entity));
        }
        if (!$this->config->isEnabled()) {
            throw new LocalizedException(__('Emporiqa is not connected. Add your Store ID and Connection Secret first.'));
        }
        $enabled = $entity === SyncMessage::ENTITY_PAGES
            ? $this->config->isSyncPagesEnabled()
            : $this->config->isSyncProductsEnabled();
        if (!$enabled) {
            throw new LocalizedException(__(
                '%1 sync is turned off in the Emporiqa configuration.',
                ucfirst($this->label($entity))
            ));
        }
        if (empty($this->config->getEnabledStoreViewIds())) {
            throw new LocalizedException(__('No store views are enabled in the Emporiqa configuration.'));
        }
    }

    /**
     * Sync progress is read from the MySQL queue tables, and the finish step
     * relies on that to decide whether Emporiqa may delete unseen items. If
     * the topics were moved to another broker (e.g. RabbitMQ via env.php),
     * refuse to start rather than finalize a sync we can't verify.
     *
     * @throws LocalizedException
     */
    private function assertDbQueue(): void
    {
        try {
            $publisherConnection = $this->publisherConfig->getPublisher(SyncPublisher::TOPIC_FULL)
                ->getConnection()
                ->getName();
            $consumerConnection = $this->consumerConfig->getConsumer(self::FULL_CONSUMER)->getConnection();
        } catch (\Throwable $e) {
            throw new LocalizedException(__(
                'The Emporiqa sync queue is not set up yet. Run bin/magento setup:upgrade and try again.'
            ));
        }

        if ($publisherConnection !== 'db' || $consumerConnection !== 'db') {
            throw new LocalizedException(__(
                'The Emporiqa sync queue must use Magento\'s MySQL queue ("db" connection), but it is configured '
                . 'to use "%1". Remove the override for the emporiqa.sync.full topic from app/etc/env.php.',
                $publisherConnection !== 'db' ? $publisherConnection : $consumerConnection
            ));
        }
    }

    private function label(string $entity): string
    {
        return $entity === SyncMessage::ENTITY_PAGES ? 'page' : 'product';
    }

    /**
     * Magento's MySQL queue cleanup (cron `mysqlmq_clean_messages`) retires
     * messages by age. If a store has shortened those ages, chunks still
     * waiting could be retired unsent, or a dead consumer's chunk re-delivered
     * and acknowledged without being processed, and either would look done.
     * Refuse to start rather than risk finalizing such a session.
     *
     * @throws LocalizedException
     */
    private function assertQueueCleanupKeepsPendingMessages(): void
    {
        $newLifetime = (int) $this->scopeConfig->getValue(self::XML_NEW_MESSAGES_LIFETIME);
        $retryAfter = (int) $this->scopeConfig->getValue(self::XML_RETRY_IN_PROGRESS_AFTER);

        $minNewLifetime = (int) ceil(MessageProcessor::RUN_MAX_AGE_SECONDS / 60) + 60;
        $minRetryAfter = (int) ceil(MessageProcessor::STALE_AFTER_SECONDS / 60) * 2;

        if ($newLifetime > 0 && $newLifetime < $minNewLifetime) {
            throw new LocalizedException(__(
                'Magento deletes queued messages that wait longer than %1 minutes (Stores > Configuration > '
                . 'Advanced > System > MySQL Message Queue Cleanup > New Messages Lifetime). A full sync can take '
                . 'up to a day, so set it to at least %2 minutes before syncing.',
                $newLifetime,
                $minNewLifetime
            ));
        }

        if ($retryAfter > 0 && $retryAfter < $minRetryAfter) {
            throw new LocalizedException(__(
                'Magento retries queue messages that are in progress for longer than %1 minutes (Stores > '
                . 'Configuration > Advanced > System > MySQL Message Queue Cleanup > Retry Messages In Progress '
                . 'After). Set it to at least %2 minutes before syncing.',
                $retryAfter,
                $minRetryAfter
            ));
        }
    }

    private function runWatchdogIfDue(string $entity): void
    {
        $key = self::WATCHDOG_CACHE_KEY . $entity;
        if ($this->cache->load($key)) {
            return;
        }
        $this->cache->save('1', $key, [], self::WATCHDOG_INTERVAL_SECONDS);

        $this->watchdog->check($entity);
    }
}
