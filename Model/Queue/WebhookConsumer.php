<?php

declare(strict_types=1);

namespace Emporiqa\ChatAssistant\Model\Queue;

use Emporiqa\ChatAssistant\Model\Sync\Clock;
use Emporiqa\ChatAssistant\Model\Sync\EventSender;
use Emporiqa\ChatAssistant\Model\Sync\MessageProcessor;
use Emporiqa\ChatAssistant\Model\Sync\SendReport;
use Psr\Log\LoggerInterface;

/**
 * Sends queued ready-made events (deletions, availability, orders).
 *
 * Magento never retries a message whose consumer throws, so a temporary
 * failure is handled here: the events are re-queued as a new message and
 * this one is acknowledged. Only permanent failures throw, which leaves the
 * message in queue_message_status as an error for the dashboard to report.
 */
class WebhookConsumer
{
    /** How long one message may wait on Emporiqa back-off before it is re-queued. */
    private const BUDGET_SECONDS = 300;

    public function __construct(
        private EventSender $eventSender,
        private WebhookPublisher $webhookPublisher,
        private LoggerInterface $logger,
        private Clock $clock,
    ) {}

    public function process(string $message): void
    {
        try {
            // Decode as objects so empty JSON objects (`{}`) survive the round
            // trip; decoding to arrays would turn them into `[]`.
            $decoded = json_decode($message, false, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            $this->logger->error('Failed to decode queued Emporiqa webhook message', [
                'error' => $e->getMessage(),
            ]);
            return;
        }

        [$events, $attempt, $since] = $this->unwrap($decoded);
        if (empty($events)) {
            return;
        }

        $report = $this->eventSender->send($events, self::BUDGET_SECONDS, $attempt);

        switch ($report->getOutcome()) {
            case SendReport::DELIVERED:
                if (!empty($report->getRejected())) {
                    throw new \RuntimeException(sprintf(
                        'Emporiqa rejected %d event(s): %s',
                        count($report->getRejected()),
                        implode(', ', array_keys($report->getRejected()))
                    ));
                }
                return;

            case SendReport::THROTTLED:
                $this->webhookPublisher->publishOrFail($events, $attempt, $since);
                return;

            case SendReport::FAILED:
                $now = $this->clock->now();
                $giveUp = $attempt + 1 >= MessageProcessor::MAX_ATTEMPTS
                    && $since > 0
                    && $now - $since >= MessageProcessor::FAILURE_WINDOW_SECONDS;
                if (!$giveUp) {
                    $this->webhookPublisher->publishOrFail($events, $attempt + 1, $since > 0 ? $since : $now);
                    return;
                }
                break;
        }

        throw new \RuntimeException(sprintf(
            'Emporiqa webhook delivery failed (%d events): %s',
            count($events),
            $report->getError() ?? 'unknown reason'
        ));
    }

    /**
     * @return array{0: array<int, mixed>, 1: int, 2: int} Events, attempt number, time of the first failure
     */
    private function unwrap(mixed $decoded): array
    {
        // Messages queued before 1.3.0 are a bare list of events.
        if (is_array($decoded)) {
            return [$decoded, 0, 0];
        }

        if (is_object($decoded) && isset($decoded->events) && is_array($decoded->events)) {
            return [$decoded->events, (int) ($decoded->attempt ?? 0), (int) ($decoded->since ?? 0)];
        }

        return [[], 0, 0];
    }
}
