<?php

declare(strict_types=1);

namespace Emporiqa\ChatAssistant\Test\Unit\Model\Actions;

use Emporiqa\ChatAssistant\Model\Actions\ActionEndpoint;
use Emporiqa\ChatAssistant\Model\Actions\CustomerInfo;
use Emporiqa\ChatAssistant\Model\Actions\CustomerPrices;
use Emporiqa\ChatAssistant\Model\Actions\OrdersByEmail;
use Emporiqa\ChatAssistant\Model\Actions\OrderStatus;
use Emporiqa\ChatAssistant\Model\Actions\RequestGuard;
use Emporiqa\ChatAssistant\Model\Config;
use Emporiqa\ChatAssistant\Model\ConnectService;
use Emporiqa\ChatAssistant\Model\ModuleVersion;
use Emporiqa\ChatAssistant\Model\Signature;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * The ready-made rule endpoint: who may call it (our scheme-2 signature,
 * either secret during a change, within 5 minutes), what it answers
 * unsigned (401, 405, 503, the origin proof) and that every other answer
 * carries a response signature over request_id . "." . body.
 */
class ActionEndpointTest extends TestCase
{
    private const SECRET = 'test-secret';
    private const OLD_SECRET = 'old-secret';
    private const STORE = 'st_1';

    private ActionEndpoint $endpoint;
    private Config&MockObject $config;
    private ConnectService&MockObject $connect;
    private OrderStatus&MockObject $orderStatus;
    private CustomerPrices&MockObject $customerPrices;
    private CustomerInfo&MockObject $customerInfo;
    /** @var OrdersByEmail&MockObject */
    private OrdersByEmail&MockObject $ordersByEmail;
    private RequestGuard&MockObject $guard;

    protected function setUp(): void
    {
        $this->config = $this->createMock(Config::class);
        $this->config->method('getWebhookSecret')->willReturn(self::SECRET);
        $this->config->method('getStoreId')->willReturn(self::STORE);
        $this->connect = $this->createMock(ConnectService::class);
        $this->orderStatus = $this->createMock(OrderStatus::class);
        $this->customerPrices = $this->createMock(CustomerPrices::class);
        $this->customerPrices->method('customerId')->willReturnCallback(
            fn (array $payload) => (int) ($payload['customer']['id'] ?? 0)
        );
        $this->customerInfo = $this->createMock(CustomerInfo::class);
        $this->customerInfo->method('customerId')->willReturnCallback(
            fn (array $payload) => (int) ($payload['customer']['id'] ?? 0)
        );
        $this->ordersByEmail = $this->createMock(OrdersByEmail::class);
        $this->ordersByEmail->method('email')->willReturnCallback(
            fn (array $payload) => is_string($payload['email'] ?? null) ? trim($payload['email']) : ''
        );
        $this->guard = $this->createMock(RequestGuard::class);

        $this->endpoint = new ActionEndpoint(
            $this->config,
            $this->connect,
            $this->orderStatus,
            $this->customerPrices,
            $this->customerInfo,
            $this->ordersByEmail,
            $this->guard,
            $this->createMock(LoggerInterface::class),
        );
    }

    /**
     * @param string[] $secrets one v1 per secret, as Emporiqa signs during a secret change
     */
    private static function sign(string $body, array $secrets = [self::SECRET], ?int $t = null): string
    {
        $t ??= time();
        $header = 't=' . $t;
        foreach ($secrets as $secret) {
            $key = Signature::deriveKey($secret, Signature::LABEL_OUTBOUND, self::STORE);
            $header .= ',v1=' . hash_hmac('sha256', $t . '.' . $body, $key);
        }

        return $header;
    }

    private function call(string $key, array $payload, ?string $header = null): array
    {
        $body = (string) json_encode($payload);

        return $this->endpoint->handle($key, 'POST', $body, $header ?? self::sign($body));
    }

    private function assertSignedFor(string $requestId, array $answer): void
    {
        $header = $answer[2]['X-Emporiqa-Response-Signature'] ?? '';
        $key = Signature::deriveKey(self::SECRET, Signature::LABEL_RESPONSE, self::STORE);
        $parsed = Signature::parseHeader($header);
        $this->assertNotNull($parsed, 'response signature present');
        $this->assertSame(
            hash_hmac('sha256', $parsed[0] . '.' . $requestId . '.' . $answer[1], $key),
            $parsed[1][0]
        );
    }

