<?php

declare(strict_types=1);

namespace Emporiqa\ChatAssistant\Test\Unit\Controller\Token;

use Emporiqa\ChatAssistant\Controller\Token\Index;
use Emporiqa\ChatAssistant\Model\Config;
use Emporiqa\ChatAssistant\Model\CustomerToken;
use Magento\Customer\Model\Session as CustomerSession;
use Magento\Framework\App\Request\Http as HttpRequest;
use Magento\Framework\Controller\Result\Raw;
use Magento\Framework\Controller\Result\RawFactory;
use PHPUnit\Framework\TestCase;

/**
 * The customer token is served only to a signed-in customer, only on POST,
 * and never cacheable.
 */
class IndexTest extends TestCase
{
    /** @var array<string, string> */
    private array $headers = [];
    private int $code = 0;
    private string $body = '';

    private function request(string $method, bool $loggedIn, string $secret = 'secret', string $storeId = 'st_1'): void
    {
        $request = $this->createMock(HttpRequest::class);
        $request->method('getMethod')->willReturn($method);
        $session = $this->getMockBuilder(CustomerSession::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['isLoggedIn', 'getCustomerId'])
            ->getMock();
        $session->method('isLoggedIn')->willReturn($loggedIn);
        $session->method('getCustomerId')->willReturn(77);
        $config = $this->createMock(Config::class);
        $config->method('getWebhookSecret')->willReturn($secret);
        $config->method('getStoreId')->willReturn($storeId);

        $raw = $this->createMock(Raw::class);
        $raw->method('setHttpResponseCode')->willReturnCallback(function ($code) use ($raw) {
            $this->code = $code;
            return $raw;
        });
        $raw->method('setHeader')->willReturnCallback(function ($name, $value) use ($raw) {
            $this->headers[$name] = $value;
            return $raw;
        });
        $raw->method('setContents')->willReturnCallback(function ($body) use ($raw) {
            $this->body = $body;
            return $raw;
        });
        $factory = $this->createMock(RawFactory::class);
        $factory->method('create')->willReturn($raw);

        (new Index($request, $factory, $session, new CustomerToken($config)))->execute();
    }

    public function testSignedInCustomerGetsAnAudBoundToken(): void
    {
        $this->request('POST', true);

        $this->assertSame(200, $this->code);
        $token = json_decode($this->body, true)['token'];
        $claims = json_decode((string) base64_decode(strtr(explode('.', $token)[0], '-_', '+/')), true);
        $this->assertSame(['uid' => '77', 'aud' => 'st_1'], ['uid' => $claims['uid'], 'aud' => $claims['aud']]);
        $this->assertSame('no-store, private', $this->headers['Cache-Control']);
    }

    public function testGuestGetsAnEmptyToken(): void
    {
        $this->request('POST', false);

        $this->assertSame(200, $this->code);
        $this->assertSame(['token' => ''], json_decode($this->body, true));
        $this->assertSame('no-store, private', $this->headers['Cache-Control']);
    }

    public function testAStoreThatIsNotConnectedAnswersAnEmptyToken(): void
    {
        foreach ([['', 'st_1'], ['secret', '']] as [$secret, $storeId]) {
            $this->request('POST', true, $secret, $storeId);

            $this->assertSame(200, $this->code);
            $this->assertSame(['token' => ''], json_decode($this->body, true));
        }
    }

    public function testGetNeverReturnsAToken(): void
    {
        $this->request('GET', true);

        $this->assertSame(405, $this->code);
        $this->assertSame(['token' => ''], json_decode($this->body, true));
    }
}
