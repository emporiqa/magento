<?php

declare(strict_types=1);

namespace Emporiqa\ChatAssistant\Model\Sync;

use Emporiqa\ChatAssistant\Model\Inventory\CompositeParents;
use Emporiqa\ChatAssistant\Model\Queue\SyncPublisher;
use Psr\Log\LoggerInterface;

/**
 * Processes one sync queue message (a full-sync chunk, the full-sync finish
 * marker, or a live change). Shared by the cron consumers, the CLI and the
 * admin dashboard, so every path retries and records failures the same way.
 *
 * Contract with the queue:
 * - Returning normally acknowledges the message. When the work has to be
 *   retried later, a fresh copy is queued first (see requeue()).
 * - Throwing marks the message as an error. That only happens for permanent
 *   failures, and for a full-sync chunk it keeps the session from being
 *   finalized, so Emporiqa never deletes items it didn't receive.
 */
class MessageProcessor
{
    /**
     * A message fails for good only after this many re-queues for server or
     * network errors AND once the errors have lasted FAILURE_WINDOW_SECONDS,
     * so a short outage never fails a message however fast it is retried.
     */
    public const MAX_ATTEMPTS = 6;
    public const FAILURE_WINDOW_SECONDS = 1800;

    /** A chunk IN_PROGRESS for longer than this lost its consumer and is re-queued. */
    public const STALE_AFTER_SECONDS = 1800;

    /** Emporiqa drops a sync session after 24 hours; stop waiting on a run before then. */
    public const RUN_MAX_AGE_SECONDS = 23 * 3600;

    public function __construct(
        private RunStateStorage $runState,
        private RunTracker $runTracker,
        private EventBuilder $eventBuilder,
        private EventSender $eventSender,
        private SyncPublisher $publisher,
        private CacheCleaner $cacheCleaner,
        private Clock $clock,
        private LoggerInterface $logger,
        // Wired in di.xml; without it a changed part does not re-send its bundle or grouped product.
        private ?CompositeParents $compositeParents = null,
    ) {}

    /**
     * @param int $budgetSeconds How long this call may wait on Emporiqa back-off before re-queuing
     * @param int $finishWaitSeconds Pause before re-checking a full sync whose chunks are still running
     * @return int|null Seconds Emporiqa asked us to wait, when the message was re-queued because of back-off
     * @throws \RuntimeException When the message failed for good
     */
    public function process(SyncMessage $message, int $budgetSeconds, int $finishWaitSeconds = 10): ?int
    {
        return match ($message->getKind()) {
            SyncMessage::KIND_CHUNK => $this->processChunk($message, $budgetSeconds),
            SyncMessage::KIND_FINISH => $this->processFinish($message, $budgetSeconds, $finishWaitSeconds),
            default => $this->processLive($message, $budgetSeconds),
        };
    }

    private function processChunk(SyncMessage $message, int $budgetSeconds): ?int
    {
        $entity = $message->getEntity();
        $session = (string) $message->getSession();

        $state = $this->runState->load($entity);
        if (!RunStateStorage::isActive($state) || $state['session'] !== $session) {
            // Cancelled, expired, failed or replaced by a newer run.
            return null;
        }

        try {
            $startedAt = $this->clock->now();
            $this->cacheCleaner->clean();
            try {
                $built = $this->eventBuilder->buildForFullSync($entity, $message->getIds());
            } catch (\Throwable $e) {
                // Loading the chunk failed (deadlock, lost DB connection):
                // retry it like a failed delivery.
                $report = $this->failedReport($e);
                $this->noteRetry($entity, $session, $message, $report);
                return $this->settle($message, $report, []);
            }
            $report = $this->eventSender->send(
                $this->tagWithSession($built['events'], $session),
                $budgetSeconds,
                $message->getAttempt()
            );
            $this->resendChangedMeanwhile($entity, $built['events'], $startedAt);

            if ($report->getOutcome() === SendReport::FATAL) {
                // Bad credentials, unknown store, inactive subscription: every
                // other chunk would fail the same way, so stop the run now.
                $this->runState->update($entity, $session, [
                    'status' => RunStateStorage::STATUS_FAILED,
                    'finished_at' => $this->clock->now(),
                    'error' => $report->getError(),
                    'final' => $this->finalProgress($entity, $session),
                ]);
            }

            $this->noteRetry($entity, $session, $message, $report);
            return $this->settle($message, $report, $built['failed']);
        } catch (\Throwable $e) {
            $this->recordChunkFailure($entity, $session, $message->getNumber(), $e->getMessage());
            throw $e;
        }
    }