    private static function orderPayload(string $requestId = 'r-1'): array
    {
        return [
            'rule' => 'order_status',
            'request_id' => $requestId,
            'fields' => ['order_number' => '1042', 'email' => 'a@b.c'],
        ];
    }

    public function testValidSignatureAnswersSignedEnvelope(): void
    {
        $this->orderStatus->method('handle')->willReturn(['status' => 'found', 'data' => ['status_code' => 'shipped']]);

        $answer = $this->call('order_status', self::orderPayload());

        $this->assertSame(200, $answer[0]);
        $this->assertSame('found', json_decode($answer[1], true)['status']);
        $this->assertSignedFor('r-1', $answer);
    }

    public function testInvalidSignatureIsUnsigned401(): void
    {
        $body = (string) json_encode(self::orderPayload());
        $answer = $this->endpoint->handle('order_status', 'POST', $body, self::sign($body, ['wrong-secret']));

        $this->assertSame(401, $answer[0]);
        $this->assertSame(['status' => 'error', 'message_code' => 'signature'], json_decode($answer[1], true));
        $this->assertSame([], $answer[2]);
    }

    public function testMissingSignatureIs401(): void
    {
        $answer = $this->endpoint->handle('order_status', 'POST', (string) json_encode(self::orderPayload()), '');

        $this->assertSame(401, $answer[0]);
    }

    public function testExpiredSignatureIs401Expired(): void
    {
        $body = (string) json_encode(self::orderPayload());
        $answer = $this->endpoint->handle('order_status', 'POST', $body, self::sign($body, [self::SECRET], time() - 301));

        $this->assertSame(401, $answer[0]);
        $this->assertSame('expired', json_decode($answer[1], true)['message_code']);
    }

    public function testBodyChangedAfterSigningIsRefused(): void
    {
        $body = (string) json_encode(self::orderPayload());
        $answer = $this->endpoint->handle('order_status', 'POST', $body . ' ', self::sign($body));

        $this->assertSame(401, $answer[0]);
    }

    public function testSecretChangeAcceptsEitherSecret(): void
    {
        $this->orderStatus->method('handle')->willReturn(['status' => 'not_found']);
        $body = (string) json_encode(self::orderPayload());

        $newFirst = $this->endpoint->handle('order_status', 'POST', $body, self::sign($body, [self::SECRET, self::OLD_SECRET]));
        $oldFirst = $this->endpoint->handle('order_status', 'POST', $body, self::sign($body, [self::OLD_SECRET, self::SECRET]));

        $this->assertSame(200, $newFirst[0]);
        $this->assertSame(200, $oldFirst[0]);
    }

    public function testGetIs405(): void
    {
        $this->assertSame(405, $this->endpoint->handle('order_status', 'GET', '', '')[0]);
    }

    public function testNotConnectedIs503Disabled(): void
    {
        $config = $this->createMock(Config::class);
        $endpoint = new ActionEndpoint(
            $config,
            $this->connect,
            $this->orderStatus,
            $this->customerPrices,
            $this->customerInfo,
            $this->ordersByEmail,
            $this->guard,
            $this->createMock(LoggerInterface::class),
        );

        $answer = $endpoint->handle('order_status', 'POST', '{}', '');

        $this->assertSame(503, $answer[0]);
        $this->assertSame(['status' => 'error', 'message_code' => 'disabled'], json_decode($answer[1], true));
    }

    public function testVerifyAnswersChallengeWithResponseKey(): void
    {
        $challenge = bin2hex(random_bytes(32));
        $answer = $this->call('verify', [
            'rule' => 'verify',
            'challenge' => $challenge,
            'request_id' => 'c-1',
            'test' => true,
        ]);

        $key = Signature::deriveKey(self::SECRET, Signature::LABEL_RESPONSE, self::STORE);
        $this->assertSame(200, $answer[0]);
        $this->assertSame(
            ['status' => 'found', 'data' => ['challenge_mac' => hash_hmac('sha256', $challenge, $key)]],
            json_decode($answer[1], true)
        );
        $this->assertSignedFor('c-1', $answer);
    }

