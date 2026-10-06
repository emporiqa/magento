<?php

declare(strict_types=1);

namespace Emporiqa\ChatAssistant\Test\Unit\Model;

use Emporiqa\ChatAssistant\Model\StorefrontUrl;
use Magento\Backend\App\Area\FrontNameResolver;
use Magento\Catalog\Model\Product;
use Magento\Catalog\Model\Product\Url as ProductUrl;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class StorefrontUrlTest extends TestCase
{
    private ProductUrl&MockObject $productUrl;
    private LoggerInterface&MockObject $logger;
    private StorefrontUrl $storefrontUrl;
    /** @var array<int, string> Storefront base URL per store view id, as saved */
    private array $storefrontBases = [];
    /** @var array{0: string, 1: string} Magento's secure and unsecure link base */
    private array $linkBases = ['https://m2.shop.test/', 'http://m2.shop.test/'];

    protected function setUp(): void
    {
        $this->productUrl = $this->createMock(ProductUrl::class);
        $this->logger = $this->createMock(LoggerInterface::class);
        $frontName = $this->createMock(FrontNameResolver::class);
        $frontName->method('getFrontName')->willReturn('admin_3k05m86');
        $scopeConfig = $this->createMock(ScopeConfigInterface::class);
        $scopeConfig->method('getValue')->willReturnCallback(
            fn ($path, $scope = null, $storeId = null) => $path === StorefrontUrl::XML_PATH_STOREFRONT_BASE_URL
                ? ($this->storefrontBases[(int) $storeId] ?? null)
                : null
        );
        $store = $this->createMock(Store::class);
        $store->method('getBaseUrl')->willReturnCallback(
            fn ($type = 'link', $secure = null) => $secure === false ? $this->linkBases[1] : $this->linkBases[0]
        );
        $storeManager = $this->createMock(StoreManagerInterface::class);
        $storeManager->method('getStore')->willReturn($store);

        $this->storefrontUrl = new StorefrontUrl(
            $this->productUrl,
            $frontName,
            $this->logger,
            $scopeConfig,
            $storeManager,
        );
    }

    private function productIn(int $storeId, string $magentoUrl): Product
    {
        $product = $this->createMock(Product::class);
        $product->method('getData')->willReturnCallback(fn ($key = '') => $key === 'store_id' ? $storeId : null);
        $this->productUrl->method('getProductUrl')->with($product)->willReturn($magentoUrl);

        return $product;
    }

    /**
     * Without a Storefront base URL, the link is exactly what Magento built,
     * query and all: the default path is unchanged by 1.4.1.
     */
    public function testWithoutStorefrontBaseUrlTheLinkIsMagentos(): void
    {
        $this->storefrontBases = [2 => 'https://www.shop.test'];
        $url = 'https://m2.shop.test/blue-chair.html?___store=default';

        $this->assertSame($url, $this->storefrontUrl->productUrl($this->productIn(1, $url)));
        $this->assertNull($this->storefrontUrl->storefrontBaseUrl(1));
    }

    /**
     * @dataProvider rebasedLinks
     */
    public function testStorefrontBaseUrlReplacesMagentosLinkBaseAndKeepsThePath(
        string $base,
        string $magentoUrl,
        string $expected,
        array $linkBases = ['https://m2.shop.test/', 'http://m2.shop.test/']
    ): void {
        $this->storefrontBases = [3 => $base];
        $this->linkBases = $linkBases;

        $this->assertSame($expected, $this->storefrontUrl->productUrl($this->productIn(3, $magentoUrl)));
    }

    public static function rebasedLinks(): array
    {
        return [
            'bare url key, empty suffix' => [
                'https://www.shop.test', 'https://m2.shop.test/dentsply-axeos', 'https://www.shop.test/dentsply-axeos',
            ],
            'base with a trailing slash' => [
                'https://www.shop.test/', 'https://m2.shop.test/chair.html', 'https://www.shop.test/chair.html',
            ],
            'category path kept' => [
                'https://www.shop.test', 'https://m2.shop.test/imaging/dental-sensors', 'https://www.shop.test/imaging/dental-sensors',
            ],
            'base with a path' => [
                'https://www.shop.test/us', 'https://m2.shop.test/chair', 'https://www.shop.test/us/chair',
            ],
            'unsecure link base' => [
                'https://www.shop.test', 'http://m2.shop.test/chair', 'https://www.shop.test/chair',
            ],
            'store code in Magento\'s base is replaced' => [
                'https://www.shop.test/de', 'https://m2.shop.test/de_de/stuhl.html', 'https://www.shop.test/de/stuhl.html',
                ['https://m2.shop.test/de_de/', 'http://m2.shop.test/de_de/'],
            ],
            'index.php in Magento\'s base is replaced' => [
                'https://www.shop.test', 'https://m2.shop.test/index.php/chair', 'https://www.shop.test/chair',
                ['https://m2.shop.test/index.php/', 'http://m2.shop.test/index.php/'],
            ],
            'built on another host: the path is kept' => [
                'https://www.shop.test', 'https://other.shop.test/chair', 'https://www.shop.test/chair',
            ],
            'store switcher parameters dropped, others kept' => [
                'https://www.shop.test', 'https://m2.shop.test/chair?___store=de&___from_store=en&color=5', 'https://www.shop.test/chair?color=5',
            ],
            'only store switcher parameters: no "?"' => [
                'https://www.shop.test', 'https://m2.shop.test/chair?___store=de', 'https://www.shop.test/chair',
            ],
        ];
    }

    /**
     * Without a URL rewrite Magento links its own route, which no other
     * frontend serves: no link rather than a dead one.
     */
    public function testATechnicalProductRouteGetsNoLinkOnAnotherStorefront(): void
    {
        $this->storefrontBases = [3 => 'https://www.shop.test'];
        $this->logger->expects($this->once())->method('warning');

        $this->assertNull($this->storefrontUrl->productUrl(
            $this->productIn(3, 'https://m2.shop.test/catalog/product/view/id/703/s/chair/')
        ));
    }

    public function testAnAdminUrlIsStillDroppedWithAStorefrontBaseUrl(): void
    {
        $this->storefrontBases = [3 => 'https://www.shop.test'];

        $this->assertNull($this->storefrontUrl->productUrl(
            $this->productIn(3, 'https://m2.shop.test/admin_3k05m86/catalog/product/view/id/703/')
        ));
    }

    public function testPageUrl(): void
    {
        $this->storefrontBases = [3 => 'https://www.shop.test/'];

        $this->assertSame('https://m2.shop.test/about-us', $this->storefrontUrl->pageUrl(1, 'about-us'));
        $this->assertSame('https://www.shop.test/about-us', $this->storefrontUrl->pageUrl(3, '/about-us'));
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
