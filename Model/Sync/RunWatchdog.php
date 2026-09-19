<?php

declare(strict_types=1);

namespace Emporiqa\ChatAssistant\Model\Sync;

use Emporiqa\ChatAssistant\Model\Queue\SyncPublisher;
use Psr\Log\LoggerInterface;

/**
 * Keeps a full sync from stalling silently. Runs from cron and from status
 * checks, and only ever acts on a run that is still marked active:
 *
 * - expires a run older than Emporiqa's session lifetime;
 * - fails a run whose chunk queueing was interrupted;
 * - re-queues the finish message when its chain broke (its consumer died or
 *   it errored), under a new nonce so a late copy of the old one stands down.
 *
 * Stuck chunks are re-queued by the finish message itself (MessageProcessor).
 */
class RunWatchdog
{
    /** A run still queueing chunks after this long lost the process that was queueing them. */
    private const QUEUEING_TIMEOUT_SECONDS = 1800;

    public function __construct(
        private RunStateStorage $runState,
        private RunTracker $runTracker,
        private SyncPublisher $publisher,
        private Clock $clock,
        private LoggerInterface $logger,
    ) {}

    public function check(string $entity): void
    {
        $state = $this->runState->load($entity);
        if (!RunStateStorage::isActive($state)) {
            return;
        }

        $session = (string) $state['session'];
        $now = $this->clock->now();
        $age = $now - (int) $state['started_at'];

        if ($age > MessageProcessor::RUN_MAX_AGE_SECONDS) {
            $this->runState->update($entity, $session, [
                'status' => RunStateStorage::STATUS_EXPIRED,
                'finished_at' => $now,
                'final' => $this->runTracker->getProgress(
                    $entity,
                    $session,
                    (int) ($state['chunks'] ?? 0),
                    MessageProcessor::STALE_AFTER_SECONDS
                ),
                'error' => 'The sync did not finish in time, after which Emporiqa drops the session. '
                    . 'Nothing was removed from Emporiqa. Check that the queue consumers are running, then sync again.',
            ]);
            return;
        }

        if ($state['status'] === RunStateStorage::STATUS_QUEUEING) {
            if ($age > self::QUEUEING_TIMEOUT_SECONDS) {
                $this->runState->update($entity, $session, [
                    'status' => RunStateStorage::STATUS_FAILED,
                    'finished_at' => $now,
                    'error' => 'Queueing the sync was interrupted before it finished. Nothing was removed from Emporiqa. '
                        . 'Start the sync again.',
                ]);
            }
            return;
        }

        if ($this->isFinishChainAlive($entity, $session)) {
            return;
        }

        // The finish handler may have concluded the run in the meantime.
        $state = $this->runState->load($entity);
        if ($state === null
            || $state['session'] !== $session
            || ($state['status'] ?? null) !== RunStateStorage::STATUS_RUNNING
        ) {
            return;
        }

        $nonce = bin2hex(random_bytes(4));
        $this->runState->update($entity, $session, ['nonce' => $nonce]);
        $this->publisher->publish(SyncMessage::finish($entity, $session, (int) $state['chunks'], $nonce));

        $this->logger->warning('Emporiqa: restarted the finish check of a full sync', [
            'entity' => $entity,
            'session' => $session,
        ]);
    }

    private function isFinishChainAlive(string $entity, string $session): bool
    {
        $finish = $this->runTracker->getLatestFinish($entity, $session);
        if ($finish === null) {
            return false;
        }

        if (in_array($finish['status'], [RunTracker::STATUS_NEW, RunTracker::STATUS_RETRY_REQUIRED], true)) {
            return true;
        }

        return $finish['status'] === RunTracker::STATUS_IN_PROGRESS
            && $finish['age'] <= MessageProcessor::STALE_AFTER_SECONDS;
    }
}