    public function testVerifyRejectsMalformedChallenge(): void
    {
        $answer = $this->call('verify', ['rule' => 'verify', 'challenge' => 'ABC', 'request_id' => 'c-2']);

        $this->assertSame('rejected', json_decode($answer[1], true)['status']);
    }

    public function testOriginProofAnswersOnlyForAnExchangeInFlight(): void
    {
        $nonce = bin2hex(random_bytes(32));
        $this->connect->method('exchangingVerifier')->willReturnMap([['live-state', 'the-verifier'], ['other', null]]);

        $answer = $this->endpoint->handle('verify', 'POST', (string) json_encode(['state' => 'live-state', 'nonce' => $nonce]), '');
        $this->assertSame(200, $answer[0]);
        $this->assertSame(hash_hmac('sha256', $nonce, 'the-verifier'), json_decode($answer[1], true)['data']['nonce_mac']);

        $unknown = $this->endpoint->handle('verify', 'POST', (string) json_encode(['state' => 'other', 'nonce' => $nonce]), '');
        $this->assertSame(404, $unknown[0]);
    }

    public function testOriginProofRefusesANonceOfTheCallersChoosing(): void
    {
        $this->connect->expects($this->never())->method('exchangingVerifier');

        $answer = $this->endpoint->handle('verify', 'POST', (string) json_encode(['state' => 's', 'nonce' => 'hello']), '');

        $this->assertSame(404, $answer[0]);
    }

    public function testVerifyBodyIsNeverAnOrderLookup(): void
    {
        $this->orderStatus->expects($this->never())->method('handle');

        $answer = $this->call('verify', self::orderPayload());

        $this->assertSame(404, $answer[0]);
        $this->assertSignedFor('r-1', $answer);
    }

    public function testMissingRequestIdIs400(): void
    {
        $answer = $this->call('order_status', ['rule' => 'order_status', 'fields' => []]);

        $this->assertSame(400, $answer[0]);
    }

    public function testReplayGivesTheSameAnswerWithoutALookup(): void
    {
        $this->guard->method('remembered')->willReturn([200, '{"status":"found","data":{"status_code":"shipped"}}']);
        $this->guard->expects($this->never())->method('rateLimitHit');
        $this->orderStatus->expects($this->never())->method('handle');

        $answer = $this->call('order_status', self::orderPayload('r-9'));

        $this->assertSame(200, $answer[0]);
        $this->assertSame('{"status":"found","data":{"status_code":"shipped"}}', $answer[1]);
        $this->assertSignedFor('r-9', $answer);
    }

    public function testFirstAnswerIsRemembered(): void
    {
        $this->orderStatus->method('handle')->willReturn(['status' => 'not_found']);
        $this->guard->expects($this->once())->method('remember')->with('r-1', 200, '{"status":"not_found"}');

        $this->call('order_status', self::orderPayload());
    }

    public function testRateLimitIsSigned429WithScopeAndRetryAfter(): void
    {
        $this->guard->method('rateLimitHit')->willReturn(['scope' => 'value', 'retry_after' => 42]);
        $this->orderStatus->expects($this->never())->method('handle');

        $answer = $this->call('order_status', self::orderPayload());

        $this->assertSame(429, $answer[0]);
        $this->assertSame(
            ['status' => 'error', 'message_code' => 'rate_limited', 'data' => ['scope' => 'value']],
            json_decode($answer[1], true)
        );
        $this->assertSame('42', $answer[2]['Retry-After']);
        $this->assertSignedFor('r-1', $answer);
    }

    public function testAnErrorIsASigned500WithoutDetails(): void
    {
        $this->orderStatus->method('handle')->willThrowException(new \RuntimeException('SQLSTATE secret detail'));

        $answer = $this->call('order_status', self::orderPayload());

        $this->assertSame(500, $answer[0]);
        $this->assertSame(['status' => 'error', 'message_code' => 'internal'], json_decode($answer[1], true));
        $this->assertStringNotContainsString('SQLSTATE', $answer[1]);
        $this->assertSignedFor('r-1', $answer);
    }

