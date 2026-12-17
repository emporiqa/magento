<?php

declare(strict_types=1);

namespace Emporiqa\ChatAssistant\Test\Unit\Model\Actions;

use Emporiqa\ChatAssistant\Model\Actions\ActionEndpoint;
use Emporiqa\ChatAssistant\Model\Actions\CustomerInfo;
use Emporiqa\ChatAssistant\Model\Actions\CustomerPrices;
use Emporiqa\ChatAssistant\Model\Actions\OrdersByEmail;
use Emporiqa\ChatAssistant\Model\Actions\OrderStatus;
use Emporiqa\ChatAssistant\Model\Actions\RequestGuard;
use Emporiqa\ChatAssistant\Model\Actions\RestRequestProcessor;
use Emporiqa\ChatAssistant\Model\Config;
use Emporiqa\ChatAssistant\Model\ConnectService;
use Emporiqa\ChatAssistant\Model\ModuleVersion;
use Emporiqa\ChatAssistant\Model\Signature;
use Magento\Framework\App\State;
use Magento\Framework\Webapi\ErrorProcessor;
use Magento\Framework\Webapi\Rest\Request;
use Magento\Framework\Webapi\Rest\Response;
use Magento\Framework\Webapi\Rest\Response\RendererFactory;
use Magento\Framework\Webapi\Rest\Response\RendererInterface;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * The REST routes must send exactly the bytes ActionEndpoint signed: the
 * platform verifies X-Emporiqa-Response-Signature over request_id . "." .
 * body, and Magento's own REST serializer would re-encode the body (escaped
 * slashes and unicode, a JSON string around it). A real ActionEndpoint and a
 * real REST Response are used; only the order lookup is stubbed.
 */
class RestRequestProcessorTest extends TestCase
{
    private const SECRET = 'test-secret';
    private const STORE = 'st_1';

    private OrderStatus $orderStatus;
    private CustomerInfo $customerInfo;
    /** @var OrdersByEmail */
    private OrdersByEmail $ordersByEmail;
    private Response $response;
    private RestRequestProcessor $processor;

    protected function setUp(): void
    {
        $config = $this->createMock(Config::class);
        $config->method('getWebhookSecret')->willReturn(self::SECRET);
        $config->method('getStoreId')->willReturn(self::STORE);
        $this->orderStatus = $this->createMock(OrderStatus::class);
        $this->customerInfo = $this->createMock(CustomerInfo::class);
        $this->ordersByEmail = $this->createMock(OrdersByEmail::class);
        $guard = $this->createMock(RequestGuard::class);
        $endpoint = new ActionEndpoint(
            $config,
            $this->createMock(ConnectService::class),
            $this->orderStatus,
            $this->createMock(CustomerPrices::class),
            $this->customerInfo,
            $this->ordersByEmail,
            $guard,
            $this->createMock(LoggerInterface::class),
        );

        $renderer = $this->createMock(RendererInterface::class);
        $renderer->method('render')->willReturnCallback(fn ($data) => json_encode($data));
        $renderers = $this->createMock(RendererFactory::class);
        $renderers->method('get')->willReturn($renderer);
        $this->response = new Response($renderers, $this->createMock(ErrorProcessor::class), $this->createMock(State::class));

        $this->processor = new RestRequestProcessor($endpoint, $this->response);
    }

    private function request(string $path, string $body, string $signature, string $method = 'POST'): Request
    {
        $request = $this->createMock(Request::class);
        $request->method('getPathInfo')->willReturn($path);
        $request->method('getMethod')->willReturn($method);
        $request->method('getContent')->willReturn($body);
        $request->method('getHeader')->willReturnCallback(
            fn ($name) => $name === 'X-Emporiqa-Action-Signature' ? $signature : false
        );

        return $request;
    }

    private function sign(string $body): string
    {
        return Signature::buildHeader(Signature::deriveKey(self::SECRET, Signature::LABEL_OUTBOUND, self::STORE), $body);
    }

