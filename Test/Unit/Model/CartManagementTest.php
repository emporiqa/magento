<?php

declare(strict_types=1);

namespace Emporiqa\ChatAssistant\Test\Unit\Model;

use Emporiqa\ChatAssistant\Model\CartManagement;
use Emporiqa\ChatAssistant\Model\FixedProductTax;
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
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Framework\Phrase;
use Magento\Quote\Api\CartRepositoryInterface;
use Magento\Framework\Webapi\Rest\Response;
use Magento\Quote\Model\Quote;
use Magento\Quote\Model\Quote\Address;
use Magento\Quote\Model\Quote\Item as QuoteItem;
use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;
use Magento\Tax\Model\Config as TaxConfig;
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
 *
 * And that an update or removal changes the line the shopper means, or none,
 * that an amount Magento refuses is not saved, and that the chat shows the
 * prices of the cart page.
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
    private TaxConfig&MockObject $taxConfig;
    private FixedProductTax&MockObject $fixedProductTax;
    private Response&MockObject $response;
    private LoggerInterface&MockObject $logger;
    /** @var int[] */
    private array $removed = [];
    /** @var array<int, float> line id => new quantity */
    private array $changed = [];
    /** @var string[] */
    private array $quoteSteps = [];
    /** @var array<int, string> line id => Magento's error on the line */
    private array $lineErrors = [];
    /** @var array<int, string> line id => Magento's message on the line, an error or a notice */
    private array $lineMessages = [];
    private ?string $refusal = null;
    private float $stock = 100.0;
    private bool $backorders = false;
    private CartRepositoryInterface&MockObject $cartRepository;

    protected function setUp(): void
    {
        $this->request = $this->createMock(HttpRequest::class);

        $this->quote = $this->createMock(Quote::class);
        $this->quote->method('getStoreId')->willReturn(1);
        $this->quote->method('getAllVisibleItems')->willReturnCallback(fn () => $this->items);
        $this->quote->method('addProduct')->willReturnCallback(function ($product, $request) {
            if ($this->refusal !== null) {
                throw new LocalizedException(new Phrase($this->refusal));
            }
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
        $this->quote->method('removeItem')->willReturnCallback(function ($itemId) {
            $this->removed[] = $itemId;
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
            $this->cartRepository = $this->createMock(CartRepositoryInterface::class),
            $storeManager,
            $this->request,
            $this->createMock(UrlInterface::class),
            $this->logger = $this->createMock(LoggerInterface::class),
            $configurableResource,
            new StorefrontProducts($products, $storeManager),
            $this->storefrontUrl = $this->createMock(StorefrontUrl::class),
            $this->taxConfig = $this->createMock(TaxConfig::class),
            $this->fixedProductTax = $this->createMock(FixedProductTax::class),
            $this->response = $this->createMock(Response::class),
        );
    }

    /** Every item loads products: one visitor must not make the shop load thousands. */
    public function testMoreThanFiftyItemsInOneRequestAreRefusedBeforeAnyIsLoaded(): void
    {
        $this->product(13);
        $this->givenBody(['items' => array_fill(0, 51, ['variation_id' => 'product-13', 'quantity' => 1])]);

        $this->assertSame(
            ['success' => false, 'error' => 'Too many items in one request'],
            $this->cartManagement->addItems()
        );
        $this->assertSame([], $this->added);
    }

    public function testFiftyItemsInOneRequestAreAdded(): void
    {
        $this->product(13);
        $this->givenBody(['items' => array_fill(0, 50, ['variation_id' => 'product-13', 'quantity' => 1])]);

        $this->assertTrue($this->cartManagement->addItems()['success']);
        $this->assertCount(50, $this->added);
    }

    /** A shared cache must never keep one shopper's cart. */
    public function testTheCartAndItsCheckoutLinkAreNeverCached(): void
    {
        $this->response->expects($this->exactly(2))
            ->method('setHeader')
            ->with('Cache-Control', 'no-store, private', true);

        $this->cartManagement->getCart();
        $this->cartManagement->getCheckoutUrl();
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
        $this->givenBody(['items' => [['variation_id' => $variationId, 'quantity' => 1]]]);

        return $this->cartManagement->addItems();
    }

    private function givenBody(array $body): void
    {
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
        $this->request->method('getContent')->willReturn((string) json_encode($body));
    }

    /**
     * A cart line. Its children are the chosen variation of a configurable
     * product or the parts of a bundle.
     *
     * @param int[] $childIds
     */
    private function line(int $lineId, int $productId, string $type = 'simple', array $childIds = []): QuoteItem&MockObject
    {
        $line = $this->getMockBuilder(QuoteItem::class)
            ->disableOriginalConstructor()
            ->onlyMethods([
                'getProduct', 'getProductType', 'getChildren', 'getCalculationPrice', 'getQty', 'setQty', 'getName',
                'getId', 'clearMessage', 'setHasError', 'getMessage',
            ])
            ->addMethods(['getProductId', 'getPriceInclTax', 'getHasError'])
            ->getMock();
        $line->method('getId')->willReturn($lineId);
        $line->method('getProductId')->willReturn($productId);
        $line->method('getProductType')->willReturn($type);
        $line->method('getChildren')->willReturn(array_map(fn (int $id) => $this->line(0, $id), $childIds));
        $line->method('getQty')->willReturnCallback(fn () => $this->changed[$lineId] ?? 1);
        // As Magento's stock check: too much marks the line, a backorder only leaves a notice.
        $line->method('setQty')->willReturnCallback(function ($qty) use ($line, $lineId) {
            $this->changed[$lineId] = $qty;
            if ($qty > $this->stock && $this->backorders) {
                $this->lineMessages[$lineId] = 'We will back order the rest.';
            } elseif ($qty > $this->stock) {
                $this->lineErrors[$lineId] = $this->lineMessages[$lineId] = 'The requested qty is not available';
            }
            return $line;
        });
        $line->method('setHasError')->willReturnCallback(function () use ($line, $lineId) {
            unset($this->lineErrors[$lineId]);
            return $line;
        });
        $line->method('clearMessage')->willReturnCallback(function () use ($line, $lineId) {
            unset($this->lineMessages[$lineId]);
            return $line;
        });
        $line->method('getHasError')->willReturnCallback(fn () => isset($this->lineErrors[$lineId]));
        $line->method('getMessage')->willReturnCallback(fn () => $this->lineMessages[$lineId] ?? '');
        return $line;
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
            ->onlyMethods(['getProduct', 'getProductType', 'getCalculationPrice', 'getQty', 'getName'])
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
            ->onlyMethods(['getProduct', 'getProductType', 'getCalculationPrice', 'getQty', 'getName'])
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

    /**
     * Lines: [line id, product id, type, child product ids]. Expected: the
     * line the request changes, or null when it must change nothing.
     *
     * @dataProvider lineCases
     */
    public function testUpdateAndRemoveChangeTheLineMeantOrNone(array $lines, array $request, ?int $expected): void
    {
        $this->items = array_map(fn (array $line) => $this->line(...$line), $lines);
        $this->givenBody($request + ['quantity' => 3]);

        $updated = $this->cartManagement->updateItem();
        $removed = $this->cartManagement->removeItem();

        if ($expected === null) {
            $refused = ['success' => false, 'error' => 'Item not found in cart'];
            $this->assertSame([$refused, $refused], [$updated, $removed]);
            $this->assertSame([[], []], [$this->changed, $this->removed]);
            return;
        }
        $this->assertSame([true, true], [$updated['success'], $removed['success']]);
        $this->assertSame([[$expected => 3.0], [$expected]], [$this->changed, $this->removed]);
    }

    public static function lineCases(): array
    {
        $bundle = [1, 50, 'bundle', [10, 11]];
        $part = [2, 10];
        $blue = [1, 20, 'configurable', [21]];
        $black = [2, 20, 'configurable', [22]];
        $blueAlone = [3, 21];

        return [
            'a bundle and its part: the part' =>
                [[$bundle, $part], ['product_id' => 'product-10', 'variation_id' => 'variation-10'], 2],
            'a bundle and its part: the bundle' =>
                [[$bundle, $part], ['product_id' => 'product-50', 'variation_id' => 'variation-50'], 1],
            'only the bundle: its part is not in the cart' =>
                [[$bundle], ['product_id' => 'product-10', 'variation_id' => 'variation-10'], null],
            'two bundles of one product with different options' =>
                [[$bundle, [2, 50, 'bundle', [12]]], ['product_id' => 'product-50', 'variation_id' => 'variation-50'], null],
            'two bundles that share their first part' =>
                [[$bundle, [2, 51, 'bundle', [10]]], ['product_id' => 'product-51', 'variation_id' => 'variation-51'], 2],
            'a variation, and the same one added alone: the configurable' =>
                [[$blue, $blueAlone], ['product_id' => 'product-20', 'variation_id' => 'variation-21'], 1],
            'a variation, and the same one added alone: the single one' =>
                [[$blue, $blueAlone], ['product_id' => 'product-21', 'variation_id' => 'variation-21'], 3],
            'a variation, and the same one added alone: no product named' =>
                [[$blue, $blueAlone], ['variation_id' => 'variation-21'], null],
            'two variations of one product: the second' =>
                [[$blue, $black], ['product_id' => 'product-20', 'variation_id' => 'variation-22'], 2],
            'two variations of one product: only the product named' =>
                [[$blue, $black], ['product_id' => 'product-20', 'variation_id' => 'product-20'], null],
            'one variation, only the product named' =>
                [[$blue, $part], ['product_id' => 'product-20', 'variation_id' => 'product-20'], 1],
            'a variation, no product named' =>
                [[$blue, $black], ['variation_id' => '22'], 2],
            'products of a grouped product' =>
                [[[1, 10, 'grouped'], [2, 11, 'grouped']], ['product_id' => 'product-11', 'variation_id' => 'variation-11'], 2],
            'one product with two sets of custom options' =>
                [[[1, 10], [2, 10]], ['product_id' => 'product-10', 'variation_id' => 'variation-10'], null],
            'not in the cart' =>
                [[$part], ['product_id' => 'product-99', 'variation_id' => 'variation-99'], null],
        ];
    }

    /** Magento's answer to the shopper is not a fault of the shop. */
    public function testARefusedAddIsAnsweredButNotLoggedAsAnError(): void
    {
        $this->product(10);
        $this->refusal = 'The requested qty is not available';
        $this->logger->expects($this->never())->method('error');

        $this->assertSame(['success' => false, 'error' => $this->refusal], $this->add('variation-10'));
    }

    /**
     * Magento does not throw for an amount it refuses, it marks the line.
     * The old amount must stay, also on the quote the session still holds.
     */
    public function testAnAmountMagentoRefusesIsNotSaved(): void
    {
        $this->stock = 5.0;
        $this->items = [$this->line(1, 10)];
        $this->changed = [1 => 2.0];
        $this->givenBody(['variation_id' => 'variation-10', 'quantity' => 50]);
        $this->cartRepository->expects($this->never())->method('save');

        $result = $this->cartManagement->updateItem();

        $this->assertSame(['success' => false, 'error' => 'The requested qty is not available'], $result);
        $this->assertSame([1 => 2.0], $this->changed);
        $this->assertSame([], $this->lineErrors);
    }

    public function testAnAmountWithinTheStockIsSaved(): void
    {
        $this->stock = 5.0;
        $this->items = [$this->line(1, 10)];
        $this->givenBody(['variation_id' => 'variation-10', 'quantity' => 5]);
        $this->cartRepository->expects($this->once())->method('save');

        $result = $this->cartManagement->updateItem();

        $this->assertTrue($result['success']);
        $this->assertSame(5, $result['cart']['items'][0]['quantity']);
    }

    /**
     * Loading the cart marks a line whose stock fell. Neither that mark nor
     * another line's may stop the shopper from lowering the amount.
     */
    public function testAMarkFromBeforeDoesNotStopAnAllowedAmount(): void
    {
        $this->stock = 5.0;
        $this->items = [$this->line(1, 10), $this->line(2, 11)];
        $this->changed = [1 => 8.0, 2 => 9.0];
        $this->lineErrors = $this->lineMessages = [1 => 'The requested qty is not available', 2 => 'Out of stock.'];
        $this->givenBody(['variation_id' => 'variation-10', 'quantity' => 3]);
        $this->cartRepository->expects($this->once())->method('save');

        $this->assertTrue($this->cartManagement->updateItem()['success']);
        $this->assertSame([1 => 3.0, 2 => 9.0], $this->changed);
        $this->assertSame([2 => 'Out of stock.'], $this->lineErrors);
    }

    public function testABackorderNoticeIsNotARefusal(): void
    {
        $this->stock = 5.0;
        $this->backorders = true;
        $this->items = [$this->line(1, 10)];
        $this->givenBody(['variation_id' => 'variation-10', 'quantity' => 50]);
        $this->cartRepository->expects($this->once())->method('save');

        $this->assertTrue($this->cartManagement->updateItem()['success']);
        $this->assertSame([1 => 'We will back order the rest.'], $this->lineMessages);
    }

    /**
     * What the cart sends for a line is what an update or removal sends back.
     */
    public function testTheCartNamesTheVariationOfAConfigurableOnly(): void
    {
        $this->items = [
            $this->line(1, 20, 'configurable', [21]),
            $this->line(2, 50, 'bundle', [10, 11]),
            $this->line(3, 10, 'grouped'),
        ];

        $items = $this->cartManagement->getCart()['cart']['items'];

        $this->assertSame(
            [['product-20', 'variation-21'], ['product-50', 'variation-50'], ['product-10', 'variation-10']],
            array_map(fn (array $item) => [$item['product_id'], $item['variation_id']], $items)
        );
    }

    /**
     * As the cart page and the synced variation name it, in the store view's language.
     *
     * @testWith [["Rot", "M"], "Jacke - Rot / M"]
     *           [["0"], "Jacke - 0"]
     *           [["Rot", ""], "Jacke - Rot"]
     *           [[], "Jacke"]
     */
    public function testALineIsNamedWithTheOptionsTheShopperChose(array $chosen, string $expected): void
    {
        $product = $this->createMock(Product::class);
        $type = $this->createMock(Configurable::class);
        $type->method('getSelectedAttributesInfo')->with($product)->willReturn(
            array_map(fn (string $value) => ['label' => 'Option', 'value' => $value], $chosen)
        );
        $product->method('getTypeInstance')->willReturn($type);
        $lines = [$this->line(1, 20, 'configurable', [21]), $this->line(2, 50, 'bundle', [10])];
        foreach ($lines as $line) {
            $line->method('getName')->willReturn('Jacke');
            $line->method('getProduct')->willReturn($product);
        }
        $this->items = $lines;

        $items = $this->cartManagement->getCart()['cart']['items'];

        $this->assertSame([$expected, 'Jacke'], array_column($items, 'name'));
    }

    /** With or without tax follows the same setting as the price. */
    public function testThePricePerPieceContainsTheFixedProductTax(): void
    {
        $this->taxConfig->method('displayCartPricesInclTax')->willReturn(true);
        $this->fixedProductTax->method('perPiece')->with($this->anything(), 1, true)->willReturn(2.505);
        $line = $this->line(1, 10);
        $line->method('getPriceInclTax')->willReturn(100.0);
        $this->items = [$line];

        $this->assertSame(102.51, $this->cartManagement->getCart()['cart']['items'][0]['unit_price']);
    }

    /**
     * getCalculationPrice() is Magento's price per piece in the cart's
     * currency without tax, not rounded; getPrice() is in the shop's base currency.
     *
     * @testWith [false, false, 84.03]
     *           [true, false, 100]
     *           [false, true, 100]
     */
    public function testThePricePerPieceFollowsTheCartDisplaySetting(bool $inclTax, bool $both, float $expected): void
    {
        $this->taxConfig->method('displayCartPricesInclTax')->with(1)->willReturn($inclTax);
        $this->taxConfig->method('displayCartPricesBoth')->with(1)->willReturn($both);
        $line = $this->line(1, 10);
        $line->method('getCalculationPrice')->willReturn(84.0336);
        $line->method('getPriceInclTax')->willReturn(100.0);
        $this->items = [$line];

        $this->assertSame($expected, $this->cartManagement->getCart()['cart']['items'][0]['unit_price']);
    }
}