    public function testAnUnsignedBodyIsNeverDecodedPastTheSignatureCheck(): void
    {
        // Nested past any sane depth: decoding it first would cost memory for nothing.
        $body = str_repeat('[', 5000) . str_repeat(']', 5000);

        $answer = $this->endpoint->handle('order_status', 'POST', $body, 't=1,v1=' . str_repeat('0', 64));

        $this->assertSame(401, $answer[0]);
    }

    public function testAnOversizedOriginProofIsNotAnswered(): void
    {
        $this->connect->expects($this->never())->method('exchangingVerifier');
        $body = (string) json_encode([
            'state' => 'live-state',
            'nonce' => bin2hex(random_bytes(32)),
            'pad' => str_repeat('x', 5000),
        ]);

        $answer = $this->endpoint->handle('verify', 'POST', $body, '');

        $this->assertSame(401, $answer[0]);
    }

    private static function pricesPayload(string $requestId = 'p-1'): array
    {
        return [
            'rule' => 'customer_prices',
            'request_id' => $requestId,
            'customer' => ['id' => '77'],
            'products' => ['product-1'],
        ];
    }

    public function testCustomerPricesAnswersSigned(): void
    {
        $found = ['status' => 'found', 'data' => ['currency' => 'EUR', 'products' => ['product-1' => ['current_price' => 9.5]]]];
        $this->customerPrices->expects($this->once())->method('handle')->willReturn($found);
        $this->orderStatus->expects($this->never())->method('handle');
        $this->guard->expects($this->once())->method('customerPricesLimitHit')->with(77);
        $this->guard->expects($this->never())->method('rateLimitHit');

        $answer = $this->call('customer_prices', self::pricesPayload());

        $this->assertSame(200, $answer[0]);
        $this->assertSame($found, json_decode($answer[1], true));
        $this->assertSignedFor('p-1', $answer);
    }

    public function testCustomerPricesUnsignedIs401(): void
    {
        $this->customerPrices->expects($this->never())->method('handle');
        $body = (string) json_encode(self::pricesPayload());

        $this->assertSame(401, $this->endpoint->handle('customer_prices', 'POST', $body, self::sign($body, ['wrong']))[0]);
    }

    public function testCustomerPricesRateLimitIsSigned429(): void
    {
        $this->guard->method('customerPricesLimitHit')->willReturn(['scope' => 'value', 'retry_after' => 30]);
        $this->customerPrices->expects($this->never())->method('handle');

        $answer = $this->call('customer_prices', self::pricesPayload());

        $this->assertSame(429, $answer[0]);
        $this->assertSame('30', $answer[2]['Retry-After']);
        $this->assertSignedFor('p-1', $answer);
    }

    public function testARuleSentToAnotherActionsAddressIs404(): void
    {
        $this->customerPrices->expects($this->never())->method('handle');
        $this->orderStatus->expects($this->never())->method('handle');

        $this->assertSame(404, $this->call('order_status', self::pricesPayload())[0]);
        $this->assertSame(404, $this->call('customer_prices', self::orderPayload())[0]);
    }

    private static function infoPayload(string $requestId = 'i-1'): array
    {
        return [
            'rule' => 'customer_info',
            'request_id' => $requestId,
            'customer' => ['id' => '77'],
        ];
    }

    public function testCustomerInfoAnswersSigned(): void
    {
        $found = ['status' => 'found', 'data' => ['customer' => ['name' => 'Jane Doe'], 'orders' => []]];
        $this->customerInfo->expects($this->once())->method('handle')->willReturn($found);
        $this->customerPrices->expects($this->never())->method('handle');
        $this->orderStatus->expects($this->never())->method('handle');
        $this->guard->expects($this->once())->method('customerInfoLimitHit')->with(77);
        $this->guard->expects($this->never())->method('customerPricesLimitHit');
        $this->guard->expects($this->never())->method('rateLimitHit');
        $this->guard->expects($this->once())->method('remember')->with('i-1', 200, (string) json_encode($found));

        $answer = $this->call('customer_info', self::infoPayload());

        $this->assertSame(200, $answer[0]);
        $this->assertSame($found, json_decode($answer[1], true));
        $this->assertSignedFor('i-1', $answer);
    }