    private function sent(): string
    {
        ob_start();
        $this->response->sendResponse();

        return (string) ob_get_clean();
    }

    public function testOrderStatusBodyAndSignatureLeaveByteForByte(): void
    {
        $this->orderStatus->method('handle')->willReturn([
            'status' => 'found',
            'data' => ['status_label' => 'Zugestellt – ü ✓', 'tracking' => [['url' => 'https://track.example/a/b?x=1&y=2']]],
        ]);
        $body = '{"rule":"order_status","request_id":"r-1","fields":{"order_number":"1042","email":"a@b.c"}}';

        $request = $this->request('/V1/emporiqa/action/orderstatus', $body, $this->sign($body));
        $this->assertTrue($this->processor->canProcess($request));
        $this->processor->process($request);
        $sent = $this->sent();

        $this->assertSame(
            '{"status":"found","data":{"status_label":"Zugestellt – ü ✓","tracking":[{"url":"https://track.example/a/b?x=1&y=2"}]}}',
            $sent
        );
        $this->assertSame(200, $this->response->getHttpResponseCode());
        $header = $this->response->getHeader('X-Emporiqa-Response-Signature');
        $this->assertNotFalse($header);
        $this->assertSame('ok', Signature::verifyHeader(
            $header->getFieldValue(),
            'r-1.' . $sent,
            self::SECRET,
            self::STORE,
            Signature::LABEL_RESPONSE
        ));
        $this->assertSame('application/json', $this->response->getHeader('Content-Type')->getFieldValue());
        $this->assertSame('no-store', $this->response->getHeader('Cache-Control')->getFieldValue());
    }

    public function testCustomerInfoBodyAndSignatureLeaveByteForByte(): void
    {
        $this->customerInfo->method('customerId')->willReturn(4);
        $this->customerInfo->method('handle')->willReturn([
            'status' => 'found',
            'data' => [
                'customer' => ['name' => 'Zoë Müller', 'email' => 'zoe@example.com'],
                'orders' => [['order_number' => '000000042', 'placed_at' => '2026-10-01T08:30:00+00:00', 'total' => 59.9]],
            ],
        ]);
        $body = '{"rule":"customer_info","request_id":"i-9","customer":{"id":"4"}}';

        $request = $this->request('/V1/emporiqa/action/customerinfo', $body, $this->sign($body));
        $this->assertTrue($this->processor->canProcess($request));
        $this->processor->process($request);
        $sent = $this->sent();

        $this->assertSame(
            '{"status":"found","data":{"customer":{"name":"Zoë Müller","email":"zoe@example.com"},'
            . '"orders":[{"order_number":"000000042","placed_at":"2026-10-01T08:30:00+00:00","total":59.9}]}}',
            $sent
        );
        $this->assertSame(200, $this->response->getHttpResponseCode());
        $this->assertSame('ok', Signature::verifyHeader(
            $this->response->getHeader('X-Emporiqa-Response-Signature')->getFieldValue(),
            'i-9.' . $sent,
            self::SECRET,
            self::STORE,
            Signature::LABEL_RESPONSE
        ));
    }

    public function testOrdersByEmailBodyAndSignatureLeaveByteForByte(): void
    {
        $this->ordersByEmail->method('handle')->willReturn([
            'status' => 'found',
            'data' => ['orders' => [[
                'order_number' => '000000042',
                'placed_at' => '2026-10-01T08:30:00+00:00',
                'status_code' => 'shipped',
                'status_label' => 'Versandt – ✓',
                'total' => 59.9,
                'currency' => 'EUR',
            ]]],
        ]);
        $body = '{"rule":"orders_by_email","request_id":"o-9","email":"zoe@example.com","limit":10,'
            . '"placed_after":"2024-12-10"}';

        $request = $this->request('/V1/emporiqa/action/ordersbyemail', $body, $this->sign($body));
        $this->assertTrue($this->processor->canProcess($request));
        $this->processor->process($request);
        $sent = $this->sent();

        $this->assertSame(
            '{"status":"found","data":{"orders":[{"order_number":"000000042","placed_at":"2026-10-01T08:30:00+00:00",'
            . '"status_code":"shipped","status_label":"Versandt – ✓","total":59.9,"currency":"EUR"}]}}',
            $sent
        );
        $this->assertSame(200, $this->response->getHttpResponseCode());
        $this->assertSame('ok', Signature::verifyHeader(
            $this->response->getHeader('X-Emporiqa-Response-Signature')->getFieldValue(),
            'o-9.' . $sent,
            self::SECRET,
            self::STORE,
            Signature::LABEL_RESPONSE
        ));
        $this->assertSame(
            ModuleVersion::HEADER_VALUE,
            $this->response->getHeader('X-Emporiqa-Plugin-Version')->getFieldValue()
        );
    }

