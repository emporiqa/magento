<?php

declare(strict_types=1);

namespace Emporiqa\ChatAssistant\Test\Unit\Model;

use Emporiqa\ChatAssistant\Model\CartManagement;
use Emporiqa\ChatAssistant\Model\StorefrontProducts;
use Emporiqa\ChatAssistant\Model\StorefrontUrl;
use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Catalog\Model\Product;
use Magento\Catalog\Model\Product\Attribute\Source\Status;
use Magento\Catalog\Model\Product\Visibility;
use Magento\ConfigurableProduct\Model\Product\Type\Configurable;
use Magento\Checkout\Model\Session as CheckoutSession;
use Magento\ConfigurableProduct\Model\ResourceModel\Product\Type\Configurable as ConfigurableTypeResource;
use Magento\Framework\App\Request\Http as HttpRequest;
use Magento\Framework\UrlInterface;
use Magento\Framework\DataObject;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Quote\Api\CartRepositoryInterface;
use Magento\Quote\Model\Quote;
use Magento\Quote\Model\Quote\Address;
use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * Locks in the CSRF guard on the cart mutation endpoints: they identify
 * the customer purely by session cookie on an anonymous webapi resource,
 * so they must reject requests a cross-origin page could produce.
 *
 * And that the chat adds only what a shopper of the quote's store view
 * could add from the storefront: a product on that store's website,
 * enabled, visible itself or through a visible configurable parent on that
 * website (never just the first parent id).
 */
class CartManagementTest extends TestCase
{
    private const WEBSITE = 1;
    private const OTHER_WEBSITE = 2;

    private CartManagement $cartManagement;
    private HttpRequest&MockObject $request;
    private Quote&MockObject $quote;
    /** @var array<int, Product&MockObject> */
    private array $catalog = [];
    /** @var array<int, int[]> child id => configurable parent ids */
    private array $parents = [];
    /** @var array<int, array{0: Product, 1: DataObject}> */
    private array $added = [];
    /** @var array<int, \Magento\Quote\Model\Quote\Item> */
    private array $items = [];
    private StorefrontUrl&MockObject $storefrontUrl;
    /** @var string[] */
    private array $quoteSteps = [];

    protected function setUp(): void
    {
        $this->request = $this->createMock(HttpRequest::class);

        $this->quote = $this->createMock(Quote::class);
        $this->quote->method('getStoreId')->willReturn(1);
        $this->quote->method('getAllVisibleItems')->willReturnCallback(fn () => $this->items);
        $this->quote->method('addProduct')->willReturnCallback(function ($product, $request) {
            $this->added[] = [$product, $request];
            return $this->createMock(\Magento\Quote\Model\Quote\Item::class);
        });
        $address = $this->getMockBuilder(Address::class)
            ->disableOriginalConstructor()
            ->addMethods(['setCollectShippingRates'])
            ->getMock();
        $address->method('setCollectShippingRates')->willReturnCallback(function ($value) use ($address) {
            $this->quoteSteps[] = 'rates:' . var_export($value, true);
            return $address;
        });
        $this->quote->method('getBillingAddress')->willReturnCallback(function () use ($address) {
            $this->quoteSteps[] = 'billing';
            return $address;
        });
        $this->quote->method('getShippingAddress')->willReturnCallback(function () use ($address) {
            $this->quoteSteps[] = 'shipping';
            return $address;
        });
        $this->quote->method('collectTotals')->willReturnCallback(function () {
            $this->quoteSteps[] = 'totals';
            return $this->quote;
        });
        $checkoutSession = $this->createMock(CheckoutSession::class);
        $checkoutSession->method('getQuote')->willReturn($this->quote);

        $store = $this->createMock(Store::class);
        $store->method('getId')->willReturn(1);
        $store->method('getWebsiteId')->willReturn(self::WEBSITE);
        $storeManager = $this->createMock(StoreManagerInterface::class);
        $storeManager->method('getStore')->willReturn($store);

        $products = $this->createMock(ProductRepositoryInterface::class);
        $products->method('getById')->willReturnCallback(function ($id) {
            if (!isset($this->catalog[(int) $id])) {
                throw new NoSuchEntityException();
            }
            return $this->catalog[(int) $id];
        });
        $configurableResource = $this->createMock(ConfigurableTypeResource::class);
        $configurableResource->method('getParentIdsByChild')
            ->willReturnCallback(fn ($id) => $this->parents[(int) $id] ?? []);

        $this->cartManagement = new CartManagement(
            $checkoutSession,
            $this->createMock(CartRepositoryInterface::class),
            $storeManager,
            $this->request,
            $this->createMock(UrlInterface::class),
            $this->createMock(LoggerInterface::class),
            $configurableResource,
            new StorefrontProducts($products, $storeManager),
            $this->storefrontUrl = $this->createMock(StorefrontUrl::class),
        );
    }

