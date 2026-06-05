<?php

declare(strict_types=1);

namespace Emporiqa\ChatAssistant\Model\Queue;

use Emporiqa\ChatAssistant\Model\WebhookClient;
use Psr\Log\LoggerInterface;

class WebhookConsumer
{
    public function __construct(
        private WebhookClient $webhookClient,
        private LoggerInterface $logger,
    ) {}

    /**
     * Process queued webhook events.
     *
     * Throws on delivery failure so Magento's queue marks the message
     * as ERROR (preserved in queue_message_status) rather than silently
     * consuming and discarding it.
     */
    public function process(string $message): void
    {
        try {
            $events = json_decode($message, false, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            $this->logger->error('Failed to decode queued Emporiqa webhook message', [
                'error' => $e->getMessage(),
            ]);
            return;
        }

        if (!is_array($events) || empty($events)) {
            return;
        }

        $success = $this->webhookClient->sendBatchEvents($events);

        if (!$success) {
            // Surface the friendly reason in the exception so it lands in
            // queue_message_status + `queue:consumers:start --single-thread`
            // output — without it the operator just sees a count and has to
            // grep var/log/system.log for the actual reason (401/429/etc).
            $reason = $this->webhookClient->getLastError() ?? 'unknown reason';
            throw new \RuntimeException(sprintf(
                'Emporiqa webhook delivery failed (%d events): %s',
                count($events),
                $reason
            ));
        }
    }
}