    public function testVerifyChallengeIsAnsweredAndSigned(): void
    {
        $challenge = str_repeat('ab', 32);
        $body = '{"rule":"verify","challenge":"' . $challenge . '","request_id":"r-2","test":true}';

        $this->processor->process($this->request('/V1/emporiqa/action/verify', $body, $this->sign($body)));
        $sent = $this->sent();

        $mac = hash_hmac('sha256', $challenge, Signature::deriveKey(self::SECRET, Signature::LABEL_RESPONSE, self::STORE));
        $this->assertSame('{"status":"found","data":{"challenge_mac":"' . $mac . '"}}', $sent);
        $this->assertSame('ok', Signature::verifyHeader(
            $this->response->getHeader('X-Emporiqa-Response-Signature')->getFieldValue(),
            'r-2.' . $sent,
            self::SECRET,
            self::STORE,
            Signature::LABEL_RESPONSE
        ));
        // Emporiqa's "Check again" reads the module version from this signed verify.
        $this->assertSame(
            ModuleVersion::HEADER_VALUE,
            $this->response->getHeader('X-Emporiqa-Plugin-Version')->getFieldValue()
        );
    }

    public function testAWrongSignatureIsRefusedBeforeAnyLookup(): void
    {
        $this->orderStatus->expects($this->never())->method('handle');
        $body = '{"rule":"order_status","request_id":"r-3","fields":{"order_number":"1042"}}';

        $this->processor->process($this->request('/V1/emporiqa/action/orderstatus', $body, $this->sign($body . ' ')));

        $this->assertSame(401, $this->response->getHttpResponseCode());
        $this->assertSame('{"status":"error","message_code":"signature"}', $this->sent());
        $this->assertFalse($this->response->getHeader('X-Emporiqa-Response-Signature'));
        $this->assertFalse($this->response->getHeader('X-Emporiqa-Plugin-Version'));
    }

    public function testGetAnswers405LikeTheStorefrontController(): void
    {
        $this->processor->process($this->request('/V1/emporiqa/action/verify', '', '', 'GET'));

        $this->assertSame(405, $this->response->getHttpResponseCode());
        $this->assertSame('{"status":"error","message_code":"invalid_field"}', $this->sent());
    }

    /**
     * @dataProvider paths
     */
    public function testCanProcessOnlyTheActionRoutes(string $path, bool $expected): void
    {
        $this->assertSame($expected, $this->processor->canProcess($this->request($path, '', '')));
    }

    public static function paths(): array
    {
        return [
            'verify' => ['/V1/emporiqa/action/verify', true],
            'order status' => ['/V1/emporiqa/action/orderstatus', true],
            'customer prices' => ['/V1/emporiqa/action/customerprices', true],
            'customer info' => ['/V1/emporiqa/action/customerinfo', true],
            'orders by email' => ['/V1/emporiqa/action/ordersbyemail', true],
            'trailing slash' => ['/V1/emporiqa/action/orderstatus/', true],
            'cart' => ['/V1/emporiqa/cart', false],
            'unknown action' => ['/V1/emporiqa/action/other', false],
            'prefix only' => ['/V1/emporiqa/action/', false],
            'core route' => ['/V1/products', false],
        ];
    }
}