    public function testCustomerInfoUnsignedOrWronglySignedIs401WithoutALookup(): void
    {
        $this->customerInfo->expects($this->never())->method('handle');
        $this->guard->expects($this->never())->method('customerInfoLimitHit');
        $body = (string) json_encode(self::infoPayload());

        $this->assertSame(401, $this->endpoint->handle('customer_info', 'POST', $body, self::sign($body, ['wrong']))[0]);
        $this->assertSame(401, $this->endpoint->handle('customer_info', 'POST', $body, '')[0]);
    }

    public function testCustomerInfoReplayGivesTheSameAnswerWithoutALookup(): void
    {
        $this->guard->method('remembered')->with('i-1')->willReturn([200, '{"status":"not_found"}']);
        $this->customerInfo->expects($this->never())->method('handle');
        $this->guard->expects($this->never())->method('customerInfoLimitHit');

        $answer = $this->call('customer_info', self::infoPayload());

        $this->assertSame([200, '{"status":"not_found"}'], [$answer[0], $answer[1]]);
        $this->assertSignedFor('i-1', $answer);
    }

    public function testCustomerInfoRateLimitIsSigned429(): void
    {
        $this->guard->method('customerInfoLimitHit')->willReturn(['scope' => 'store', 'retry_after' => 42]);
        $this->customerInfo->expects($this->never())->method('handle');

        $answer = $this->call('customer_info', self::infoPayload());

        $this->assertSame(429, $answer[0]);
        $this->assertSame('42', $answer[2]['Retry-After']);
        $this->assertSame(['scope' => 'store'], json_decode($answer[1], true)['data']);
        $this->assertSignedFor('i-1', $answer);
    }

    private static function ordersByEmailPayload(string $requestId = 'o-1'): array
    {
        return [
            'rule' => 'orders_by_email',
            'request_id' => $requestId,
            'email' => 'Jane@Example.com',
            'limit' => 10,
            'placed_after' => '2024-12-10',
        ];
    }

    public function testOrdersByEmailAnswersSignedAndCountsTheEmail(): void
    {
        $found = [
            'status' => 'found',
            'data' => ['orders' => [['order_number' => '000000042', 'status_code' => 'shipped']]],
        ];
        $this->ordersByEmail->expects($this->once())->method('handle')->willReturn($found);
        $this->orderStatus->expects($this->never())->method('handle');
        $this->customerInfo->expects($this->never())->method('handle');
        $this->guard->expects($this->once())->method('ordersByEmailLimitHit')->with('Jane@Example.com');
        $this->guard->expects($this->never())->method('rateLimitHit');
        $this->guard->expects($this->never())->method('customerInfoLimitHit');
        $this->guard->expects($this->once())->method('remember')->with('o-1', 200, (string) json_encode($found));

        $answer = $this->call('orders_by_email', self::ordersByEmailPayload());

        $this->assertSame(200, $answer[0]);
        $this->assertSame($found, json_decode($answer[1], true));
        $this->assertSignedFor('o-1', $answer);
    }

    public function testOrdersByEmailUnsignedOrWronglySignedIs401WithoutALookupOrACount(): void
    {
        $this->ordersByEmail->expects($this->never())->method('handle');
        $this->guard->expects($this->never())->method('ordersByEmailLimitHit');
        $this->guard->expects($this->never())->method('remembered');
        $body = (string) json_encode(self::ordersByEmailPayload());

        foreach ([self::sign($body, ['wrong']), '', self::sign($body, [self::SECRET], time() - 301)] as $header) {
            $answer = $this->endpoint->handle('orders_by_email', 'POST', $body, $header);
            $this->assertSame(401, $answer[0]);
            $this->assertArrayNotHasKey('X-Emporiqa-Response-Signature', $answer[2]);
        }
        // Signed for another body: the email cannot be swapped after signing.
        $other = (string) json_encode(['email' => 'other@example.com'] + self::ordersByEmailPayload());
        $this->assertSame(401, $this->endpoint->handle('orders_by_email', 'POST', $other, self::sign($body))[0]);
    }

