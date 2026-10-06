<?php

declare(strict_types=1);

namespace Emporiqa\ChatAssistant\Test\Unit\Model;

use Emporiqa\ChatAssistant\Model\StorefrontUrl;
use Magento\Backend\App\Area\FrontNameResolver;
use Magento\Catalog\Model\Product;
use Magento\Catalog\Model\Product\Url as ProductUrl;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class StorefrontUrlTest extends TestCase
{
    private ProductUrl&MockObject $productUrl;
    private LoggerInterface&MockObject $logger;
    private StorefrontUrl $storefrontUrl;

    protected function setUp(): void
    {
        $this->productUrl = $this->createMock(ProductUrl::class);
        $this->logger = $this->createMock(LoggerInterface::class);
        $frontName = $this->createMock(FrontNameResolver::class);
        $frontName->method('getFrontName')->willReturn('admin_3k05m86');

        $this->storefrontUrl = new StorefrontUrl($this->productUrl, $frontName, $this->logger);
    }

    /**
     * The link is the injected (frontend) URL model's answer for the product,
     * not the product's own getProductUrl(), which follows the caller's area.
     */
    public function testProductUrlUsesInjectedUrlModel(): void
    {
        $product = $this->createMock(Product::class);
        $product->expects($this->never())->method('getProductUrl');
        $this->productUrl->method('getProductUrl')->with($product)
            ->willReturn('https://shop.test/de/thing.html');

        $this->assertSame('https://shop.test/de/thing.html', $this->storefrontUrl->productUrl($product));
    }

    public function testUrlModelFailureGivesNoLink(): void
    {
        $product = $this->createMock(Product::class);
        $this->productUrl->method('getProductUrl')->willThrowException(new \RuntimeException('boom'));
        $this->logger->expects($this->once())->method('error');

        $this->assertNull($this->storefrontUrl->productUrl($product));
    }

    /**
     * @dataProvider adminUrls
     */
    public function testAdminUrlsAreDroppedAndLogged(string $url): void
    {
        $this->logger->expects($this->once())->method('error')
            ->with($this->stringContains('dropped an admin URL'), $this->callback(
                // The log must not carry the secret key.
                fn (array $context) => !str_contains(json_encode($context), str_repeat('ab', 32))
            ));

        $this->assertNull($this->storefrontUrl->guard($url));
    }

    public static function adminUrls(): array
    {
        $key = str_repeat('ab', 32);
        return [
            'admin path with key' => ["https://shop.test/admin_3k05m86/catalog/product/view/id/703/key/$key/"],
            'admin path, other case' => ['https://shop.test/ADMIN_3K05M86/catalog/product/view/id/703/'],
            'admin path under a subdirectory' => ['https://shop.test/shop/admin_3k05m86/catalog/'],
            'secret key without the admin path' => ["https://admin.shop.test/catalog/product/view/key/$key"],
        ];
    }

    /**
     * @dataProvider storefrontUrls
     */
    public function testStorefrontUrlsPass(string $url): void
    {
        $this->logger->expects($this->never())->method('error');

        $this->assertSame($url, $this->storefrontUrl->guard($url));
    }

    public static function storefrontUrls(): array
    {
        return [
            'rewrite' => ['https://shop.test/razer-blackwidow-v4-pro-304.html'],
            'no rewrite' => ['https://shop.test/catalog/product/view/id/703/s/razer-blackwidow-v4-pro-304/'],
            'store code' => ['https://shop.test/eu_de/keyboards/key/caps.html'],
            'word containing the admin path' => ['https://shop.test/admin_3k05m86-chair.html'],
            'media' => ['https://shop.test/media/catalog/product/p/r/product_304.jpg'],
        ];
    }

    public function testEmptyUrlGivesNoLink(): void
    {
        $this->assertNull($this->storefrontUrl->guard(''));
    }
}
