<?php

declare(strict_types=1);

namespace Emporiqa\ChatAssistant\Test\Unit\Model;

use Emporiqa\ChatAssistant\Model\CartManagement;
use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Checkout\Model\Session as CheckoutSession;
use Magento\ConfigurableProduct\Model\ResourceModel\Product\Type\Configurable as ConfigurableTypeResource;
use Magento\Framework\App\Request\Http as HttpRequest;
use Magento\Framework\UrlInterface;
use Magento\Quote\Api\CartRepositoryInterface;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * Locks in the CSRF guard on the cart mutation endpoints: they identify
 * the customer purely by session cookie on an anonymous webapi resource,
 * so they must reject requests a cross-origin page could produce.
 */
class CartManagementTest extends TestCase
{
    private CartManagement $cartManagement;
    private HttpRequest&MockObject $request;

    protected function setUp(): void
    {
        $this->request = $this->createMock(HttpRequest::class);

        $this->cartManagement = new CartManagement(
            $this->createMock(CheckoutSession::class),
            $this->createMock(CartRepositoryInterface::class),
            $this->createMock(ProductRepositoryInterface::class),
            $this->createMock(StoreManagerInterface::class),
            $this->request,
            $this->createMock(UrlInterface::class),
            $this->createMock(LoggerInterface::class),
            $this->createMock(ConfigurableTypeResource::class),
        );
    }

    private function givenRequest(string $contentType, ?string $headerKey, ?string $cookieKey): void
    {
        $this->request->method('getHeader')->willReturnCallback(
            fn (string $name) => match ($name) {
                'Content-Type' => $contentType,
                'X-Emporiqa-Form-Key' => $headerKey ?? false,
                default => false,
            }
        );
        $this->request->method('getCookie')->willReturnCallback(
            fn ($name = null, $default = null) => $name === 'form_key' && $cookieKey !== null
                ? $cookieKey
                : $default
        );
        $this->request->method('getContent')->willReturn('{}');
    }

    public function testMutationRejectsNonJsonContentType(): void
    {
        // An HTML form can only send urlencoded/multipart — must be blocked.
        $this->givenRequest('application/x-www-form-urlencoded', 'abc123', 'abc123');

        $result = $this->cartManagement->addItems();

        $this->assertFalse($result['success']);
        $this->assertSame('Unsupported content type', $result['error']);
    }

    public function testMutationRejectsMissingFormKeyHeader(): void
    {
        $this->givenRequest('application/json', null, 'abc123');

        $result = $this->cartManagement->addItems();

        $this->assertFalse($result['success']);
        $this->assertSame('Invalid or missing CSRF token', $result['error']);
    }

    public function testMutationRejectsFormKeyHeaderNotMatchingCookie(): void
    {
        $this->givenRequest('application/json', 'attacker-guess', 'abc123');

        $result = $this->cartManagement->addItems();

        $this->assertFalse($result['success']);
        $this->assertSame('Invalid or missing CSRF token', $result['error']);
    }

    public function testMutationAcceptsMatchingFormKey(): void
    {
        $this->givenRequest('application/json', 'abc123', 'abc123');

        $result = $this->cartManagement->addItems();

        // Validation passed; the empty JSON body is the next check to fire.
        $this->assertFalse($result['success']);
        $this->assertSame('No items provided', $result['error']);
    }

    public function testClearCartIsGuardedToo(): void
    {
        // clearCart takes no body, which is exactly why it was reachable as
        // a CORS-simple form POST before the guard.
        $this->givenRequest('text/plain', null, null);

        $result = $this->cartManagement->clearCart();

        $this->assertFalse($result['success']);
        $this->assertSame('Unsupported content type', $result['error']);
    }
}