    /**
     * Queue the bundle and grouped products these products are part of: their
     * price follows their parts. They wait behind what is queued already, and
     * one that waits is not queued again, so an import that changes many parts
     * sends each of them once, after the last part.
     *
     * @param int[] $ids
     * @return void
     */
    private function queueCompositeParents(array $ids): void
    {
        try {
            $parents = array_diff($this->compositeParents?->ofChildren(array_values(array_unique($ids))) ?? [], $ids);
            // One part can be in thousands of bundles; the waiting check compares text for every ID.
            foreach (array_chunk($parents, 100) as $chunk) {
                $this->publisher->publishLive(
                    SyncMessage::ENTITY_PRODUCTS,
                    array_diff($chunk, $this->runTracker->findWaitingLiveProductIds($chunk))
                );
            }
        } catch (\Throwable $e) {
            $this->logger->error('Emporiqa: failed to queue the bundle or grouped products of a changed product', [
                'product_ids' => $ids,
                'error' => $e->getMessage(),
            ]);
        }
    }

    private function processLive(SyncMessage $message, int $budgetSeconds): ?int
    {
        $entity = $message->getEntity();

        $this->cacheCleaner->clean();
        try {
            $built = $message->hasMovedVariations()
                ? $this->eventBuilder->buildForMovedVariations($message->getIds())
                : $this->eventBuilder->buildForLive($entity, $message->getIds(), $message->isCreated());
        } catch (\Throwable $e) {
            return $this->settle($message, $this->failedReport($e), []);
        }

        if ($entity === SyncMessage::ENTITY_PRODUCTS) {
            $this->queueCompositeParents([...$message->getIds(), ...$this->eventBuilder->getIds($built['events'])]);
        }

        // While a full sync runs, tag live changes with its session so Emporiqa
        // counts them as seen. Otherwise an item created after the sync listed
        // its IDs would be deleted when the session completes.
        $events = $built['events'];
        $session = $this->runState->getActiveSession($entity);
        if ($session !== null) {
            $events = $this->tagWithSession($events, $session);
        }

        $report = $this->eventSender->send($events, $budgetSeconds, $message->getAttempt());
        $this->resendChangedMeanwhile($entity, $events);

        return $this->settle($message, $report, $built['failed']);
    }

    /**
     * Queue what was deleted or changed while its older copy was on its way.
     *
     * A delete leaves through another queue, and during a full sync so does
     * every change. When it arrived first, the copy just sent replaced it, so
     * the live queue sends it again.
     *
     * @param string $entity
     * @param array<int, array<string, mixed>> $events What was just sent
     * @param int|null $startedAt Full sync only: when its items began to be read
     * @return void
     */
    private function resendChangedMeanwhile(string $entity, array $events, ?int $startedAt = null): void
    {
        try {
            $ids = $entity === SyncMessage::ENTITY_PRODUCTS ? $this->eventBuilder->findDeletedProductIds($events) : [];
            if ($startedAt !== null) {
                array_push($ids, ...$this->runTracker->findIdsSentSince(
                    $entity,
                    $this->eventBuilder->getIds($events),
                    $this->clock->now() - $startedAt
                ));
            }
            $this->publisher->publishLive($entity, $ids);
        } catch (\Throwable $e) {
            $this->logger->warning('Emporiqa: could not check for changes made during a sync', [
                'error' => $e->getMessage(),
            ]);
        }
    }

