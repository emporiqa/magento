<?php

declare(strict_types=1);

namespace Emporiqa\ChatAssistant\Model;

use Magento\Framework\HTTP\Client\CurlFactory;
use Psr\Log\LoggerInterface;

class WebhookClient
{
    private const TIMEOUT = 30;

    /**
     * Friendly message from the most recent failed sendBatchEvents call,
     * or null after a success. Read by user-triggered flows (admin Sync /
     * CLI sync commands) to show the operator the real reason instead of
     * a bare boolean false.
     */
    private ?string $lastError = null;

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
            $this->lastError = 'Webhook not configured: missing URL or secret.';
            $this->logger->error('Emporiqa webhook not configured: missing URL or secret');
            return false;
        }

        try {
            $payload = json_encode(['events' => $events], JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            // A payload that can't be encoded (e.g. invalid UTF-8 in product
            // data) must fail like any other send — callers expect a bool,
            // not an exception out of the sync/CLI flow.
            $this->lastError = 'Failed to encode webhook payload: ' . $e->getMessage();
            $this->logger->error('Emporiqa webhook payload encoding failed', [
                'error' => $e->getMessage(),
            ]);
            return false;
        }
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
                $body = $curl->getBody();
                $this->lastError = $this->buildFriendlyError($statusCode, $body);
                $this->logger->error('Emporiqa webhook failed', [
                    'url' => $url,
                    'status_code' => $statusCode,
                    'response' => $body,
                ]);
            } else {
                $this->lastError = null;
                $this->logger->info('Emporiqa webhook sent', [
                    'url' => $url,
                    'events_count' => count($events),
                ]);
            }

            return $success;
        } catch (\Exception $e) {
            $this->lastError = $e->getMessage() ?: 'Webhook request failed.';
            $this->logger->error('Emporiqa webhook error', [
                'url' => $url,
                'error' => $e->getMessage(),
            ]);
            return false;
        }
    }

    /**
     * Friendly message from the most recent failed sendBatchEvents /
     * startSyncSession / completeSyncSession call. Cleared on success.
     */
    public function getLastError(): ?string
    {
        return $this->lastError;
    }

    /**
     * Turn an HTTP failure into a single human-readable line by pulling
     * the most informative field out of the Django response (`error`,
     * `detail`, `message`, `errors[0]`, plus `hint` when present). Mirrors
     * the PrestaShop implementation so the same wording shows up across
     * integrations. Returns a status-code fallback when the body isn't
     * parseable JSON.
     */
    public function buildFriendlyError(int $statusCode, string $body): string
    {
        $decoded = json_decode($body, true);
        if (!is_array($decoded)) {
            $snippet = strlen($body) > 200 ? substr($body, 0, 200) . '...' : $body;
            $snippet = trim($snippet);
            return $snippet !== ''
                ? sprintf('HTTP %d: %s', $statusCode, $snippet)
                : sprintf('HTTP %d (no response body)', $statusCode);
        }

        $parts = [];
        foreach (['error', 'detail', 'message'] as $key) {
            if (!empty($decoded[$key]) && is_string($decoded[$key])) {
                $parts[] = $decoded[$key];
                break;
            }
        }
        if (!empty($decoded['errors']) && is_array($decoded['errors'])) {
            $first = reset($decoded['errors']);
            $parts[] = is_string($first) ? $first : json_encode($first);
        }
        if (!empty($decoded['hint']) && is_string($decoded['hint'])) {
            $parts[] = '(' . $decoded['hint'] . ')';
        }

        if (empty($parts)) {
            return sprintf('HTTP %d (no error detail in response)', $statusCode);
        }

        return sprintf('HTTP %d: %s', $statusCode, implode(' ', $parts));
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
        try {
            $payload = json_encode(['events' => $events], JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            return [
                'success' => false,
                'error' => 'Failed to encode webhook payload: ' . $e->getMessage(),
                'url' => $dryRunUrl,
            ];
        }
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
            $success = $statusCode >= 200 && $statusCode < 300;

            $result = [
                'success' => $success,
                'status_code' => $statusCode,
                'dry_run' => $decoded,
                'url' => $dryRunUrl,
            ];

            // On non-2xx, build the same friendly error string the regular
            // sync flows surface ("HTTP 404: Store not found" rather than
            // a bare "Status 404"). The JS reads `error` first, falls back
            // to status code only if missing.
            if (!$success) {
                $result['error'] = $this->buildFriendlyError($statusCode, $body);
            }

            return $result;
        } catch (\Exception $e) {
            return [
                'success' => false,
                'error' => $e->getMessage() ?: 'Request failed',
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
