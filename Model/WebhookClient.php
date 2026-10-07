<?php

declare(strict_types=1);

namespace Emporiqa\ChatAssistant\Model;

use Emporiqa\ChatAssistant\Model\Sync\DeliveryResult;
use Magento\Framework\HTTP\Client\Curl;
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
        return $this->deliver($events)->isOk();
    }

    /**
     * Send one webhook request and classify the response so callers can
     * decide whether to back off, retry, split the batch, or give up.
     *
     * Never throws. Also updates getLastError().
     */
    public function deliver(array $events): DeliveryResult
    {
        if (empty($events)) {
            return new DeliveryResult(DeliveryResult::OK);
        }

        $url = $this->config->getWebhookEndpoint();
        $secret = $this->config->getWebhookSecret();

        if (empty($url) || empty($secret)) {
            $this->lastError = 'Webhook not configured: missing URL or secret.';
            $this->logger->error('Emporiqa webhook not configured: missing URL or secret');
            return new DeliveryResult(DeliveryResult::FATAL, 0, null, $this->lastError);
        }

        try {
            $payload = json_encode(['events' => $events], JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            // A payload that can't be encoded (e.g. invalid UTF-8 in product
            // data) must fail like any other send — callers expect a result,
            // not an exception out of the sync/CLI flow.
            $this->lastError = 'Failed to encode webhook payload: ' . $e->getMessage();
            $this->logger->error('Emporiqa webhook payload encoding failed', [
                'error' => $e->getMessage(),
            ]);
            return new DeliveryResult(DeliveryResult::INVALID, 0, null, $this->lastError);
        }
        $curl = $this->curlFactory->create();
        $curl->setTimeout(self::TIMEOUT);
        $this->addHeaders($curl, $payload, $secret);

        try {
            $curl->post($url, $payload);
            $statusCode = (int) $curl->getStatus();
        } catch (\Exception $e) {
            $this->lastError = $e->getMessage() ?: 'Webhook request failed.';
            $this->logger->error('Emporiqa webhook error', [
                'url' => $url,
                'error' => $e->getMessage(),
            ]);
            return new DeliveryResult(DeliveryResult::TRANSIENT, 0, null, $this->lastError);
        }

        if ($statusCode >= 200 && $statusCode < 300) {
            $this->lastError = null;
            $this->logger->info('Emporiqa webhook sent', [
                'url' => $url,
                'events_count' => count($events),
            ]);
            return new DeliveryResult(DeliveryResult::OK, $statusCode);
        }

        $body = (string) $curl->getBody();
        $this->lastError = $this->buildFriendlyError($statusCode, $body);
        $retryAfter = $this->parseRetryAfter($curl->getHeaders());
        $outcome = $this->classifyFailure($statusCode, $retryAfter);

        // Back-off answers are expected during a large import, so they don't
        // belong at error level; everything else is a real failure.
        $logContext = [
            'url' => $url,
            'status_code' => $statusCode,
            'response' => $body,
        ];
        if ($outcome === DeliveryResult::THROTTLED) {
            $this->logger->warning('Emporiqa webhook throttled', $logContext + ['retry_after' => $retryAfter]);
        } else {
            $this->logger->error('Emporiqa webhook failed', $logContext);
        }

        return new DeliveryResult(
            $outcome,
            $statusCode,
            $retryAfter,
            $this->lastError,
            $statusCode === 400 ? $this->parseInvalidEvents($body) : [],
        );
    }

    /**
     * Both signature schemes while platforms that only know the old header
     * may still receive this, plus the version header. Built per call, so
     * every send and every retry gets a fresh t.
     */
    private function addHeaders(Curl $curl, string $payload, string $secret): void
    {
        $curl->addHeader('Content-Type', 'application/json');
        $curl->addHeader('X-Webhook-Signature', hash_hmac('sha256', $payload, $secret));
        $curl->addHeader('X-Emporiqa-Webhook-Signature', Signature::buildHeader(
            Signature::deriveKey($secret, Signature::LABEL_INBOUND, $this->config->getStoreId()),
            $payload
        ));
        $curl->addHeader('X-Emporiqa-Plugin-Version', ModuleVersion::HEADER_VALUE);
    }

    /**
     * Seconds this server's clock is ahead of Emporiqa's (negative: behind),
     * from the response Date header; null without one.
     *
     * @param mixed $headers Response headers as returned by the Curl client
     */
    private function clockSkew(mixed $headers): ?int
    {
        foreach (is_array($headers) ? $headers : [] as $name => $value) {
            if (strtolower((string) $name) !== 'date') {
                continue;
            }
            $timestamp = strtotime(is_array($value) ? (string) reset($value) : (string) $value);
            return $timestamp !== false ? time() - $timestamp : null;
        }

        return null;
    }

    private function classifyFailure(int $statusCode, ?int $retryAfter): string
    {
        if ($statusCode === 429 || ($statusCode === 503 && $retryAfter !== null)) {
            return DeliveryResult::THROTTLED;
        }
        if ($statusCode === 413) {
            return DeliveryResult::TOO_LARGE;
        }
        if ($statusCode === 400) {
            return DeliveryResult::INVALID;
        }
        if ($statusCode === 0 || $statusCode === 408 || $statusCode >= 500) {
            return DeliveryResult::TRANSIENT;
        }

        return DeliveryResult::FATAL;
    }

    /**
     * @param mixed $headers Response headers as returned by the Curl client
     */
    private function parseRetryAfter(mixed $headers): ?int
    {
        if (!is_array($headers)) {
            return null;
        }

        foreach ($headers as $name => $value) {
            if (strtolower((string) $name) !== 'retry-after') {
                continue;
            }
            $value = trim(is_array($value) ? (string) reset($value) : (string) $value);
            if ($value === '') {
                return null;
            }
            if (ctype_digit($value)) {
                return (int) $value;
            }
            $timestamp = strtotime($value);
            return $timestamp !== false ? max(0, $timestamp - time()) : null;
        }

        return null;
    }

    /**
     * Pull the per-event validation failures out of a 400 response
     * (`{"error": "Validation failed", "details": [{"event_index": 3, "errors": [...]}]}`).
     *
     * @return array<int, string> Event index => short reason
     */
    private function parseInvalidEvents(string $body): array
    {
        $decoded = json_decode($body, true);
        if (!is_array($decoded) || !isset($decoded['details']) || !is_array($decoded['details'])) {
            return [];
        }

        $invalid = [];
        foreach ($decoded['details'] as $detail) {
            if (!is_array($detail) || !isset($detail['event_index']) || !is_numeric($detail['event_index'])) {
                continue;
            }
            $reason = isset($detail['errors']) ? json_encode($detail['errors']) : 'Validation failed';
            $invalid[(int) $detail['event_index']] = mb_substr((string) $reason, 0, 500);
        }

        return $invalid;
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
        $curl = $this->curlFactory->create();
        $curl->setTimeout(self::TIMEOUT);
        $this->addHeaders($curl, $payload, $secret);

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
                'clock_skew' => $this->clockSkew($curl->getHeaders()),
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

    /**
     * What Test Connection sends when the shop has no enabled, visible
     * product yet: a delete of an ID that never exists. A dry run only
     * validates it, so the signature, the Store ID and Emporiqa's answer are
     * still checked on an empty shop.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function connectionProbeEvents(): array
    {
        return [['type' => 'product.deleted', 'data' => ['identification_number' => 'product-0']]];
    }

    /**
     * Warned from 2 minutes, well inside the 5 minutes Emporiqa allows, so
     * the merchant hears of a drifting clock before syncs start failing.
     */
    public static function clockWarning(?int $skew): ?string
    {
        if ($skew === null || abs($skew) <= 120) {
            return null;
        }

        return (string) __(
            'Your server clock is off by %1 minutes; Emporiqa refuses signatures more than 5 minutes off. Ask your host to enable NTP.',
            max(1, (int) round(abs($skew) / 60))
        );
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

        $curl = $this->curlFactory->create();
        $curl->setTimeout(self::TIMEOUT);
        $this->addHeaders($curl, $payload, $this->config->getWebhookSecret());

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
