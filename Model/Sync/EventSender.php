<?php

declare(strict_types=1);

namespace Emporiqa\ChatAssistant\Model\Sync;

use Emporiqa\ChatAssistant\Model\Config;
use Emporiqa\ChatAssistant\Model\WebhookClient;

/**
 * Sends a list of webhook events without losing any to a temporary failure.
 *
 * - 429 / 503 + Retry-After: waits as long as Emporiqa asks, within the time budget.
 * - Other 5xx, timeouts, network errors: a few retries with growing back-off.
 * - 400 with per-event details: drops only the events Emporiqa rejected and resends the rest.
 * - 400 without details / 413: splits the batch in half until the bad event is isolated.
 * - 401 / 403 / 404 / 409: stops immediately.
 *
 * When the budget runs out, the report says so and the caller re-queues the
 * work. Re-sending an event is safe: Emporiqa upserts by identification_number.
 */
class EventSender
{
    /** Seconds to wait before each in-process retry of a server/network error. */
    private const TRANSIENT_BACKOFF = [5, 15, 30];

    /** The back-off above is multiplied by 2^attempt, capped here. */
    private const MAX_BACKOFF_MULTIPLIER = 8;

    private const DEFAULT_THROTTLE_WAIT = 30;
    private const MAX_THROTTLE_WAIT = 300;

    public function __construct(
        private WebhookClient $webhookClient,
        private Config $config,
        private Clock $clock,
    ) {}

    /**
     * @param array<int, array<string, mixed>|object> $events
     * @param int $budgetSeconds Longest this call may spend waiting on back-off and retries
     * @param int $attempt How many times the caller already re-queued this work (widens the back-off)
     * @param int|null $batchSize Events per request; defaults to the configured batch size
     */
    public function send(array $events, int $budgetSeconds, int $attempt = 0, ?int $batchSize = null): SendReport
    {
        $report = new SendReport();
        $events = array_values($events);
        if (empty($events)) {
            return $report;
        }

        $deadline = $this->clock->now() + max(0, $budgetSeconds);
        $batchSize = max(1, $batchSize ?? $this->config->getBatchSize());

        foreach (array_chunk($events, $batchSize) as $batch) {
            if (!$this->sendBatch($batch, $deadline, $attempt, $report)) {
                break;
            }
        }

        return $report;
    }

    /**
     * @param array<int, array<string, mixed>|object> $batch
     * @return bool True to carry on with the next batch, false to stop (the report says why)
     */
    private function sendBatch(array $batch, int $deadline, int $attempt, SendReport $report): bool
    {
        $transientFailures = 0;
        $multiplier = min(2 ** max(0, $attempt), self::MAX_BACKOFF_MULTIPLIER);

        while (true) {
            $result = $this->webhookClient->deliver($batch);
            $outcome = $result->getOutcome();

            if ($outcome === DeliveryResult::OK) {
                $report->addSent(count($batch));
                return true;
            }

            if ($outcome === DeliveryResult::THROTTLED) {
                $wait = min(
                    max($result->getRetryAfter() ?? self::DEFAULT_THROTTLE_WAIT, 1),
                    self::MAX_THROTTLE_WAIT
                );
                if ($this->clock->now() + $wait > $deadline) {
                    $report->setRetryAfter($wait);
                    $report->setOutcome(SendReport::THROTTLED, $result->getError());
                    return false;
                }
                $this->clock->sleep($wait);
                continue;
            }

            if ($outcome === DeliveryResult::TRANSIENT) {
                if ($transientFailures >= count(self::TRANSIENT_BACKOFF)) {
                    $report->setOutcome(SendReport::FAILED, $result->getError());
                    return false;
                }
                $wait = self::TRANSIENT_BACKOFF[$transientFailures++] * $multiplier;
                if ($this->clock->now() + $wait > $deadline) {
                    $report->setOutcome(SendReport::FAILED, $result->getError());
                    return false;
                }
                $this->clock->sleep($wait);
                continue;
            }

            if ($outcome === DeliveryResult::INVALID) {
                $remaining = $this->dropInvalidEvents($batch, $result->getInvalidEvents(), $report);
                if (count($remaining) < count($batch)) {
                    if (empty($remaining)) {
                        return true;
                    }
                    $batch = $remaining;
                    continue;
                }
                // Emporiqa didn't say which event is bad: split to isolate it.
                return $this->splitAndSend($batch, $deadline, $attempt, $report, $result->getError() ?? 'Rejected');
            }

            if ($outcome === DeliveryResult::TOO_LARGE) {
                return $this->splitAndSend($batch, $deadline, $attempt, $report, $result->getError() ?? 'Too large');
            }

            $report->setOutcome(SendReport::FATAL, $result->getError());
            return false;
        }
    }

    /**
     * @param array<int, array<string, mixed>|object> $batch
     * @param array<int, string> $invalid Event index => reason
     * @return array<int, array<string, mixed>|object> The events Emporiqa did not reject
     */
    private function dropInvalidEvents(array $batch, array $invalid, SendReport $report): array
    {
        if (empty($invalid)) {
            return $batch;
        }

        $remaining = [];
        foreach (array_values($batch) as $index => $event) {
            if (isset($invalid[$index])) {
                $report->reject($this->identify($event), $invalid[$index]);
                continue;
            }
            $remaining[] = $event;
        }

        return $remaining;
    }

    /**
     * @param array<int, array<string, mixed>|object> $batch
     */
    private function splitAndSend(array $batch, int $deadline, int $attempt, SendReport $report, string $reason): bool
    {
        if (count($batch) === 1) {
            $report->reject($this->identify($batch[0]), $reason);
            return true;
        }

        $half = (int) ceil(count($batch) / 2);

        return $this->sendBatch(array_slice($batch, 0, $half), $deadline, $attempt, $report)
            && $this->sendBatch(array_slice($batch, $half), $deadline, $attempt, $report);
    }

    /**
     * @param array<string, mixed>|object $event
     */
    private function identify(array|object $event): string
    {
        $event = (array) $event;
        $data = (array) ($event['data'] ?? []);

        return (string) ($data['identification_number'] ?? $event['type'] ?? 'unknown');
    }
}