    private function processFinish(SyncMessage $message, int $budgetSeconds, int $finishWaitSeconds): ?int
    {
        $entity = $message->getEntity();
        $session = (string) $message->getSession();

        $state = $this->runState->load($entity);
        if ($state === null
            || $state['session'] !== $session
            || ($state['status'] ?? null) !== RunStateStorage::STATUS_RUNNING
            || ($state['nonce'] ?? null) !== $message->getFlag()
        ) {
            // The run ended, or the watchdog replaced this finish message with a newer one.
            return null;
        }

        $now = $this->clock->now();
        if ($now - (int) $state['started_at'] > self::RUN_MAX_AGE_SECONDS) {
            $this->conclude($entity, $session, RunStateStorage::STATUS_EXPIRED, sprintf(
                'The sync did not finish within %d hours, after which Emporiqa drops the session. '
                . 'Nothing was removed from Emporiqa. Check that the queue consumers are running, then sync again.',
                (int) (self::RUN_MAX_AGE_SECONDS / 3600)
            ));
            return null;
        }

        $expected = (int) ($state['chunks'] ?? 0);
        $stats = $this->runTracker->getChunkStats($entity, $session, self::STALE_AFTER_SECONDS);

        if ($expected > 0 && $stats['found'] === 0) {
            $this->conclude($entity, $session, RunStateStorage::STATUS_FAILED, sprintf(
                'None of the %d queued chunks can be found in the MySQL queue tables, so progress can\'t be '
                . 'verified and the sync was not finalized. The Emporiqa queue topics must use the "db" connection.',
                $expected
            ));
            return null;
        }

        foreach ($stats['stale'] as $messageId) {
            $this->requeueStaleChunk($messageId);
        }

        if ($stats['pending'] > 0) {
            $this->clock->sleep($finishWaitSeconds);
            $this->requeue($message);
            return null;
        }

        $failed = max($stats['failed'], count($state['failed_chunks'] ?? []));
        if ($failed > 0) {
            $this->conclude($entity, $session, RunStateStorage::STATUS_FAILED, sprintf(
                '%d of %d chunks failed, so the sync was not finalized and nothing was removed from Emporiqa. '
                . 'Last error: %s',
                $failed,
                $expected,
                (string) ($state['error'] ?? 'see var/log/system.log')
            ));
            return null;
        }

        // Every chunk was delivered (chunks missing from the tables were
        // cleaned up after completing: failures are recorded in the run state
        // and survive that cleanup). Emporiqa may now remove unseen items.
        $report = $this->eventSender->send(
            [['type' => 'sync.complete', 'data' => ['session_id' => $session, 'entity' => $entity]]],
            $budgetSeconds,
            $message->getAttempt()
        );

        if ($report->isDelivered() && empty($report->getRejected())) {
            $this->conclude($entity, $session, RunStateStorage::STATUS_COMPLETED, null);
            return null;
        }

        if ($report->getOutcome() === SendReport::THROTTLED || $report->getOutcome() === SendReport::FAILED) {
            $this->requeue($message->withNextAttempt($this->clock->now()));
            return $report->getRetryAfter();
        }

        $this->conclude($entity, $session, RunStateStorage::STATUS_FAILED, sprintf(
            'Emporiqa refused to complete the sync session: %s',
            $report->getError() ?? implode('; ', $report->getRejected())
        ));
        return null;
    }

    /**
     * Decide what happens to a chunk or live message after sending.
     *
     * @param array<string, string> $formatFailures identification_number => reason
     * @throws \RuntimeException When the message failed for good
     */
    private function settle(SyncMessage $message, SendReport $report, array $formatFailures): ?int
    {
        switch ($report->getOutcome()) {
            case SendReport::DELIVERED:
                $failures = $formatFailures + $report->getRejected();
                if (!empty($failures)) {
                    throw new \RuntimeException(sprintf(
                        'Emporiqa: %d item(s) could not be synced: %s',
                        count($failures),
                        $this->summarize($failures)
                    ));
                }
                return null;

            case SendReport::THROTTLED:
                // Emporiqa is asking us to slow down; that's not a failure,
                // so the attempt counter doesn't move.
                $this->requeue($message);
                return $report->getRetryAfter();

            case SendReport::FAILED:
                if ($this->shouldGiveUp($message)) {
                    throw new \RuntimeException(sprintf(
                        'Emporiqa: giving up after %d attempts over %d minutes: %s',
                        $message->getAttempt() + 1,
                        (int) (($this->clock->now() - $message->getSince()) / 60),
                        $report->getError() ?? 'unknown error'
                    ));
                }
                $this->requeue($message->withNextAttempt($this->clock->now()));
                return null;

            default:
                throw new \RuntimeException('Emporiqa: ' . ($report->getError() ?? 'webhook rejected'));
        }
    }

    private function failedReport(\Throwable $e): SendReport
    {
        $this->logger->warning('Emporiqa: could not load items for sync, will retry', ['error' => $e->getMessage()]);
        $report = new SendReport();
        $report->setOutcome(SendReport::FAILED, 'Loading items failed: ' . $e->getMessage());

        return $report;
    }

    private function shouldGiveUp(SyncMessage $message): bool
    {
        return $message->getAttempt() + 1 >= self::MAX_ATTEMPTS
            && $message->getSince() > 0
            && $this->clock->now() - $message->getSince() >= self::FAILURE_WINDOW_SECONDS;
    }

    /**
     * Queue a fresh copy of the work. Must succeed before the current message
     * is acknowledged, so if queueing fails the exception propagates and the
     * current message is marked as an error instead of silently vanishing.
     */
    private function requeue(SyncMessage $message): void
    {
        $this->publisher->publish($message);
    }