    private function product(
        int $id,
        int $websiteId = self::WEBSITE,
        int $visibility = Visibility::VISIBILITY_BOTH,
        bool $configurable = false
    ): Product&MockObject {
        $product = $this->createMock(Product::class);
        $product->method('getId')->willReturn($id);
        $product->method('getWebsiteIds')->willReturn([$websiteId]);
        $product->method('getStatus')->willReturn(Status::STATUS_ENABLED);
        $product->method('getVisibility')->willReturn($visibility);
        $product->method('getData')->willReturnCallback(fn ($key = '') => $key === 'color' ? '5' : null);
        if ($configurable) {
            $type = $this->createMock(Configurable::class);
            $type->method('getConfigurableAttributesAsArray')
                ->willReturn([['attribute_id' => 93, 'attribute_code' => 'color']]);
            $product->method('getTypeInstance')->willReturn($type);
        }
        return $this->catalog[$id] = $product;
    }

    private function add(string $variationId): array
    {
        $body = (string) json_encode(['items' => [['variation_id' => $variationId, 'quantity' => 1]]]);
        $this->request->method('getHeader')->willReturnCallback(
            fn (string $name) => match ($name) {
                'Content-Type' => 'application/json',
                'X-Emporiqa-Form-Key' => 'abc123',
                default => false,
            }
        );
        $this->request->method('getCookie')->willReturnCallback(
            fn ($name = null, $default = null) => $name === 'form_key' ? 'abc123' : $default
        );
        $this->request->method('getContent')->willReturn($body);

        return $this->cartManagement->addItems();
    }

    public function testAProductOfAnotherWebsiteIsRefused(): void
    {
        $this->product(10, self::OTHER_WEBSITE);

        $result = $this->add('variation-10');

        $this->assertFalse($result['success']);
        $this->assertSame('This product is not available in this store.', $result['error']);
        $this->assertSame([], $this->added);
    }

    public function testAHiddenStandaloneProductIsRefused(): void
    {
        $this->product(11, self::WEBSITE, Visibility::VISIBILITY_NOT_VISIBLE);

        $result = $this->add('variation-11');

        $this->assertFalse($result['success']);
        $this->assertSame('This product is not available in this store.', $result['error']);
        $this->assertSame([], $this->added);
    }

    public function testAHiddenChildWhoseOnlyParentIsOnAnotherWebsiteIsRefused(): void
    {
        $this->product(12, self::WEBSITE, Visibility::VISIBILITY_NOT_VISIBLE);
        $this->product(20, self::OTHER_WEBSITE, Visibility::VISIBILITY_BOTH, true);
        $this->parents[12] = [20];

        $result = $this->add('variation-12');

        $this->assertFalse($result['success']);
        $this->assertSame([], $this->added);
    }

    public function testAVisibleStandaloneProductIsAdded(): void
    {
        $product = $this->product(13);

        $result = $this->add('product-13');

        $this->assertTrue($result['success']);
        $this->assertSame($product, $this->added[0][0]);
    }

    /**
     * Totals are collected per address: without these steps a new guest cart reports a total of 0.
     */
    public function testTheQuoteHasItsAddressesBeforeTotalsAreCollected(): void
    {
        $this->product(13);

        $this->add('product-13');

        $this->assertSame(['billing', 'shipping', 'rates:true', 'totals'], $this->quoteSteps);
    }

