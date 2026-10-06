<?php

declare(strict_types=1);

namespace Emporiqa\ChatAssistant\Test\Unit\Model;

use Emporiqa\ChatAssistant\Model\Config;
use Emporiqa\ChatAssistant\Model\ModuleVersion;
use Emporiqa\ChatAssistant\Model\Signature;
use Emporiqa\ChatAssistant\Model\Sync\DeliveryResult;
use Emporiqa\ChatAssistant\Model\WebhookClient;
use Magento\Framework\HTTP\Client\Curl;
use Magento\Framework\HTTP\Client\CurlFactory;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class WebhookClientTest extends TestCase
{
    private WebhookClient $webhookClient;
    private Config&MockObject $config;
    private CurlFactory&MockObject $curlFactory;
    private Curl&MockObject $curl;
    private LoggerInterface&MockObject $logger;

    protected function setUp(): void
    {
        $this->config = $this->createMock(Config::class);
        $this->curlFactory = $this->createMock(CurlFactory::class);
        $this->curl = $this->createMock(Curl::class);
        $this->logger = $this->createMock(LoggerInterface::class);

        $this->config->method('getWebhookEndpoint')->willReturn('https://emporiqa.com/webhooks/sync/store-1/');
        $this->config->method('getWebhookSecret')->willReturn('test-secret');
        $this->config->method('getStoreId')->willReturn('store-1');

        $this->curlFactory->method('create')->willReturn($this->curl);

        $this->webhookClient = new WebhookClient(
            $this->config,
            $this->curlFactory,
            $this->logger,
        );
    }

    public function testSendBatchEventsSuccess(): void
    {
        $events = [
            ['type' => 'product.updated', 'data' => ['identification_number' => 'product-1']],
        ];

        $this->curl->expects($this->once())->method('post');
        $this->curl->method('getStatus')->willReturn(200);

        $this->assertTrue($this->webhookClient->sendBatchEvents($events));
    }

    public function testSendBatchEventsFailure(): void
    {
        $events = [
            ['type' => 'product.updated', 'data' => ['identification_number' => 'product-1']],
        ];

        $this->curl->expects($this->once())->method('post');
        $this->curl->method('getStatus')->willReturn(500);
        $this->curl->method('getBody')->willReturn('Internal Server Error');

        $this->logger->expects($this->once())->method('error');

        $this->assertFalse($this->webhookClient->sendBatchEvents($events));
    }

    public function testSendBatchEventsEmpty(): void
    {
        $this->curl->expects($this->never())->method('post');
        $this->assertTrue($this->webhookClient->sendBatchEvents([]));
    }

    public function testSendEventDelegatesToSendBatch(): void
    {
        $this->curl->expects($this->once())->method('post');
        $this->curl->method('getStatus')->willReturn(200);

        $result = $this->webhookClient->sendEvent('product.deleted', [
            'identification_number' => 'product-1',
        ]);

        $this->assertTrue($result);
    }

    public function testSendBatchEventsSignsPayload(): void
    {
        $events = [
            ['type' => 'product.updated', 'data' => ['test' => true]],
        ];

        $expectedPayload = json_encode(['events' => $events]);
        $expectedSignature = hash_hmac('sha256', $expectedPayload, 'test-secret');

        $this->expectBothSignatures($expectedPayload, $expectedSignature);

        $this->curl->method('getStatus')->willReturn(200);
        $this->webhookClient->sendBatchEvents($events);
    }

    /**
     * Both schemes and the version header on every send: the legacy
     * X-Webhook-Signature, and scheme 2 (HKDF key, label plugin-to-emporiqa,
     * over t . "." . body) for platforms that read it.
     */
    private function expectBothSignatures(string $payload, string $legacySignature): void
    {
        $headers = [];
        $this->curl->expects($this->exactly(4))->method('addHeader')
            ->willReturnCallback(function (string $name, string $value) use (&$headers) {
                $headers[$name] = $value;
            });
        $this->curl->method('post')->willReturnCallback(function () use (&$headers, $payload, $legacySignature) {
            $this->assertSame('application/json', $headers['Content-Type']);
            $this->assertSame($legacySignature, $headers['X-Webhook-Signature']);
            $this->assertSame('magento/' . ModuleVersion::VERSION, $headers['X-Emporiqa-Plugin-Version']);
            $this->assertSame('ok', Signature::verifyHeader(
                $headers['X-Emporiqa-Webhook-Signature'],
                $payload,
                'test-secret',
                'store-1',
                Signature::LABEL_INBOUND
            ));
        });
    }

    public function testDryRunReportsClockSkewFromDateHeader(): void
    {
        $this->curl->method('getStatus')->willReturn(200);
        $this->curl->method('getBody')->willReturn('{}');
        $this->curl->method('getHeaders')->willReturn(['Date' => gmdate('D, d M Y H:i:s', time() - 600) . ' GMT']);

        $result = $this->webhookClient->dryRun([['type' => 'product.created', 'data' => []]]);

        $this->assertEqualsWithDelta(600, $result['clock_skew'], 5);
        $this->assertNotNull(WebhookClient::clockWarning($result['clock_skew']));
        $this->assertNull(WebhookClient::clockWarning(90));
        $this->assertNull(WebhookClient::clockWarning(null));
    }

    public function testSendBatchEventsCreatesFreshCurlPerCall(): void
    {
        $this->curlFactory->expects($this->exactly(2))->method('create')->willReturn($this->curl);
        $this->curl->method('getStatus')->willReturn(200);

        $events = [['type' => 'product.updated', 'data' => ['identification_number' => 'product-1']]];
        $this->webhookClient->sendBatchEvents($events);
        $this->webhookClient->sendBatchEvents($events);
    }

    public function testStartSyncSession(): void
    {
        $this->curl->expects($this->once())->method('post')
            ->willReturnCallback(function (string $url, string $payload) {
                $decoded = json_decode($payload, true);
                $event = $decoded['events'][0];
                $this->assertEquals('sync.start', $event['type']);
                $this->assertEquals('products', $event['data']['entity']);
                $this->assertArrayHasKey('session_id', $event['data']);
                $this->assertCount(2, $event['data']);
            });
        $this->curl->method('getStatus')->willReturn(200);

        $sessionId = $this->webhookClient->startSyncSession('products');

        $this->assertNotNull($sessionId);
        $this->assertStringStartsWith('products-', $sessionId);
    }

    public function testStartSyncSessionFailure(): void
    {
        $this->curl->expects($this->once())->method('post');
        $this->curl->method('getStatus')->willReturn(500);
        $this->curl->method('getBody')->willReturn('error');

        $sessionId = $this->webhookClient->startSyncSession('products');

        $this->assertNull($sessionId);
    }

    public function testCompleteSyncSession(): void
    {
        $this->curl->expects($this->once())->method('post')
            ->willReturnCallback(function (string $url, string $payload) {
                $decoded = json_decode($payload, true);
                $event = $decoded['events'][0];
                $this->assertEquals('sync.complete', $event['type']);
                $this->assertEquals('products', $event['data']['entity']);
                $this->assertEquals('session-123', $event['data']['session_id']);
                $this->assertCount(2, $event['data']);
            });
        $this->curl->method('getStatus')->willReturn(200);

        $result = $this->webhookClient->completeSyncSession('session-123', 'products');

        $this->assertTrue($result);
    }

    public function testTestConnection(): void
    {
        $this->curl->expects($this->once())->method('post');
        $this->curl->method('getStatus')->willReturn(200);
        $this->curl->method('getBody')->willReturn('OK');

        $result = $this->webhookClient->testConnection();

        $this->assertTrue($result['success']);
        $this->assertEquals(200, $result['status_code']);
    }

    public function testDryRunAppendsDryRunParam(): void
    {
        $events = [['type' => 'product.created', 'data' => ['identification_number' => 'product-1']]];

        $this->curl->expects($this->once())->method('post')
            ->willReturnCallback(function (string $url) {
                $this->assertStringContainsString('?dry_run=true', $url);
            });
        $this->curl->method('getStatus')->willReturn(200);
        $this->curl->method('getBody')->willReturn('{"status":"dry_run"}');

        $result = $this->webhookClient->dryRun($events);

        $this->assertTrue($result['success']);
        $this->assertStringContainsString('dry_run=true', $result['url']);
    }

    public function testDryRunParsesSuccessResponse(): void
    {
        $events = [['type' => 'product.created', 'data' => ['identification_number' => 'product-1']]];
        $dryRunResponse = json_encode([
            'status' => 'dry_run',
            'signature' => 'valid',
            'events_validated' => 1,
            'events' => [
                [
                    'type' => 'product.created',
                    'valid' => true,
                    'identification_number' => 'product-1',
                    'sku' => 'SKU-1',
                    'languages_detected' => ['en-us'],
                    'channels_detected' => [''],
                    'fields' => ['names' => true, 'descriptions' => true],
                    'warnings' => [],
                ],
            ],
        ]);

        $this->curl->method('getStatus')->willReturn(200);
        $this->curl->method('getBody')->willReturn($dryRunResponse);

        $result = $this->webhookClient->dryRun($events);

        $this->assertTrue($result['success']);
        $this->assertEquals('dry_run', $result['dry_run']['status']);
        $this->assertEquals('valid', $result['dry_run']['signature']);
        $this->assertCount(1, $result['dry_run']['events']);
        $this->assertTrue($result['dry_run']['events'][0]['valid']);
    }

    public function testDryRunHandles401BadSignature(): void
    {
        $events = [['type' => 'product.created', 'data' => ['identification_number' => 'product-1']]];

        $this->curl->method('getStatus')->willReturn(401);
        $this->curl->method('getBody')->willReturn('{"error":"Invalid signature"}');

        $result = $this->webhookClient->dryRun($events);

        $this->assertFalse($result['success']);
        $this->assertEquals(401, $result['status_code']);
    }

    public function testDryRunHandles400BadPayload(): void
    {
        $events = [['type' => 'product.created', 'data' => ['identification_number' => 'product-1']]];

        $this->curl->method('getStatus')->willReturn(400);
        $this->curl->method('getBody')->willReturn('{"error":"Missing required field: sku"}');

        $result = $this->webhookClient->dryRun($events);

        $this->assertFalse($result['success']);
        $this->assertEquals(400, $result['status_code']);
    }

    public function testDryRunHandlesNetworkFailure(): void
    {
        $events = [['type' => 'product.created', 'data' => ['identification_number' => 'product-1']]];

        $this->curl->method('post')->willThrowException(new \Exception('Connection timed out'));

        $result = $this->webhookClient->dryRun($events);

        $this->assertFalse($result['success']);
        $this->assertEquals('Connection timed out', $result['error']);
    }

    public function testDryRunSignsPayload(): void
    {
        $events = [['type' => 'product.created', 'data' => ['test' => true]]];
        $expectedPayload = json_encode(['events' => $events]);
        $expectedSignature = hash_hmac('sha256', $expectedPayload, 'test-secret');

        $this->expectBothSignatures($expectedPayload, $expectedSignature);
        $this->curl->method('getStatus')->willReturn(200);
        $this->curl->method('getBody')->willReturn('{}');

        $this->webhookClient->dryRun($events);
    }

    public function testDryRunMissingConfig(): void
    {
        $config = $this->createMock(Config::class);
        $config->method('getWebhookEndpoint')->willReturn('');
        $config->method('getWebhookSecret')->willReturn('');

        $client = new WebhookClient($config, $this->curlFactory, $this->logger);
        $result = $client->dryRun([['type' => 'product.created', 'data' => []]]);

        $this->assertFalse($result['success']);
        $this->assertStringContainsString('not configured', $result['error']);
    }

    public function testGetLastErrorReturnsFriendlyMessageFromJsonBody(): void
    {
        $this->curl->method('getStatus')->willReturn(401);
        $this->curl->method('getBody')->willReturn('{"error":"Invalid signature","hint":"check your secret"}');

        $events = [['type' => 'product.updated', 'data' => ['identification_number' => 'product-1']]];
        $this->assertFalse($this->webhookClient->sendBatchEvents($events));

        $reason = $this->webhookClient->getLastError();
        $this->assertNotNull($reason);
        $this->assertStringContainsString('HTTP 401', $reason);
        $this->assertStringContainsString('Invalid signature', $reason);
        $this->assertStringContainsString('check your secret', $reason);
    }

    public function testGetLastErrorIsClearedOnSuccess(): void
    {
        // First call fails, populates lastError.
        $this->curl->method('getStatus')->willReturnOnConsecutiveCalls(500, 200);
        $this->curl->method('getBody')->willReturn('{"detail":"DB exploded"}');

        $events = [['type' => 'product.updated', 'data' => []]];
        $this->assertFalse($this->webhookClient->sendBatchEvents($events));
        $this->assertNotNull($this->webhookClient->getLastError());

        // Second call succeeds, lastError must reset to null.
        $this->assertTrue($this->webhookClient->sendBatchEvents($events));
        $this->assertNull($this->webhookClient->getLastError());
    }

    public function testGetLastErrorHandlesNonJsonResponseBody(): void
    {
        // Reverse proxy / WAF often returns plain HTML on 502s — make sure
        // we don't choke and still produce something the operator can read.
        $this->curl->method('getStatus')->willReturn(502);
        $this->curl->method('getBody')->willReturn('<html><body>Bad Gateway</body></html>');

        $events = [['type' => 'product.updated', 'data' => []]];
        $this->assertFalse($this->webhookClient->sendBatchEvents($events));

        $reason = $this->webhookClient->getLastError();
        $this->assertStringContainsString('HTTP 502', $reason);
        $this->assertStringContainsString('Bad Gateway', $reason);
    }

    public function testSendBatchEventsReturnsFalseOnUnencodablePayload(): void
    {
        // Invalid UTF-8 in product data must fail like any other send —
        // callers expect a bool, not a JsonException out of the sync flow.
        $this->curl->expects($this->never())->method('post');

        $events = [['type' => 'product.updated', 'data' => ['name' => "\xB1\x31"]]];
        $this->assertFalse($this->webhookClient->sendBatchEvents($events));
        $this->assertStringContainsString('encode', (string) $this->webhookClient->getLastError());
    }

    public function testDryRunReturnsErrorOnUnencodablePayload(): void
    {
        $this->curl->expects($this->never())->method('post');

        $events = [['type' => 'product.created', 'data' => ['name' => "\xB1\x31"]]];
        $result = $this->webhookClient->dryRun($events);

        $this->assertFalse($result['success']);
        $this->assertStringContainsString('encode', $result['error']);
    }

    public function testBuildFriendlyErrorExtractsErrorsArrayFirstItem(): void
    {
        $msg = $this->webhookClient->buildFriendlyError(400, '{"errors":["sku is required","price must be positive"]}');
        $this->assertStringContainsString('HTTP 400', $msg);
        $this->assertStringContainsString('sku is required', $msg);
    }

    public function testDeliverClassifies429AsThrottledWithRetryAfter(): void
    {
        $this->curl->method('getStatus')->willReturn(429);
        $this->curl->method('getBody')->willReturn('{"error": "Rate limit exceeded"}');
        $this->curl->method('getHeaders')->willReturn(['Retry-After' => '60']);

        // Back-off is expected during big imports: warning, not error.
        $this->logger->expects($this->never())->method('error');
        $this->logger->expects($this->once())->method('warning');

        $result = $this->webhookClient->deliver($this->oneEvent());

        $this->assertSame(DeliveryResult::THROTTLED, $result->getOutcome());
        $this->assertSame(60, $result->getRetryAfter());
    }

    public function testDeliverTreats503WithRetryAfterAsThrottled(): void
    {
        $this->curl->method('getStatus')->willReturn(503);
        $this->curl->method('getBody')->willReturn('{"error": "Cannot accept events right now, retry shortly"}');
        $this->curl->method('getHeaders')->willReturn(['retry-after' => '30']);

        $result = $this->webhookClient->deliver($this->oneEvent());

        $this->assertSame(DeliveryResult::THROTTLED, $result->getOutcome());
        $this->assertSame(30, $result->getRetryAfter());
    }

    public function testDeliverTreats503WithoutRetryAfterAsTransient(): void
    {
        $this->curl->method('getStatus')->willReturn(503);
        $this->curl->method('getBody')->willReturn('Service Unavailable');
        $this->curl->method('getHeaders')->willReturn([]);

        $this->assertSame(DeliveryResult::TRANSIENT, $this->webhookClient->deliver($this->oneEvent())->getOutcome());
    }

    public function testDeliverTreatsNetworkErrorsAsTransient(): void
    {
        $this->curl->method('post')->willThrowException(new \Exception('Connection timed out'));

        $result = $this->webhookClient->deliver($this->oneEvent());

        $this->assertSame(DeliveryResult::TRANSIENT, $result->getOutcome());
        $this->assertSame('Connection timed out', $result->getError());
    }

    public function testDeliverReportsWhichEventsFailedValidation(): void
    {
        $this->curl->method('getStatus')->willReturn(400);
        $this->curl->method('getBody')->willReturn(json_encode([
            'error' => 'Validation failed',
            'details' => [
                ['event_index' => 1, 'event_type' => 'product.updated', 'errors' => [['msg' => 'names is required']]],
            ],
        ]));

        $result = $this->webhookClient->deliver($this->oneEvent());

        $this->assertSame(DeliveryResult::INVALID, $result->getOutcome());
        $this->assertArrayHasKey(1, $result->getInvalidEvents());
        $this->assertStringContainsString('names is required', $result->getInvalidEvents()[1]);
    }

    /**
     * @dataProvider fatalStatusCodes
     */
    public function testDeliverTreatsAuthAndNotFoundAsFatal(int $statusCode): void
    {
        $this->curl->method('getStatus')->willReturn($statusCode);
        $this->curl->method('getBody')->willReturn('{"error": "nope"}');

        $this->assertSame(DeliveryResult::FATAL, $this->webhookClient->deliver($this->oneEvent())->getOutcome());
    }

    /**
     * @return array<string, array{int}>
     */
    public static function fatalStatusCodes(): array
    {
        return ['401' => [401], '403' => [403], '404' => [404], '409' => [409]];
    }

    public function testDeliverTreats413AsTooLarge(): void
    {
        $this->curl->method('getStatus')->willReturn(413);
        $this->curl->method('getBody')->willReturn('{"error": "Payload too large"}');

        $this->assertSame(DeliveryResult::TOO_LARGE, $this->webhookClient->deliver($this->oneEvent())->getOutcome());
    }

    public function testDeliverTreatsUnencodablePayloadAsInvalid(): void
    {
        $this->curl->expects($this->never())->method('post');

        $result = $this->webhookClient->deliver([['type' => 'product.created', 'data' => ['name' => "\xB1\x31"]]]);

        $this->assertSame(DeliveryResult::INVALID, $result->getOutcome());
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function oneEvent(): array
    {
        return [['type' => 'product.updated', 'data' => ['identification_number' => 'product-1']]];
    }
}
