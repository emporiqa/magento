<?php

declare(strict_types=1);

namespace Emporiqa\ChatAssistant\Model;

use Magento\Framework\HTTP\Client\CurlFactory;
use Psr\Log\LoggerInterface;

class WebhookClient
{
    private const TIMEOUT = 30;

    public function __construct(
        private Config $config,
        private CurlFactory $curlFactory,
        private LoggerInterface $logger,
    ) {}

    public function sendEvent(string $type, array $data): bool
    {
        return $this->sendBatchEvents([['type' => $type, 'data' => $data]]);
    }

    public function sendBatchEvents(array $events): bool
    {
        if (empty($events)) {
            return true;
        }

        $url = $this->config->getWebhookEndpoint();
        $secret = $this->config->getWebhookSecret();

        if (empty($url) || empty($secret)) {
            $this->logger->error('Emporiqa webhook not configured: missing URL or secret');
            return false;
        }

        $payload = json_encode(['events' => $events], JSON_THROW_ON_ERROR);
        $signature = hash_hmac('sha256', $payload, $secret);

        $curl = $this->curlFactory->create();
        $curl->setTimeout(self::TIMEOUT);
        $curl->addHeader('Content-Type', 'application/json');
        $curl->addHeader('X-Webhook-Signature', $signature);

        try {
            $curl->post($url, $payload);
            $statusCode = $curl->getStatus();
            $success = $statusCode >= 200 && $statusCode < 300;

            if (!$success) {
                $this->logger->error('Emporiqa webhook failed', [
                    'url' => $url,
                    'status_code' => $statusCode,
                    'response' => $curl->getBody(),
                ]);
            } else {
                $this->logger->info('Emporiqa webhook sent', [
                    'url' => $url,
                    'events_count' => count($events),
                ]);
            }

            return $success;
        } catch (\Exception $e) {
            $this->logger->error('Emporiqa webhook error', [
                'url' => $url,
                'error' => $e->getMessage(),
            ]);
            return false;
        }
    }

    public function startSyncSession(string $entity): ?string
    {
        $sessionId = $entity . '-' . bin2hex(random_bytes(8));

        $event = [
            'type' => 'sync.start',
            'data' => [
                'session_id' => $sessionId,
                'entity' => $entity,
            ],
        ];

        if ($this->sendBatchEvents([$event])) {
            return $sessionId;
        }

        return null;
    }

    public function completeSyncSession(string $sessionId, string $entity): bool
    {
        $event = [
            'type' => 'sync.complete',
            'data' => [
                'session_id' => $sessionId,
                'entity' => $entity,
            ],
        ];

        return $this->sendBatchEvents([$event]);
    }

    /**
     * Send events to the dry run endpoint for validation without storing data.
     *
     * @return array{success: bool, status_code?: int, dry_run?: array, error?: string, url: string}
     */
    public function dryRun(array $events): array
    {
        $url = $this->config->getWebhookEndpoint();
        $secret = $this->config->getWebhookSecret();

        if (empty($url) || empty($secret)) {
            return [
                'success' => false,
                'error' => 'Webhook not configured: missing URL or secret',
                'url' => $url,
            ];
        }

        $dryRunUrl = $url . (str_contains($url, '?') ? '&' : '?') . 'dry_run=true';
        $payload = json_encode(['events' => $events], JSON_THROW_ON_ERROR);
        $signature = hash_hmac('sha256', $payload, $secret);

        $curl = $this->curlFactory->create();
        $curl->setTimeout(self::TIMEOUT);
        $curl->addHeader('Content-Type', 'application/json');
        $curl->addHeader('X-Webhook-Signature', $signature);

        try {
            $curl->post($dryRunUrl, $payload);
            $statusCode = $curl->getStatus();
            $body = $curl->getBody();
            $decoded = json_decode($body, true);

            return [
                'success' => $statusCode >= 200 && $statusCode < 300,
                'status_code' => $statusCode,
                'dry_run' => $decoded,
                'url' => $dryRunUrl,
            ];
        } catch (\Exception $e) {
            return [
                'success' => false,
                'error' => $e->getMessage(),
                'url' => $dryRunUrl,
            ];
        }
    }

    public function testConnection(): array
    {
        $url = $this->config->getWebhookEndpoint();
        $payload = json_encode([
            'events' => [
                [
                    'type' => 'sync.start',
                    'data' => [
                        'session_id' => 'connection-test-' . bin2hex(random_bytes(8)),
                        'entity' => 'products',
                    ],
                ],
            ],
        ], JSON_THROW_ON_ERROR);

        $signature = hash_hmac('sha256', $payload, $this->config->getWebhookSecret());

        $curl = $this->curlFactory->create();
        $curl->setTimeout(self::TIMEOUT);
        $curl->addHeader('Content-Type', 'application/json');
        $curl->addHeader('X-Webhook-Signature', $signature);

        try {
            $curl->post($url, $payload);
            $statusCode = $curl->getStatus();

            return [
                'success' => $statusCode >= 200 && $statusCode < 300,
                'status_code' => $statusCode,
                'response' => $curl->getBody(),
                'url' => $url,
            ];
        } catch (\Exception $e) {
            return [
                'success' => false,
                'error' => $e->getMessage(),
                'url' => $url,
            ];
        }
    }
}