    public function testOrdersByEmailReplayGivesTheSameAnswerWithoutALookupOrACount(): void
    {
        $this->guard->method('remembered')->with('o-1')->willReturn([200, '{"status":"not_found"}']);
        $this->ordersByEmail->expects($this->never())->method('handle');
        $this->guard->expects($this->never())->method('ordersByEmailLimitHit');

        $answer = $this->call('orders_by_email', self::ordersByEmailPayload());

        $this->assertSame([200, '{"status":"not_found"}'], [$answer[0], $answer[1]]);
        $this->assertSignedFor('o-1', $answer);
    }

    public function testOrdersByEmailRateLimitIsSigned429WithoutALookup(): void
    {
        $this->guard->method('ordersByEmailLimitHit')->willReturn(['scope' => 'value', 'retry_after' => 42]);
        $this->ordersByEmail->expects($this->never())->method('handle');

        $answer = $this->call('orders_by_email', self::ordersByEmailPayload());

        $this->assertSame(429, $answer[0]);
        $this->assertSame('42', $answer[2]['Retry-After']);
        $this->assertSame(['scope' => 'value'], json_decode($answer[1], true)['data']);
        $this->assertSignedFor('o-1', $answer);
    }

    public function testOrdersByEmailOnlyAnswersAtItsOwnAddress(): void
    {
        $this->ordersByEmail->expects($this->never())->method('handle');

        $this->assertSame(404, $this->call('order_status', self::ordersByEmailPayload())[0]);
        $this->assertSame(404, $this->call('customer_info', self::ordersByEmailPayload())[0]);
        $this->assertSame(404, $this->call('verify', self::ordersByEmailPayload())[0]);
        $this->assertSame(404, $this->call('orders_by_email', self::infoPayload())[0]);
        $this->assertSame(404, $this->call('orders_by_email', self::orderPayload())[0]);
    }

    public function testEverySignedAnswerNamesTheModuleVersion(): void
    {
        $this->ordersByEmail->method('handle')->willReturn(['status' => 'not_found']);
        $this->orderStatus->method('handle')->willThrowException(new \RuntimeException('boom'));
        $this->guard->method('customerInfoLimitHit')->willReturn(['scope' => 'store', 'retry_after' => 1]);
        $signed = [
            'verify' => $this->call(
                'verify',
                ['rule' => 'verify', 'challenge' => str_repeat('ab', 32), 'request_id' => 'c-1']
            ),
            'orders_by_email' => $this->call('orders_by_email', self::ordersByEmailPayload()),
            'internal error' => $this->call('order_status', self::orderPayload()),
            'rate limited' => $this->call('customer_info', self::infoPayload()),
            'wrong address' => $this->call('customer_prices', self::ordersByEmailPayload()),
            'no request_id' => $this->call('orders_by_email', ['rule' => 'orders_by_email']),
        ];

        foreach ($signed as $name => $answer) {
            $this->assertArrayHasKey('X-Emporiqa-Response-Signature', $answer[2], $name);
            $this->assertSame(ModuleVersion::HEADER_VALUE, $answer[2]['X-Emporiqa-Plugin-Version'] ?? null, $name);
        }
        $this->assertMatchesRegularExpression('#^magento/\d+\.\d+\.\d+$#', ModuleVersion::HEADER_VALUE);
    }

    public function testUnsignedAnswersDoNotNameTheModuleVersion(): void
    {
        $body = (string) json_encode(self::ordersByEmailPayload());

        $this->assertSame([], $this->endpoint->handle('orders_by_email', 'POST', $body, '')[2]);
        $this->assertSame([], $this->endpoint->handle('orders_by_email', 'GET', '', '')[2]);
        $this->assertSame([], $this->endpoint->handle(
            'verify',
            'POST',
            (string) json_encode(['state' => 's', 'nonce' => 'hello']),
            ''
        )[2]);
    }

    public function testCustomerInfoOnlyAnswersAtItsOwnAddress(): void
    {
        $this->customerInfo->expects($this->never())->method('handle');

        $this->assertSame(404, $this->call('customer_prices', self::infoPayload())[0]);
        $this->assertSame(404, $this->call('customer_info', self::pricesPayload())[0]);
        $this->assertSame(404, $this->call('order_status', self::infoPayload())[0]);
    }
}