    public function testAHiddenChildOfAVisibleConfigurableOnThisWebsiteIsAddedThroughIt(): void
    {
        $this->product(14, self::WEBSITE, Visibility::VISIBILITY_NOT_VISIBLE);
        $parent = $this->product(21, self::WEBSITE, Visibility::VISIBILITY_BOTH, true);
        $this->parents[14] = [21];

        $result = $this->add('variation-14');

        $this->assertTrue($result['success']);
        $this->assertSame($parent, $this->added[0][0]);
        $this->assertSame([93 => '5'], $this->added[0][1]->getData('super_attribute'));
    }

    public function testParentSelectionSkipsAParentOfAnotherWebsiteAndAHiddenOne(): void
    {
        $this->product(15, self::WEBSITE, Visibility::VISIBILITY_NOT_VISIBLE);
        $this->product(22, self::OTHER_WEBSITE, Visibility::VISIBILITY_BOTH, true);
        $this->product(23, self::WEBSITE, Visibility::VISIBILITY_NOT_VISIBLE, true);
        $visible = $this->product(24, self::WEBSITE, Visibility::VISIBILITY_BOTH, true);
        $this->parents[15] = [22, 23, 24];

        $result = $this->add('variation-15');

        $this->assertTrue($result['success']);
        $this->assertSame($visible, $this->added[0][0]);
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

    /**
     * The cart's product link is the storefront link the sync sends (no
     * admin URL, the Storefront base URL when one is set), not the product's
     * own getProductUrl(), which follows the area of the request.
     */
    public function testCartProductLinkIsTheStorefrontLink(): void
    {
        $product = $this->createMock(Product::class);
        $product->method('getProductUrl')->willReturn('https://m2.shop.test/admin_x/catalog/product/view/id/7/');
        $this->storefrontUrl->expects($this->once())->method('productUrl')->with($product)
            ->willReturn('https://www.shop.test/blue-chair');
        $item = $this->getMockBuilder(\Magento\Quote\Model\Quote\Item::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getProduct', 'getChildren', 'getPrice', 'getQty', 'getName'])
            ->addMethods(['getProductId'])
            ->getMock();
        $item->method('getProduct')->willReturn($product);
        $item->method('getProductId')->willReturn(7);
        $item->method('getQty')->willReturn(1);
        $item->method('getName')->willReturn('Emporiqa test chair');
        $this->items = [$item];

        $cart = $this->cartManagement->getCart()['cart'];

        $this->assertSame('https://www.shop.test/blue-chair', $cart['items'][0]['product_url']);
    }

    /**
     * @dataProvider imageCases
     */
    public function testCartItemImageFallsBackToTheImagesAQuoteLoads(array $data, ?string $expected): void
    {
        $product = $this->createMock(Product::class);
        $product->method('getData')->willReturnCallback(fn ($key = '') => $data[$key] ?? null);
        $item = $this->getMockBuilder(\Magento\Quote\Model\Quote\Item::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getProduct', 'getChildren', 'getPrice', 'getQty', 'getName'])
            ->addMethods(['getProductId'])
            ->getMock();
        $item->method('getProduct')->willReturn($product);
        $item->method('getProductId')->willReturn(7);
        $item->method('getQty')->willReturn(1);
        $this->items = [$item];

        $cart = $this->cartManagement->getCart()['cart'];

        $this->assertSame($expected, $cart['items'][0]['image_url']);
    }

    public static function imageCases(): array
    {
        return [
            'base image, freshly added item' => [
                ['image' => '/b/a/base.jpg', 'small_image' => '/s/m/small.jpg', 'thumbnail' => '/t/h/thumb.jpg'],
                'catalog/product/b/a/base.jpg',
            ],
            'reloaded quote: small image' => [
                ['small_image' => '/s/m/small.jpg', 'thumbnail' => '/t/h/thumb.jpg'],
                'catalog/product/s/m/small.jpg',
            ],
            'reloaded quote: only a thumbnail' => [
                ['small_image' => 'no_selection', 'thumbnail' => '/t/h/thumb.jpg'],
                'catalog/product/t/h/thumb.jpg',
            ],
            'no image at all' => [
                ['image' => 'no_selection', 'small_image' => '', 'thumbnail' => 'no_selection'],
                null,
            ],
        ];
    }
}