    /**
     * Re-queue a chunk whose consumer died mid-processing. The stuck message
     * stays as it is: the tracker only looks at each chunk's newest message.
     * Magento can't simply re-deliver it, because the dead consumer's lock
     * would make the next consumer acknowledge it without processing.
     */
    private function requeueStaleChunk(int $messageId): void
    {
        $body = $this->runTracker->getMessageBody($messageId);
        if ($body === null) {
            return;
        }

        try {
            $chunk = SyncMessage::fromString($body);
        } catch (\InvalidArgumentException $e) {
            return;
        }

        $this->logger->warning('Emporiqa: re-queuing a sync chunk whose consumer stopped responding', [
            'session' => $chunk->getSession(),
            'chunk' => $chunk->getNumber(),
            'message_id' => $messageId,
        ]);
        $this->requeue($chunk->withNextAttempt($this->clock->now()));
    }

    /**
     * A chunk re-queued after a server or network error is not a failure
     * yet, so nothing else tells the admin why the run stopped moving. Keep
     * the error on the run while it lasts; a delivered chunk clears it.
     *
     * @param string $entity
     * @param string $session
     * @param SyncMessage $message
     * @param SendReport $report
     * @return void
     */
    private function noteRetry(string $entity, string $session, SyncMessage $message, SendReport $report): void
    {
        try {
            if ($report->getOutcome() === SendReport::FAILED) {
                $this->runState->update($entity, $session, [
                    'retry_error' => mb_substr((string) $report->getError(), 0, 500),
                    'retry_attempt' => $message->getAttempt() + 1,
                    'retry_at' => $this->clock->now(),
                ]);
            } elseif ($report->isDelivered() && !empty($this->runState->load($entity)['retry_error'])) {
                $this->runState->update($entity, $session, ['retry_error' => null, 'retry_attempt' => null]);
            }
        } catch (\Throwable $e) {
            $this->logger->warning('Emporiqa: could not record a sync retry', ['error' => $e->getMessage()]);
        }
    }

    private function recordChunkFailure(string $entity, string $session, int $chunkNumber, string $error): void
    {
        try {
            $state = $this->runState->load($entity);
            if ($state === null || $state['session'] !== $session) {
                return;
            }
            $failedChunks = array_map('intval', (array) ($state['failed_chunks'] ?? []));
            $failedChunks[] = $chunkNumber;
            $this->runState->update($entity, $session, [
                'failed_chunks' => array_values(array_unique($failedChunks)),
                // A run that already ended keeps the reason it ended with.
                'error' => RunStateStorage::isActive($state) || empty($state['error'])
                    ? mb_substr($error, 0, 1000)
                    : $state['error'],
            ]);
        } catch (\Throwable $e) {
            $this->logger->error('Emporiqa: could not record a failed sync chunk', [
                'session' => $session,
                'chunk' => $chunkNumber,
                'error' => $e->getMessage(),
            ]);
        }
    }

    private function conclude(string $entity, string $session, string $status, ?string $error): void
    {
        $this->runState->update($entity, $session, [
            'status' => $status,
            'finished_at' => $this->clock->now(),
            'error' => $error,
            'final' => $this->finalProgress($entity, $session),
        ]);

        $context = ['entity' => $entity, 'session' => $session, 'status' => $status];
        if ($status === RunStateStorage::STATUS_COMPLETED) {
            $this->logger->info('Emporiqa: full sync completed', $context);
        } else {
            $this->logger->error('Emporiqa: full sync ended without completing', $context + ['error' => $error]);
        }
    }

    /**
     * Progress at the moment a run ends (see FullSyncService::getStatus()).
     *
     * @return array{done: int, failed: int, pending: int}|null
     */
    private function finalProgress(string $entity, string $session): ?array
    {
        try {
            $state = $this->runState->load($entity);

            return $this->runTracker->getProgress(
                $entity,
                $session,
                (int) ($state['chunks'] ?? 0),
                self::STALE_AFTER_SECONDS
            );
        } catch (\Throwable $e) {
            return null;
        }
    }

    /**
     * @param array<int, array<string, mixed>> $events
     * @return array<int, array<string, mixed>>
     */
    private function tagWithSession(array $events, string $session): array
    {
        foreach ($events as &$event) {
            $event['data']['sync_session_id'] = $session;
        }
        unset($event);

        return $events;
    }

    /**
     * @param array<string, string> $failures
     */
    private function summarize(array $failures): string
    {
        $parts = [];
        foreach (array_slice($failures, 0, 5, true) as $id => $reason) {
            $parts[] = $id . ' (' . mb_substr($reason, 0, 200) . ')';
        }
        if (count($failures) > 5) {
            $parts[] = sprintf('and %d more', count($failures) - 5);
        }

        return implode('; ', $parts);
    }
}
