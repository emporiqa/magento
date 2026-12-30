<?php

declare(strict_types=1);

namespace Emporiqa\ChatAssistant\Test\Unit\Model;

use Emporiqa\ChatAssistant\Model\Config;
use Emporiqa\ChatAssistant\Model\ProductFormatter;
use Emporiqa\ChatAssistant\Model\StorefrontUrl;
use Magento\Backend\App\Area\FrontNameResolver;
use Magento\Catalog\Model\Product\Url as ProductUrl;
use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Catalog\Helper\Data as TaxHelper;
use Magento\Catalog\Model\Product;
use Magento\Catalog\Model\Product\Attribute\Source\Status;
use Magento\Catalog\Model\ResourceModel\Attribute as AttributeResource;
use Magento\Catalog\Model\ResourceModel\Category\CollectionFactory;
use Magento\Catalog\Model\ResourceModel\Eav\Attribute;
use Magento\Catalog\Model\ResourceModel\Product as ProductResource;
use Magento\CatalogInventory\Api\StockRegistryInterface;
use Magento\CatalogInventory\Api\Data\StockItemInterface;
use Magento\ConfigurableProduct\Model\Product\Type\Configurable;
use Emporiqa\ChatAssistant\Model\Inventory\SalableQtyProxy;
use Magento\Directory\Model\Currency;
use Magento\Eav\Model\Entity\Attribute\Frontend\Datetime as DatetimeFrontend;
use Magento\Eav\Model\Entity\Attribute\Frontend\DefaultFrontend;
use Magento\Framework\App\Area;
use Magento\Framework\App\State;
use Magento\Framework\Stdlib\DateTime\TimezoneInterface;
use Magento\Framework\TestFramework\Unit\Helper\ObjectManager as ObjectManagerHelper;
use Magento\Framework\Validator\UniversalFactory;
use Magento\Store\Model\Store;
use Magento\Store\Model\App\Emulation;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class ProductFormatterTest extends TestCase
{
    private ProductFormatter $formatter;
    private Config&MockObject $config;
    private StoreManagerInterface&MockObject $storeManager;
    private StockRegistryInterface&MockObject $stockRegistry;
    private Emulation&MockObject $emulation;
    private CollectionFactory&MockObject $categoryCollectionFactory;
    private LoggerInterface&MockObject $logger;
    private ProductRepositoryInterface&MockObject $productRepository;
    private TaxHelper&MockObject $taxHelper;
    private Configurable&MockObject $configurableType;
    private StorefrontUrl $storefrontUrl;
    private int $currentStoreId = 1;

    protected function setUp(): void
    {
        $this->config = $this->createMock(Config::class);
        $this->storeManager = $this->createMock(StoreManagerInterface::class);
        $this->stockRegistry = $this->createMock(StockRegistryInterface::class);
        $this->emulation = $this->createMock(Emulation::class);
        $this->categoryCollectionFactory = $this->createMock(CollectionFactory::class);
        $this->logger = $this->createMock(LoggerInterface::class);
        $this->productRepository = $this->createMock(ProductRepositoryInterface::class);
        $this->taxHelper = $this->createMock(TaxHelper::class);
        // Unstubbed getParentIdsByChild() returns null → treated as "not a
        // configurable child" by the empty() guard in the formatter, so all
        // existing simple/standalone tests are unaffected. Tests that need the
        // child→parent redirect stub getParentIdsByChild themselves.
        $this->configurableType = $this->createMock(Configurable::class);
        // The frontend URL model stand-in returns each product's own URL, so
        // the fixtures' getProductUrl() stubs keep defining the link.
        $this->storefrontUrl = $this->makeStorefrontUrl(
            fn (Product $product) => $product->getProductUrl()
        );

        $this->config->method('getEnabledStoreViewIds')->willReturn([1]);
        $this->config->method('getLanguageCode')->willReturn('en-us');
        $this->config->method('getChannel')->willReturn('');

        $baseCurrency = $this->createMock(Currency::class);
        $baseCurrency->method('getRate')->willReturn(1.0);

        $store = $this->createMock(Store::class);
        $store->method('getCurrentCurrencyCode')->willReturn('USD');
        $store->method('getBaseCurrencyCode')->willReturn('USD');
        $store->method('getAvailableCurrencyCodes')->willReturn(['USD']);
        $store->method('getBaseCurrency')->willReturn($baseCurrency);
        $store->method('getWebsiteId')->willReturn('1');
        $store->method('getId')->willReturnCallback(fn () => $this->currentStoreId);
        $store->method('getBaseUrl')->willReturnCallback(
            fn ($type = 'link') => $type === 'media' ? 'https://shop.test/b2b/media/' : 'https://shop.test/b2b/'
        );
        $this->storeManager->method('getStore')->willReturn($store);
        $this->storeManager->method('getStores')->willReturn([$store]);

        // Tax helper returns same price (no tax difference)
        $this->taxHelper->method('getTaxPrice')->willReturnCallback(
            function ($product, $price) {
                return $price;
            }
        );

        $this->formatter = new ProductFormatter(
            $this->config,
            $this->storeManager,
            $this->stockRegistry,
            $this->emulation,
            $this->categoryCollectionFactory,
            $this->logger,
            $this->productRepository,
            $this->taxHelper,
            $this->configurableType,
            storefrontUrl: $this->storefrontUrl,
        );
    }

    public function testFormatSimpleProductConsolidated(): void
    {
        $product = $this->createSimpleProduct(42, 'Test Product', 'SKU-42', 99.99, 79.99);

        $this->productRepository->method('getById')->willReturn($product);

        $stockItem = $this->createMock(StockItemInterface::class);
        $stockItem->method('getIsInStock')->willReturn(true);
        $stockItem->method('getManageStock')->willReturn(true);
        $stockItem->method('getQty')->willReturn(25);
        $this->stockRegistry->method('getStockItem')->willReturn($stockItem);

        $events = $this->formatter->format($product);

        $this->assertCount(1, $events);
        $event = $events[0];
        $this->assertEquals('product.updated', $event['type']);

        $data = $event['data'];
        $this->assertEquals('product-42', $data['identification_number']);
        $this->assertEquals('SKU-42', $data['sku']);
        $this->assertEquals([''], $data['channels']);

        // Nested translations
        $this->assertArrayHasKey('', $data['names']);
        $this->assertEquals('Test Product', $data['names']['']['en-us']);

        // Prices array
        $this->assertArrayHasKey('', $data['prices']);
        $prices = $data['prices'][''];
        $this->assertCount(1, $prices);
        $this->assertEquals('USD', $prices[0]['currency']);
        $this->assertEquals(79.99, $prices[0]['current_price']);
        $this->assertEquals(99.99, $prices[0]['regular_price']);

        // Shared fields
        $this->assertEquals('available', $data['availability_statuses']['']);
        $this->assertEquals(25, $data['stock_quantities']['']);
        $this->assertFalse($data['is_parent']);
        $this->assertNull($data['parent_sku']);
    }

    public function testFormatForDeletionOnlyHasIdentificationNumbers(): void
    {
        $product = $this->createSimpleProduct(42, 'Test', 'SKU-42', 10.0, 10.0);

        $events = $this->formatter->formatForDeletion($product);

        // It may be stored as a variation, and its parent can already be deleted.
        $this->assertSame([
            ['type' => 'product.deleted', 'data' => ['identification_number' => 'product-42']],
            ['type' => 'product.deleted', 'data' => ['identification_number' => 'variation-42']],
        ], $events);
    }

    public function testCategoriesTranslatableSingleLanguage(): void
    {
        $product = $this->createSimpleProduct(42, 'Test', 'SKU-42', 10.0, 10.0);
        $this->productRepository->method('getById')->willReturn($product);

        $stockItem = $this->createMock(StockItemInterface::class);
        $stockItem->method('getIsInStock')->willReturn(true);
        $stockItem->method('getManageStock')->willReturn(false);
        $this->stockRegistry->method('getStockItem')->willReturn($stockItem);

        $events = $this->formatter->format($product);

        $this->assertCount(1, $events);
        $categories = $events[0]['data']['categories'][''];
        // categories is now {lang: [paths]} — single language wraps in language key
        $this->assertArrayHasKey('en-us', $categories);
        $this->assertIsArray($categories['en-us']);
    }

    public function testCategoriesTranslatableMultiLanguage(): void
    {
        $config = $this->createMock(Config::class);
        $config->method('getEnabledStoreViewIds')->willReturn([1, 2]);
        $config->method('getLanguageCode')->willReturnCallback(
            fn(int $storeId) => match ($storeId) {
                1 => 'en-us',
                2 => 'de-de',
                default => 'en-us',
            }
        );
        $config->method('getChannel')->willReturn('');
        $config->method('getBrandAttribute')->willReturn('');

        $formatter = new ProductFormatter(
            $config,
            $this->storeManager,
            $this->stockRegistry,
            $this->emulation,
            $this->categoryCollectionFactory,
            $this->logger,
            $this->productRepository,
            $this->taxHelper,
            $this->configurableType,
            storefrontUrl: $this->storefrontUrl,
        );

        $product = $this->createSimpleProduct(42, 'Test', 'SKU-42', 10.0, 10.0);
        $this->productRepository->method('getById')->willReturn($product);

        $stockItem = $this->createMock(StockItemInterface::class);
        $stockItem->method('getIsInStock')->willReturn(true);
        $stockItem->method('getManageStock')->willReturn(false);
        $this->stockRegistry->method('getStockItem')->willReturn($stockItem);

        $events = $formatter->format($product);

        $this->assertCount(1, $events);
        $categories = $events[0]['data']['categories'][''];
        $this->assertArrayHasKey('en-us', $categories);
        $this->assertArrayHasKey('de-de', $categories);
        $this->assertIsArray($categories['en-us']);
        $this->assertIsArray($categories['de-de']);
    }

    public function testVariationAttributesEmptyForSimpleProduct(): void
    {
        $product = $this->createSimpleProduct(42, 'Test', 'SKU-42', 10.0, 10.0);
        $this->productRepository->method('getById')->willReturn($product);

        $stockItem = $this->createMock(StockItemInterface::class);
        $stockItem->method('getIsInStock')->willReturn(true);
        $stockItem->method('getManageStock')->willReturn(false);
        $this->stockRegistry->method('getStockItem')->willReturn($stockItem);

        $events = $this->formatter->format($product);

        $this->assertCount(1, $events);
        $varAttrs = $events[0]['data']['variation_attributes'];
        // Non-variation products emit empty object {}
        $this->assertIsObject($varAttrs);
        $this->assertEmpty((array) $varAttrs);
    }

    public function testPricesArrayStructure(): void
    {
        $product = $this->createSimpleProduct(42, 'Sale Item', 'SKU-42', 99.99, 79.99);
        $this->productRepository->method('getById')->willReturn($product);

        $stockItem = $this->createMock(StockItemInterface::class);
        $stockItem->method('getIsInStock')->willReturn(true);
        $stockItem->method('getManageStock')->willReturn(false);
        $this->stockRegistry->method('getStockItem')->willReturn($stockItem);

        $events = $this->formatter->format($product);
        $prices = $events[0]['data']['prices'][''];

        $this->assertCount(1, $prices);
        $this->assertArrayHasKey('currency', $prices[0]);
        $this->assertArrayHasKey('current_price', $prices[0]);
        $this->assertArrayHasKey('regular_price', $prices[0]);
        $this->assertEquals('USD', $prices[0]['currency']);
        $this->assertEquals(79.99, $prices[0]['current_price']);
        $this->assertEquals(99.99, $prices[0]['regular_price']);
    }

    public function testTierPricesFilterCustomerGroupAndWebsite(): void
    {
        // CUST_GROUP_ALL = 32000 (Magento's "all customer groups" sentinel).
        // The default store mock in setUp() returns getWebsiteId() = '1'.
        $publicTierGlobal       = $this->createTierPriceStub(32000, 5,  19.99, 0);   // ✅ keep
        $publicTierThisWebsite  = $this->createTierPriceStub(32000, 10, 17.99, 1);   // ✅ keep
        $publicTierOtherWebsite = $this->createTierPriceStub(32000, 10, 12.99, 2);   // ❌ drop (different website)
        $wholesaleTier          = $this->createTierPriceStub(2,     5,   9.99, 0);   // ❌ drop (B2B-only)
        $vipTierThisWebsite     = $this->createTierPriceStub(7,     5,   8.99, 1);   // ❌ drop (B2B-only)

        $product = $this->createSimpleProduct(
            42,
            'Tiered Item',
            'SKU-42',
            99.99,
            79.99,
            ['1'],
            [$publicTierGlobal, $publicTierThisWebsite, $publicTierOtherWebsite, $wholesaleTier, $vipTierThisWebsite],
        );
        $this->productRepository->method('getById')->willReturn($product);

        $stockItem = $this->createMock(StockItemInterface::class);
        $stockItem->method('getIsInStock')->willReturn(true);
        $stockItem->method('getManageStock')->willReturn(false);
        $this->stockRegistry->method('getStockItem')->willReturn($stockItem);

        $events = $this->formatter->format($product);
        $prices = $events[0]['data']['prices'][''];

        $this->assertArrayHasKey('tier_prices', $prices[0]);
        $tiers = $prices[0]['tier_prices'];

        // Only the two public tiers (one global, one scoped to this website) survive.
        $this->assertCount(2, $tiers);
        $this->assertEquals(['min_quantity' => 5,  'price' => 19.99], $tiers[0]);
        $this->assertEquals(['min_quantity' => 10, 'price' => 17.99], $tiers[1]);
    }

    public function testMultiCurrencyPriceEntries(): void
    {
        $baseCurrency = $this->createMock(Currency::class);
        $baseCurrency->method('getRate')->willReturnCallback(
            fn(string $currency) => match ($currency) {
                'USD' => 1.0,
                'EUR' => 0.92,
                default => 0.0,
            }
        );

        $store = $this->createMock(Store::class);
        $store->method('getCurrentCurrencyCode')->willReturn('USD');
        $store->method('getBaseCurrencyCode')->willReturn('USD');
        $store->method('getAvailableCurrencyCodes')->willReturn(['USD', 'EUR']);
        $store->method('getBaseCurrency')->willReturn($baseCurrency);
        $store->method('getWebsiteId')->willReturn('1');

        $storeManager = $this->createMock(StoreManagerInterface::class);
        $storeManager->method('getStore')->willReturn($store);

        $formatter = new ProductFormatter(
            $this->config,
            $storeManager,
            $this->stockRegistry,
            $this->emulation,
            $this->categoryCollectionFactory,
            $this->logger,
            $this->productRepository,
            $this->taxHelper,
            $this->configurableType,
            storefrontUrl: $this->storefrontUrl,
        );

        $product = $this->createSimpleProduct(42, 'Multi-Currency', 'SKU-42', 100.0, 80.0);
        $this->productRepository->method('getById')->willReturn($product);

        $stockItem = $this->createMock(StockItemInterface::class);
        $stockItem->method('getIsInStock')->willReturn(true);
        $stockItem->method('getManageStock')->willReturn(false);
        $this->stockRegistry->method('getStockItem')->willReturn($stockItem);

        $events = $formatter->format($product);
        $prices = $events[0]['data']['prices'][''];

        $this->assertCount(2, $prices);

        // USD entry (base currency, rate 1.0)
        $this->assertEquals('USD', $prices[0]['currency']);
        $this->assertEquals(80.0, $prices[0]['current_price']);
        $this->assertEquals(100.0, $prices[0]['regular_price']);

        // EUR entry (converted at 0.92)
        $this->assertEquals('EUR', $prices[1]['currency']);
        $this->assertEquals(73.6, $prices[1]['current_price']);
        $this->assertEquals(92.0, $prices[1]['regular_price']);
    }

    public function testConfigurableParentPriceNormalizedWhenDisplayCurrencyDiffersFromBase(): void
    {
        // Scenario: store has base currency USD, display currency EUR. Magento's
        // Configurable\Price::getFinalPrice() returns the value already converted
        // to the display currency (847.33 EUR for a 1199 USD product). Without
        // the normalization fix, the formatter treats 847.33 as USD and then
        // re-multiplies by the EUR rate → double-converted EUR of 598.81.
        $baseCurrency = $this->createMock(Currency::class);
        $baseCurrency->method('getRate')->willReturnCallback(
            fn(string $currency) => match ($currency) {
                'USD' => 1.0,
                'EUR' => 0.7067,
                default => 0.0,
            }
        );

        $store = $this->createMock(Store::class);
        $store->method('getCurrentCurrencyCode')->willReturn('EUR');
        $store->method('getBaseCurrencyCode')->willReturn('USD');
        $store->method('getAvailableCurrencyCodes')->willReturn(['USD', 'EUR']);
        $store->method('getBaseCurrency')->willReturn($baseCurrency);
        $store->method('getWebsiteId')->willReturn('1');

        $storeManager = $this->createMock(StoreManagerInterface::class);
        $storeManager->method('getStore')->willReturn($store);

        $formatter = new ProductFormatter(
            $this->config,
            $storeManager,
            $this->stockRegistry,
            $this->emulation,
            $this->categoryCollectionFactory,
            $this->logger,
            $this->productRepository,
            $this->taxHelper,
            $this->configurableType,
            storefrontUrl: $this->storefrontUrl,
        );

        // Configurable parent whose getFinalPrice returns the display-currency
        // value (847.33 EUR), not the base value (1199 USD).
        $product = $this->createConfigurableProductForPriceTest(557, 'SKU-557', 847.33);
        $this->productRepository->method('getById')->willReturn($product);

        $stockItem = $this->createMock(StockItemInterface::class);
        $stockItem->method('getIsInStock')->willReturn(true);
        $stockItem->method('getManageStock')->willReturn(false);
        $this->stockRegistry->method('getStockItem')->willReturn($stockItem);

        $events = $formatter->format($product);
        $prices = $events[0]['data']['prices'][''];

        $this->assertCount(2, $prices);
        $this->assertEquals('USD', $prices[0]['currency']);
        $this->assertEqualsWithDelta(1199.0, $prices[0]['current_price'], 0.01);
        $this->assertEquals('EUR', $prices[1]['currency']);
        $this->assertEqualsWithDelta(847.33, $prices[1]['current_price'], 0.01);
    }

    public function testChannelFieldInEvent(): void
    {
        $config = $this->createMock(Config::class);
        $config->method('getEnabledStoreViewIds')->willReturn([1]);
        $config->method('getLanguageCode')->willReturn('en-us');
        $config->method('getChannel')->willReturn('b2b');
        $config->method('getBrandAttribute')->willReturn('');

        $formatter = new ProductFormatter(
            $config,
            $this->storeManager,
            $this->stockRegistry,
            $this->emulation,
            $this->categoryCollectionFactory,
            $this->logger,
            $this->productRepository,
            $this->taxHelper,
            $this->configurableType,
            storefrontUrl: $this->storefrontUrl,
        );

        $product = $this->createSimpleProduct(42, 'Test', 'SKU-42', 10.0, 10.0);
        $this->productRepository->method('getById')->willReturn($product);

        $stockItem = $this->createMock(StockItemInterface::class);
        $stockItem->method('getIsInStock')->willReturn(true);
        $stockItem->method('getManageStock')->willReturn(false);
        $this->stockRegistry->method('getStockItem')->willReturn($stockItem);

        $events = $formatter->format($product);

        $this->assertEquals(['b2b'], $events[0]['data']['channels']);
        $this->assertArrayHasKey('b2b', $events[0]['data']['names']);
    }

    public function testFormatNewProductUsesCreatedEventType(): void
    {
        $product = $this->createSimpleProduct(42, 'New Product', 'SKU-42', 10.0, 10.0);
        $this->productRepository->method('getById')->willReturn($product);

        $stockItem = $this->createMock(StockItemInterface::class);
        $stockItem->method('getIsInStock')->willReturn(true);
        $stockItem->method('getManageStock')->willReturn(false);
        $this->stockRegistry->method('getStockItem')->willReturn($stockItem);

        $events = $this->formatter->format($product, true);

        $this->assertCount(1, $events);
        $this->assertEquals('product.created', $events[0]['type']);
    }

    public function testBackorderAvailabilityStatus(): void
    {
        $product = $this->createSimpleProduct(42, 'Backorder Product', 'SKU-42', 10.0, 10.0);
        $this->productRepository->method('getById')->willReturn($product);

        $stockItem = $this->createMock(StockItemInterface::class);
        $stockItem->method('getIsInStock')->willReturn(true);
        $stockItem->method('getManageStock')->willReturn(true);
        $stockItem->method('getQty')->willReturn(0);
        $stockItem->method('getBackorders')->willReturn(1);
        $this->stockRegistry->method('getStockItem')->willReturn($stockItem);

        $events = $this->formatter->format($product);

        $this->assertCount(1, $events);
        $this->assertEquals('backorder', $events[0]['data']['availability_statuses']['']);
    }

    public function testManagedStockAvailabilityIgnoresStaleInStockFlagWhenSoldOut(): void
    {
        // Managed stock, sold out (qty 0, no backorders), but the denormalized
        // is_in_stock flag still reads true — it can lag the quantity at the
        // moment our stock observer fires mid-save. Availability must follow
        // the quantity (out_of_stock), not the stale flag.
        $product = $this->createSimpleProduct(43, 'Sold Out', 'SKU-43', 10.0, 10.0);
        $this->productRepository->method('getById')->willReturn($product);

        $stockItem = $this->createMock(StockItemInterface::class);
        $stockItem->method('getIsInStock')->willReturn(true); // stale
        $stockItem->method('getManageStock')->willReturn(true);
        $stockItem->method('getQty')->willReturn(0);
        $stockItem->method('getBackorders')->willReturn(0);
        $this->stockRegistry->method('getStockItem')->willReturn($stockItem);

        $events = $this->formatter->format($product);

        $this->assertEquals('out_of_stock', $events[0]['data']['availability_statuses']['']);
    }

    public function testManagedStockAvailabilityIgnoresStaleInStockFlagWhenRestocked(): void
    {
        // Managed stock, restocked (qty 5), but is_in_stock still reads false
        // (lags the quantity). Availability must follow the quantity (available).
        $product = $this->createSimpleProduct(44, 'Restocked', 'SKU-44', 10.0, 10.0);
        $this->productRepository->method('getById')->willReturn($product);

        $stockItem = $this->createMock(StockItemInterface::class);
        $stockItem->method('getIsInStock')->willReturn(false); // stale
        $stockItem->method('getManageStock')->willReturn(true);
        $stockItem->method('getQty')->willReturn(5);
        $stockItem->method('getBackorders')->willReturn(0);
        $this->stockRegistry->method('getStockItem')->willReturn($stockItem);

        $events = $this->formatter->format($product);

        $this->assertEquals('available', $events[0]['data']['availability_statuses']['']);
    }

    public function testMsiZeroSalableQtyUnmanagedStockIsAvailableWithNullQuantity(): void
    {
        // MSI reports a salable qty of 0, but the item is unmanaged
        // (manage_stock=No) so it is sold as unlimited. It must be reported
        // available with a null (unlimited) quantity, not out_of_stock — the
        // chat must be able to sell it.
        $product = $this->createSimpleProduct(50, 'Untracked', 'SKU-50', 10.0, 10.0);
        $this->productRepository->method('getById')->willReturn($product);

        $stockItem = $this->createMock(StockItemInterface::class);
        $stockItem->method('getIsInStock')->willReturn(true);
        $stockItem->method('getManageStock')->willReturn(false);
        $stockItem->method('getBackorders')->willReturn(0);
        $this->stockRegistry->method('getStockItem')->willReturn($stockItem);

        $formatter = new ProductFormatter(
            $this->config,
            $this->storeManager,
            $this->stockRegistry,
            $this->emulation,
            $this->categoryCollectionFactory,
            $this->logger,
            $this->productRepository,
            $this->taxHelper,
            $this->configurableType,
            $this->createSalableQtyService([['qty' => 0]]),
            storefrontUrl: $this->storefrontUrl,
        );

        $events = $formatter->format($product);

        $this->assertEquals('available', $events[0]['data']['availability_statuses']['']);
        $this->assertNull($events[0]['data']['stock_quantities']['']);
    }

    public function testMsiZeroSalableQtyBackordersEnabledIsBackorder(): void
    {
        // MSI reports a salable qty of 0, but the managed item has backorders
        // enabled so it is still orderable. It must be reported as backorder
        // (still sellable), not out_of_stock.
        $product = $this->createSimpleProduct(51, 'Backorderable', 'SKU-51', 10.0, 10.0);
        $this->productRepository->method('getById')->willReturn($product);

        $stockItem = $this->createMock(StockItemInterface::class);
        $stockItem->method('getIsInStock')->willReturn(true);
        $stockItem->method('getManageStock')->willReturn(true);
        $stockItem->method('getBackorders')->willReturn(1);
        $this->stockRegistry->method('getStockItem')->willReturn($stockItem);

        $formatter = new ProductFormatter(
            $this->config,
            $this->storeManager,
            $this->stockRegistry,
            $this->emulation,
            $this->categoryCollectionFactory,
            $this->logger,
            $this->productRepository,
            $this->taxHelper,
            $this->configurableType,
            $this->createSalableQtyService([['qty' => 0]]),
            storefrontUrl: $this->storefrontUrl,
        );

        $events = $formatter->format($product);

        $this->assertEquals('backorder', $events[0]['data']['availability_statuses']['']);
        $this->assertEquals(0, $events[0]['data']['stock_quantities']['']);
    }

    public function testMsiZeroSalableQtyManagedNoBackordersIsOutOfStock(): void
    {
        // MSI reports a salable qty of 0 on a managed item with no backorders:
        // genuinely out of stock.
        $product = $this->createSimpleProduct(52, 'Sold Out', 'SKU-52', 10.0, 10.0);
        $this->productRepository->method('getById')->willReturn($product);

        $stockItem = $this->createMock(StockItemInterface::class);
        $stockItem->method('getIsInStock')->willReturn(true);
        $stockItem->method('getManageStock')->willReturn(true);
        $stockItem->method('getBackorders')->willReturn(0);
        $this->stockRegistry->method('getStockItem')->willReturn($stockItem);

        $formatter = new ProductFormatter(
            $this->config,
            $this->storeManager,
            $this->stockRegistry,
            $this->emulation,
            $this->categoryCollectionFactory,
            $this->logger,
            $this->productRepository,
            $this->taxHelper,
            $this->configurableType,
            $this->createSalableQtyService([['qty' => 0]]),
            storefrontUrl: $this->storefrontUrl,
        );

        $events = $formatter->format($product);

        $this->assertEquals('out_of_stock', $events[0]['data']['availability_statuses']['']);
    }

    /**
     * Minimal MSI GetSalableQuantityDataBySku stand-in: any object exposing an
     * execute($sku) method satisfies the formatter's optional MSI dependency.
     *
     * @param array<int, array{qty: float|int}> $salableData
     */
    /**
     * A store entering prices without tax but showing them with tax (most EU
     * stores) must not have the chat quote below the product page: current,
     * regular and tier prices follow tax/display/type, and the incl/excl pair
     * still says which is which.
     */
    public function testPricesFollowStorefrontTaxDisplay(): void
    {
        $formatter = $this->formatterWithTaxConfig(false, 2, 0.2);
        $tier = $this->createTierPriceStub(32000, 5, 60.0, 0);
        $product = $this->createSimpleProduct(42, 'Taxed', 'SKU-42', 100.0, 80.0, ['1'], [$tier]);
        $this->productRepository->method('getById')->willReturn($product);
        $this->stubUnmanagedStock();

        $price = $formatter->format($product)[0]['data']['prices'][''][0];

        $this->assertEquals(96.0, $price['current_price']);
        $this->assertEquals(120.0, $price['regular_price']);
        $this->assertEquals(96.0, $price['price_incl_tax']);
        $this->assertEquals(80.0, $price['price_excl_tax']);
        $this->assertEquals([['min_quantity' => 5, 'price' => 72.0]], $price['tier_prices']);
    }

    /**
     * "Display both" shows the price with tax first, so that is the price.
     */
    public function testDisplayBothQuotesPriceWithTax(): void
    {
        $formatter = $this->formatterWithTaxConfig(false, 3, 0.2);
        $product = $this->createSimpleProduct(42, 'Taxed', 'SKU-42', 80.0, 80.0);
        $this->productRepository->method('getById')->willReturn($product);
        $this->stubUnmanagedStock();

        $price = $formatter->format($product)[0]['data']['prices'][''][0];

        $this->assertEquals(96.0, $price['current_price']);
    }

    /**
     * Catalog and display on the same basis: prices go out as entered.
     */
    public function testPricesUnchangedWhenCatalogAndDisplayAgree(): void
    {
        $formatter = $this->formatterWithTaxConfig(false, 1, 0.2);
        $product = $this->createSimpleProduct(42, 'Taxed', 'SKU-42', 100.0, 80.0);
        $this->productRepository->method('getById')->willReturn($product);
        $this->stubUnmanagedStock();

        $price = $formatter->format($product)[0]['data']['prices'][''][0];

        $this->assertEquals(80.0, $price['current_price']);
        $this->assertEquals(100.0, $price['regular_price']);
        $this->assertEquals(96.0, $price['price_incl_tax']);
        $this->assertEquals(80.0, $price['price_excl_tax']);
    }

    /**
     * A configurable parent's getFinalPrice() already carries the tax
     * adjustment when the store shows prices with tax. Its final price value
     * (the cheapest child's catalog price) is used instead, so the tax is
     * not added twice and the parent matches its variations.
     */
    public function testConfigurableParentPriceIsNotTaxedTwice(): void
    {
        $formatter = $this->formatterWithTaxConfig(false, 2, 0.2);
        $finalPrice = $this->frameworkPrice(50.0);
        $priceInfo = $this->createMock(\Magento\Framework\Pricing\PriceInfo\Base::class);
        $priceInfo->method('getPrice')->willReturnMap([['final_price', $finalPrice], ['regular_price', $finalPrice]]);

        // getFinalPrice(): the framework amount, 50 + 20% tax.
        $product = $this->createConfigurableProductForPriceTest(557, 'SKU-557', 60.0, $priceInfo);
        $this->productRepository->method('getById')->willReturn($product);
        $this->stubUnmanagedStock();

        $price = $formatter->format($product)[0]['data']['prices'][''][0];

        $this->assertEquals(60.0, $price['current_price']);
        $this->assertEquals(60.0, $price['price_incl_tax']);
        $this->assertEquals(50.0, $price['price_excl_tax']);
    }

    /**
     * A tier for NOT LOGGED IN is what a guest pays, so it is public; a
     * Wholesale tier is not. Two public tiers at one quantity give the lower
     * (as Magento charges), and a fractional break starts at the next whole
     * unit.
     */
    public function testGuestTiersKeptMergedAndFractionalQuantityRoundedUp(): void
    {
        $product = $this->createSimpleProduct(42, 'Tiered', 'SKU-42', 100.0, 100.0, ['1'], [
            $this->createTierPriceStub(32000, 10, 80.0, 0),
            $this->createTierPriceStub(0, 10, 78.0, 0),
            $this->createTierPriceStub(0, 2.5, 95.0, 0),
            $this->createTierPriceStub(2, 5, 50.0, 0),
        ]);
        $this->productRepository->method('getById')->willReturn($product);
        $this->stubUnmanagedStock();

        $price = $this->formatter->format($product)[0]['data']['prices'][''][0];

        $this->assertEquals([
            ['min_quantity' => 3, 'price' => 95.0],
            ['min_quantity' => 10, 'price' => 78.0],
        ], $price['tier_prices']);
    }

    /**
     * A bare product for buildCustomerPriceEntry(): getFinalPrice() records
     * the quantity and the group it was asked for.
     *
     * @param array<int, array{0: int, 1: float}> $finalByGroup group id => [qty asked, price]
     */
    private function pricedProduct(array $finalByGroup, array $tiers = [], string $type = 'simple'): Product&MockObject
    {
        $product = $this->getMockBuilder(Product::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getFinalPrice', 'getPrice', 'getTypeId', 'getTierPrices', 'getTypeInstance'])
            ->getMock();
        $product->method('getPrice')->willReturn(100.0);
        $product->method('getTypeId')->willReturn($type);
        $product->method('getTierPrices')->willReturn($tiers);
        $product->method('getFinalPrice')->willReturnCallback(function ($qty = null) use ($product, $finalByGroup) {
            $this->finalPriceCalls[] = [$qty, $product->getData('customer_group_id')];
            return $finalByGroup[(int) $product->getData('customer_group_id')] ?? 100.0;
        });

        return $product;
    }

    /** @var array<int, array{0: mixed, 1: mixed}> */
    private array $finalPriceCalls = [];

    /**
     * The final price is asked for one unit as the audience's group: without
     * a quantity Magento skips a group price (a tier at quantity 1), and in
     * the admin and cron areas it applies catalog rules only to a product
     * that names its group. The product page and the cart apply both.
     */
    public function testFinalPriceIsForOneUnitAsTheAudiencesGroup(): void
    {
        $formatter = $this->formatterWithTaxConfig(false, 1, 0.2);
        $product = $this->pricedProduct([0 => 95.0, 4 => 88.0]);

        $guest = $formatter->buildCustomerPriceEntry($product, 1, 'USD', new \Emporiqa\ChatAssistant\Model\PriceAudience());
        $member = $formatter->buildCustomerPriceEntry($product, 1, 'USD', new \Emporiqa\ChatAssistant\Model\PriceAudience(4, 3));

        $this->assertSame([[1, 0], [1, 4]], $this->finalPriceCalls);
        $this->assertEquals(95.0, $guest['current_price']);
        $this->assertEquals(88.0, $member['current_price']);
        $this->assertEquals(100.0, $member['regular_price']);
        // The group is not left on the (shared, cached) product.
        $this->assertNull($product->getData('customer_group_id'));
    }

    /**
     * A customer gets all-groups tiers and their own group's, never another
     * group's; a guest gets all-groups and NOT LOGGED IN tiers.
     */
    public function testTiersFollowTheAudiencesGroup(): void
    {
        $formatter = $this->formatterWithTaxConfig(false, 1, 0.2);
        $product = $this->pricedProduct([], [
            $this->createTierPriceStub(32000, 5, 90.0, 0),
            $this->createTierPriceStub(4, 5, 75.0, 0),
            $this->createTierPriceStub(0, 10, 85.0, 0),
            $this->createTierPriceStub(2, 2, 60.0, 0),
        ]);

        $guest = $formatter->buildCustomerPriceEntry($product, 1, 'USD', new \Emporiqa\ChatAssistant\Model\PriceAudience());
        $member = $formatter->buildCustomerPriceEntry($product, 1, 'USD', new \Emporiqa\ChatAssistant\Model\PriceAudience(4, 3));

        $this->assertEquals([['min_quantity' => 5, 'price' => 90.0], ['min_quantity' => 10, 'price' => 85.0]], $guest['tier_prices']);
        $this->assertEquals([['min_quantity' => 5, 'price' => 75.0]], $member['tier_prices']);
    }

    /**
     * A grouped product has no tax class of its own, so its "from" price is
     * taxed as the cheapest child it comes from.
     */
    public function testGroupedPriceIsTaxedAsItsCheapestChild(): void
    {
        $formatter = $this->formatterWithTaxConfig(false, 2, 0.19);
        $child = $this->pricedProduct([0 => 80.0]);
        $grouped = $this->createMock(\Magento\GroupedProduct\Model\Product\Type\Grouped::class);
        $grouped->method('getAssociatedProducts')->willReturn([$child]);
        $product = $this->getMockBuilder(Product::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getFinalPrice', 'getPrice', 'getTypeId', 'getTierPrices', 'getTypeInstance'])
            ->getMock();
        $product->method('getFinalPrice')->willReturn(0.0);
        $product->method('getPrice')->willReturn(0.0);
        $product->method('getTypeId')->willReturn('grouped');
        $product->method('getTierPrices')->willReturn([]);
        $product->method('getTypeInstance')->willReturn($grouped);

        $taxedFor = [];
        $taxHelper = $this->createMock(TaxHelper::class);
        $taxHelper->method('getTaxPrice')->willReturnCallback(function ($taxProduct, $price, $incl) use ($child, &$taxedFor) {
            $taxedFor[] = $taxProduct === $child;
            return $incl && $taxProduct === $child ? round($price * 1.19, 2) : $price;
        });
        $reflection = new \ReflectionProperty(ProductFormatter::class, 'taxHelper');
        $reflection->setValue($formatter, $taxHelper);

        $entry = $formatter->buildCustomerPriceEntry($product, 1, 'USD', new \Emporiqa\ChatAssistant\Model\PriceAudience());

        $this->assertEquals(95.2, $entry['current_price']);
        $this->assertNotContains(false, $taxedFor);
    }

    /**
     * A formatter whose store reports these tax settings and whose tax helper
     * applies a flat rate.
     */
    private function formatterWithTaxConfig(bool $catalogInclTax, int $displayType, float $taxRate): ProductFormatter
    {
        $baseCurrency = $this->createMock(Currency::class);
        $baseCurrency->method('getRate')->willReturn(1.0);
        $store = $this->createMock(Store::class);
        $store->method('getCurrentCurrencyCode')->willReturn('USD');
        $store->method('getBaseCurrencyCode')->willReturn('USD');
        $store->method('getAvailableCurrencyCodes')->willReturn(['USD']);
        $store->method('getBaseCurrency')->willReturn($baseCurrency);
        $store->method('getWebsiteId')->willReturn('1');
        $store->method('getConfig')->willReturnMap([
            ['tax/calculation/price_includes_tax', $catalogInclTax ? '1' : '0'],
            ['tax/display/type', (string) $displayType],
        ]);
        $storeManager = $this->createMock(StoreManagerInterface::class);
        $storeManager->method('getStore')->willReturn($store);

        $taxHelper = $this->createMock(TaxHelper::class);
        $taxHelper->method('getTaxPrice')->willReturnCallback(
            function ($product, $price, $includingTax) use ($catalogInclTax, $taxRate) {
                if ($catalogInclTax) {
                    return $includingTax ? $price : round($price / (1 + $taxRate), 2);
                }
                return $includingTax ? round($price * (1 + $taxRate), 2) : $price;
            }
        );

        return new ProductFormatter(
            $this->config,
            $storeManager,
            $this->stockRegistry,
            $this->emulation,
            $this->categoryCollectionFactory,
            $this->logger,
            $this->productRepository,
            $taxHelper,
            $this->configurableType,
            storefrontUrl: $this->storefrontUrl,
        );
    }

    /**
     * A StorefrontUrl over a frontend URL model that answers with $urlFor,
     * on a store whose admin path is "admin_3k05m86".
     */
    private function makeStorefrontUrl(
        callable $urlFor,
        ?LoggerInterface $logger = null,
        ?string $storefrontBase = null,
    ): StorefrontUrl {
        $scopeConfig = $this->createMock(\Magento\Framework\App\Config\ScopeConfigInterface::class);
        $scopeConfig->method('getValue')->willReturn($storefrontBase);
        $productUrl = $this->createMock(ProductUrl::class);
        $productUrl->method('getProductUrl')->willReturnCallback($urlFor);
        $frontName = $this->createMock(FrontNameResolver::class);
        $frontName->method('getFrontName')->willReturn('admin_3k05m86');

        return new StorefrontUrl(
            $productUrl,
            $frontName,
            $logger ?? $this->logger,
            $scopeConfig,
            $this->storeManager,
        );
    }

    /**
     * Product links come from the frontend URL model for the store view the
     * product was loaded in, never from Product::getProductUrl(): run from an
     * admin save, that one is built by the backend URL model and returns the
     * admin path plus a secret key. Each website keeps its own link.
     */
    public function testLinksComeFromStorefrontModelPerWebsiteEvenInAdminArea(): void
    {
        $adminUrl = 'https://shop.test/admin_3k05m86/catalog/product/view/id/42/key/'
            . str_repeat('ab', 32) . '/';
        $base = $this->createSimpleProduct(42, 'Thing', 'SKU-42', 10.0, 10.0, ['1', '3'], [], 4, $adminUrl);
        $eu = $this->createSimpleProduct(42, 'Thing', 'SKU-42', 10.0, 10.0, ['1', '3'], [], 4, $adminUrl);
        $this->productRepository->method('getById')->willReturnCallback(
            fn ($id, $edit, $storeId) => $storeId === 4 ? $eu : $base
        );
        $this->stubUnmanagedStock();

        $storefrontUrl = $this->makeStorefrontUrl(fn (Product $p) => $p === $eu
            ? 'https://eu.shop.test/catalog/product/view/id/42/s/thing/'
            : 'https://shop.test/thing.html');
        $formatter = $this->multiWebsiteFormatter($storefrontUrl);

        $links = $formatter->format($base)[0]['data']['links'];

        $this->assertSame([
            'base' => ['en-us' => 'https://shop.test/thing.html'],
            'eu' => ['de-de' => 'https://eu.shop.test/catalog/product/view/id/42/s/thing/'],
        ], $links);
    }

    /**
     * An admin URL never reaches the payload: it is dropped and logged, and
     * the channel's links stay a JSON object.
     */
    public function testAdminUrlFromUrlModelIsDroppedAndLogged(): void
    {
        $product = $this->createSimpleProduct(42, 'Thing', 'SKU-42', 10.0, 10.0);
        $this->productRepository->method('getById')->willReturn($product);
        $this->stubUnmanagedStock();
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('error')
            ->with($this->stringContains('dropped an admin URL'));
        $formatter = new ProductFormatter(
            $this->config,
            $this->storeManager,
            $this->stockRegistry,
            $this->emulation,
            $this->categoryCollectionFactory,
            $this->logger,
            $this->productRepository,
            $this->taxHelper,
            $this->configurableType,
            storefrontUrl: $this->makeStorefrontUrl(
                fn () => 'https://shop.test/admin_3k05m86/catalog/product/view/id/42/',
                $logger
            ),
        );

        $data = $formatter->format($product)[0]['data'];

        $this->assertEquals((object) [], $data['links']['']);
        $this->assertSame('{}', json_encode($data['links']['']));
    }

    /**
     * Magento's cart charges min(final price, every tier reached). A tier at
     * or above the final price, or not below a smaller-quantity tier, never
     * applies, so it is not sent.
     */
    public function testTiersNotBelowFinalPriceOrEarlierTierAreDropped(): void
    {
        $product = $this->createSimpleProduct(42, 'Tiered', 'SKU-42', 100.0, 80.0, ['1'], [
            $this->createTierPriceStub(0, 2, 90.0, 0),
            $this->createTierPriceStub(0, 3, 80.0, 0),
            $this->createTierPriceStub(0, 5, 70.0, 0),
            $this->createTierPriceStub(0, 10, 75.0, 0),
            $this->createTierPriceStub(0, 20, 60.0, 0),
        ]);
        $this->productRepository->method('getById')->willReturn($product);
        $this->stubUnmanagedStock();

        $price = $this->formatter->format($product)[0]['data']['prices'][''][0];

        $this->assertEquals(80.0, $price['current_price']);
        $this->assertEquals([
            ['min_quantity' => 5, 'price' => 70.0],
            ['min_quantity' => 20, 'price' => 60.0],
        ], $price['tier_prices']);
    }

    /**
     * Two websites: store 1 (website 1, channel "base", en-us) and store 4
     * (website 3, channel "eu", de-de).
     */
    private function multiWebsiteFormatter(StorefrontUrl $storefrontUrl): ProductFormatter
    {
        $config = $this->createMock(Config::class);
        $config->method('getEnabledStoreViewIds')->willReturn([1, 4]);
        $config->method('getLanguageCode')->willReturnCallback(fn (int $id) => $id === 4 ? 'de-de' : 'en-us');
        $config->method('getChannel')->willReturnCallback(fn (int $id) => $id === 4 ? 'eu' : 'base');
        $config->method('getBrandAttribute')->willReturn('');

        $stores = [];
        foreach ([1 => '1', 4 => '3'] as $storeId => $websiteId) {
            $baseCurrency = $this->createMock(Currency::class);
            $baseCurrency->method('getRate')->willReturn(1.0);
            $store = $this->createMock(Store::class);
            $store->method('getCurrentCurrencyCode')->willReturn('EUR');
            $store->method('getBaseCurrencyCode')->willReturn('EUR');
            $store->method('getAvailableCurrencyCodes')->willReturn(['EUR']);
            $store->method('getBaseCurrency')->willReturn($baseCurrency);
            $store->method('getWebsiteId')->willReturn($websiteId);
            $stores[$storeId] = $store;
        }
        $storeManager = $this->createMock(StoreManagerInterface::class);
        $storeManager->method('getStore')->willReturnCallback(fn ($id = null) => $stores[$id] ?? $stores[1]);

        return new ProductFormatter(
            $config,
            $storeManager,
            $this->stockRegistry,
            $this->emulation,
            $this->categoryCollectionFactory,
            $this->logger,
            $this->productRepository,
            $this->taxHelper,
            $this->configurableType,
            storefrontUrl: $storefrontUrl,
        );
    }

    private function stubUnmanagedStock(): void
    {
        $stockItem = $this->createMock(StockItemInterface::class);
        $stockItem->method('getIsInStock')->willReturn(true);
        $stockItem->method('getManageStock')->willReturn(false);
        $this->stockRegistry->method('getStockItem')->willReturn($stockItem);
    }

    private function createSalableQtyService(array $salableData): SalableQtyProxy
    {
        $proxy = $this->createMock(SalableQtyProxy::class);
        $proxy->method('execute')->willReturn($salableData);
        return $proxy;
    }

    public function testMultiChannelGrouping(): void
    {
        $config = $this->createMock(Config::class);
        $config->method('getEnabledStoreViewIds')->willReturn([1, 2]);
        $config->method('getLanguageCode')->willReturnCallback(
            fn(int $storeId) => match ($storeId) {
                1 => 'en-us',
                2 => 'de-de',
                default => 'en-us',
            }
        );
        $config->method('getChannel')->willReturnCallback(
            fn(int $storeId) => match ($storeId) {
                1 => 'b2b',
                2 => 'b2c',
                default => '',
            }
        );

        $formatter = new ProductFormatter(
            $config,
            $this->storeManager,
            $this->stockRegistry,
            $this->emulation,
            $this->categoryCollectionFactory,
            $this->logger,
            $this->productRepository,
            $this->taxHelper,
            $this->configurableType,
            storefrontUrl: $this->storefrontUrl,
        );

        $product = $this->createSimpleProduct(42, 'Test', 'SKU-42', 10.0, 10.0);
        $this->productRepository->method('getById')->willReturn($product);

        $stockItem = $this->createMock(StockItemInterface::class);
        $stockItem->method('getIsInStock')->willReturn(true);
        $stockItem->method('getManageStock')->willReturn(false);
        $this->stockRegistry->method('getStockItem')->willReturn($stockItem);

        $events = $formatter->format($product);

        $this->assertCount(1, $events);
        $data = $events[0]['data'];

        // Both channels present
        $this->assertContains('b2b', $data['channels']);
        $this->assertContains('b2c', $data['channels']);

        // Each channel has its own translations
        $this->assertArrayHasKey('b2b', $data['names']);
        $this->assertArrayHasKey('b2c', $data['names']);
        $this->assertEquals('Test', $data['names']['b2b']['en-us']);
        $this->assertEquals('Test', $data['names']['b2c']['de-de']);

        // Each channel has its own prices
        $this->assertArrayHasKey('b2b', $data['prices']);
        $this->assertArrayHasKey('b2c', $data['prices']);
    }

    public function testConfigurableParentAvailabilityAllChildrenOutOfStock(): void
    {
        $child1 = $this->createSimpleProduct(101, 'Child 1', 'SKU-C1', 50.0, 50.0);
        $child2 = $this->createSimpleProduct(102, 'Child 2', 'SKU-C2', 60.0, 60.0);

        $configurableAttributes = [
            ['attribute_code' => 'color', 'label' => 'Color'],
        ];

        $typeInstance = $this->getMockBuilder(\Magento\ConfigurableProduct\Model\Product\Type\Configurable::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getUsedProducts', 'getConfigurableAttributesAsArray'])
            ->getMock();
        $typeInstance->method('getUsedProducts')->willReturn([$child1, $child2]);
        $typeInstance->method('getConfigurableAttributesAsArray')->willReturn($configurableAttributes);

        $parent = $this->getMockBuilder(Product::class)
            ->disableOriginalConstructor()
            ->addMethods(['getDescription'])
            ->onlyMethods([
                'getId', 'getName', 'getSku', 'getPrice', 'getFinalPrice',
                'getTypeId', 'getTypeInstance', 'getProductUrl', 'getStatus',
                'isAvailable', 'getCategoryIds', 'getAttributeText', 'getAttributes',
                'getMediaGalleryImages', 'setStoreId', 'getTierPrices', 'getWebsiteIds',
            ])
            ->getMock();

        $parent->method('getId')->willReturn(42);
        $parent->method('getName')->willReturn('Configurable Product');
        $parent->method('getSku')->willReturn('SKU-CONFIG');
        $parent->method('getPrice')->willReturn(50.0);
        $parent->method('getFinalPrice')->willReturn(50.0);
        $parent->method('getTypeId')->willReturn('configurable');
        $parent->method('getTypeInstance')->willReturn($typeInstance);
        $parent->method('getProductUrl')->willReturn('https://shop.test/product/SKU-CONFIG');
        $parent->method('getDescription')->willReturn('Desc');
        $parent->method('getStatus')->willReturn(1);
        $parent->method('isAvailable')->willReturn(true);
        $parent->method('getCategoryIds')->willReturn([]);
        $parent->method('getAttributeText')->willReturn(null);
        $parent->method('getAttributes')->willReturn([]);
        $parent->method('getMediaGalleryImages')->willReturn(null);
        $parent->method('setStoreId')->willReturnSelf();
        $parent->method('getTierPrices')->willReturn([]);
        $parent->method('getWebsiteIds')->willReturn(['1']);

        $this->productRepository->method('getById')->willReturn($parent);

        // Both children are out of stock
        $stockItem = $this->createMock(StockItemInterface::class);
        $stockItem->method('getIsInStock')->willReturn(false);
        $stockItem->method('getManageStock')->willReturn(true);
        $stockItem->method('getQty')->willReturn(0);
        $stockItem->method('getBackorders')->willReturn(0);
        $this->stockRegistry->method('getStockItem')->willReturn($stockItem);

        $events = $this->formatter->format($parent);

        // Parent event is first
        $parentEvent = $events[0];
        $this->assertTrue($parentEvent['data']['is_parent']);
        $this->assertEquals(
            'out_of_stock',
            $parentEvent['data']['availability_statuses'][''],
            'Configurable parent should be out_of_stock when all children are out of stock'
        );
    }

    public function testConfigurableParentAvailableWhenOneChildAvailable(): void
    {
        $child1 = $this->createSimpleProduct(101, 'Child 1', 'SKU-C1', 50.0, 50.0);
        $child2 = $this->createSimpleProduct(102, 'Child 2', 'SKU-C2', 60.0, 60.0);

        $configurableAttributes = [
            ['attribute_code' => 'size', 'label' => 'Size'],
        ];

        $typeInstance = $this->getMockBuilder(\Magento\ConfigurableProduct\Model\Product\Type\Configurable::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getUsedProducts', 'getConfigurableAttributesAsArray'])
            ->getMock();
        $typeInstance->method('getUsedProducts')->willReturn([$child1, $child2]);
        $typeInstance->method('getConfigurableAttributesAsArray')->willReturn($configurableAttributes);

        $parent = $this->getMockBuilder(Product::class)
            ->disableOriginalConstructor()
            ->addMethods(['getDescription'])
            ->onlyMethods([
                'getId', 'getName', 'getSku', 'getPrice', 'getFinalPrice',
                'getTypeId', 'getTypeInstance', 'getProductUrl', 'getStatus',
                'isAvailable', 'getCategoryIds', 'getAttributeText', 'getAttributes',
                'getMediaGalleryImages', 'setStoreId', 'getTierPrices', 'getWebsiteIds',
            ])
            ->getMock();

        $parent->method('getId')->willReturn(42);
        $parent->method('getName')->willReturn('Configurable Product');
        $parent->method('getSku')->willReturn('SKU-CONFIG');
        $parent->method('getPrice')->willReturn(50.0);
        $parent->method('getFinalPrice')->willReturn(50.0);
        $parent->method('getTypeId')->willReturn('configurable');
        $parent->method('getTypeInstance')->willReturn($typeInstance);
        $parent->method('getProductUrl')->willReturn('https://shop.test/product/SKU-CONFIG');
        $parent->method('getDescription')->willReturn('Desc');
        $parent->method('getStatus')->willReturn(1);
        $parent->method('isAvailable')->willReturn(true);
        $parent->method('getCategoryIds')->willReturn([]);
        $parent->method('getAttributeText')->willReturn(null);
        $parent->method('getAttributes')->willReturn([]);
        $parent->method('getMediaGalleryImages')->willReturn(null);
        $parent->method('setStoreId')->willReturnSelf();
        $parent->method('getTierPrices')->willReturn([]);
        $parent->method('getWebsiteIds')->willReturn(['1']);

        // Re-fetch by id must return the matching product. The formatter
        // re-loads the parent and each child per store view; returning the
        // parent for every id would look up child stock against the parent's
        // id and make the per-child distinction impossible.
        $this->productRepository->method('getById')->willReturnCallback(
            function ($id) use ($parent, $child1, $child2) {
                if ((int) $id === 101) {
                    return $child1;
                }
                if ((int) $id === 102) {
                    return $child2;
                }
                return $parent;
            }
        );

        // Stock keyed by product id (NOT a global call counter): getStockInfo,
        // getMinOrderQty and getMaxOrderQty each call getStockItem, so a
        // counter is consumed by min/max-qty lookups before a child's stock is
        // ever read. Child 101 is in stock; everything else is out of stock.
        $this->stockRegistry->method('getStockItem')->willReturnCallback(
            function ($productId) {
                $inStock = ((int) $productId === 101);
                $stockItem = $this->createMock(StockItemInterface::class);
                $stockItem->method('getIsInStock')->willReturn($inStock);
                $stockItem->method('getManageStock')->willReturn(true);
                $stockItem->method('getQty')->willReturn($inStock ? 10 : 0);
                $stockItem->method('getBackorders')->willReturn(0);
                return $stockItem;
            }
        );

        $events = $this->formatter->format($parent);

        $parentEvent = $events[0];
        $this->assertTrue($parentEvent['data']['is_parent']);
        $this->assertEquals(
            'available',
            $parentEvent['data']['availability_statuses'][''],
            'Configurable parent should be available when at least one child is available'
        );
    }

    /**
     * A configurable's child variations are always "Not Visible Individually"
     * in Magento (shoppers buy them through the parent), but they ARE orderable
     * via the parent. The variation payload must therefore report
     * available_for_order = true, not false — otherwise Emporiqa treats every
     * variation as un-purchasable and the whole product disappears from chat.
     * Mirrors the WooCommerce/Sylius reference integrations.
     */
    public function testConfigurableVariationsAreAvailableForOrderEvenWhenNotVisible(): void
    {
        $byId = $this->formatTwoChildConfigurable();

        $this->assertTrue(
            $byId['product-42']['available_for_order'],
            'Visible configurable parent should be available_for_order'
        );
        $this->assertTrue(
            $byId['variation-101']['available_for_order'],
            'Not-visible-individually variation must still be available_for_order (orderable via parent)'
        );
        $this->assertTrue(
            $byId['variation-102']['available_for_order'],
            'Not-visible-individually variation must still be available_for_order (orderable via parent)'
        );
    }

    /**
     * Variations are "Not Visible Individually" by design and are still sent
     * under a visible parent; a hidden parent sends nothing, as the full sync
     * does not list it.
     */
    public function testNotVisibleVariationsAreSentUnderAVisibleParentOnly(): void
    {
        $byId = $this->formatTwoChildConfigurable();
        $this->assertSame(['product-42', 'variation-101', 'variation-102'], array_keys($byId));
        $this->assertSame('SKU-CONFIG', $byId['variation-101']['parent_sku']);
    }

    public function testNotVisibleConfigurableParentIsNotSent(): void
    {
        $notVisible = \Magento\Catalog\Model\Product\Visibility::VISIBILITY_NOT_VISIBLE;

        $this->assertSame([], $this->formatTwoChildConfigurable($notVisible));
    }

    /**
     * A variation carries only its own data: Emporiqa takes descriptions,
     * categories and brands from the parent and resets variation_attributes and
     * is_parent, so none of them is sent for a variation. The parent keeps them.
     */
    public function testVariationPayloadOmitsFieldsTheParentProvides(): void
    {
        $byId = $this->formatTwoChildConfigurable();

        foreach (['variation-101', 'variation-102'] as $id) {
            foreach (['descriptions', 'categories', 'brands', 'variation_attributes', 'is_parent'] as $dropped) {
                $this->assertArrayNotHasKey($dropped, $byId[$id], "$id must not send $dropped");
            }
            foreach ([
                'identification_number', 'sku', 'parent_sku', 'channels', 'names', 'links', 'attributes',
                'prices', 'availability_statuses', 'stock_quantities', 'images', 'min_order_quantities',
                'max_order_quantities', 'available_for_order', 'condition', 'is_virtual',
            ] as $kept) {
                $this->assertArrayHasKey($kept, $byId[$id], "$id must send $kept");
            }
            $this->assertSame('SKU-CONFIG', $byId[$id]['parent_sku']);
        }
        $this->assertSame('Configurable Product', $byId['variation-101']['names']['']['en-us']);

        $parent = $byId['product-42'];
        $this->assertTrue($parent['is_parent']);
        $this->assertNull($parent['parent_sku']);
        $this->assertSame('Desc', $parent['descriptions']['']['en-us']);
        foreach (['categories', 'variation_attributes'] as $key) {
            $this->assertArrayHasKey($key, $parent);
        }
    }

    /**
     * Format a configurable (id 42, SKU-CONFIG) with two not-visible children
     * 101 and 102; the events' data keyed by identification_number.
     *
     * @return array<string, array<string, mixed>>
     */
    private function formatTwoChildConfigurable(
        int $parentVisibility = 4,
        array $parentAttributes = [],
        array $parentData = [],
        ?string $child1Size = null,
        ?Attribute $sizeAttribute = null,
    ): array {
        $notVisible = \Magento\Catalog\Model\Product\Visibility::VISIBILITY_NOT_VISIBLE;
        $child1 = $this->createSimpleProduct(101, 'Child 1', 'SKU-C1', 50.0, 50.0, ['1'], [], $notVisible, optionTexts: ['size' => $child1Size]);
        $child2 = $this->createSimpleProduct(102, 'Child 2', 'SKU-C2', 60.0, 60.0, ['1'], [], $notVisible);

        $typeInstance = $this->getMockBuilder(\Magento\ConfigurableProduct\Model\Product\Type\Configurable::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getUsedProducts', 'getConfigurableAttributesAsArray'])
            ->getMock();
        $typeInstance->method('getUsedProducts')->willReturn([$child1, $child2]);
        $typeInstance->method('getConfigurableAttributesAsArray')->willReturnCallback(fn () => [
            ['attribute_code' => 'size', 'label' => 'Size', 'store_label' => $sizeAttribute?->getStoreLabel()],
        ]);

        $parent = $this->getMockBuilder(Product::class)
            ->disableOriginalConstructor()
            ->addMethods(['getDescription'])
            ->onlyMethods([
                'getId', 'getName', 'getSku', 'getPrice', 'getFinalPrice',
                'getTypeId', 'getTypeInstance', 'getProductUrl', 'getStatus',
                'isAvailable', 'getCategoryIds', 'getAttributeText', 'getAttributes',
                'getMediaGalleryImages', 'setStoreId', 'getTierPrices', 'getWebsiteIds',
                'getVisibility',
            ])
            ->getMock();
        $parent->method('getId')->willReturn(42);
        $parent->method('getName')->willReturn('Configurable Product');
        $parent->method('getSku')->willReturn('SKU-CONFIG');
        $parent->method('getPrice')->willReturn(50.0);
        $parent->method('getFinalPrice')->willReturn(50.0);
        $parent->method('getTypeId')->willReturn('configurable');
        $parent->method('getTypeInstance')->willReturn($typeInstance);
        $parent->method('getProductUrl')->willReturn('https://shop.test/product/SKU-CONFIG');
        $parent->method('getDescription')->willReturn('Desc');
        $parent->method('getStatus')->willReturn(1);
        $parent->method('getVisibility')->willReturn($parentVisibility);
        $parent->method('isAvailable')->willReturn(true);
        $parent->method('getCategoryIds')->willReturn([]);
        $parent->method('getAttributeText')->willReturn(null);
        $parent->method('getAttributes')->willReturn($parentAttributes);
        $parent->addData($parentData);
        $parent->method('getMediaGalleryImages')->willReturn(null);
        $parent->method('setStoreId')->willReturnSelf();
        $parent->method('getTierPrices')->willReturn([]);
        $parent->method('getWebsiteIds')->willReturn(['1']);

        $this->productRepository->method('getById')->willReturnCallback(
            function ($id) use ($parent, $child1, $child2) {
                if ((int) $id === 101) {
                    return $child1;
                }
                if ((int) $id === 102) {
                    return $child2;
                }
                return $parent;
            }
        );

        $this->stockRegistry->method('getStockItem')->willReturnCallback(
            function () {
                $stockItem = $this->createMock(StockItemInterface::class);
                $stockItem->method('getIsInStock')->willReturn(true);
                $stockItem->method('getManageStock')->willReturn(true);
                $stockItem->method('getQty')->willReturn(10);
                $stockItem->method('getBackorders')->willReturn(0);
                return $stockItem;
            }
        );

        $byId = [];
        foreach ($this->formatter->format($parent) as $event) {
            $byId[$event['data']['identification_number']] = $event['data'];
        }

        return $byId;
    }

    /**
     * Saving a configurable variation directly (e.g. editing its stock) must
     * NOT emit a standalone product-{childId} record. The formatter redirects
     * to the parent, so the child only ever surfaces as variation-{childId}
     * under product-{parentId}. Guards the phantom not-orderable-product
     * regression.
     */
    public function testConfigurableChildSavedDirectlyRedirectsToParent(): void
    {
        $notVisible = \Magento\Catalog\Model\Product\Visibility::VISIBILITY_NOT_VISIBLE;
        $child1 = $this->createSimpleProduct(101, 'Child 1', 'SKU-C1', 50.0, 50.0, ['1'], [], $notVisible);
        $child2 = $this->createSimpleProduct(102, 'Child 2', 'SKU-C2', 60.0, 60.0, ['1'], [], $notVisible);

        $typeInstance = $this->getMockBuilder(Configurable::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getUsedProducts', 'getConfigurableAttributesAsArray'])
            ->getMock();
        $typeInstance->method('getUsedProducts')->willReturn([$child1, $child2]);
        $typeInstance->method('getConfigurableAttributesAsArray')->willReturn([
            ['attribute_code' => 'size', 'label' => 'Size'],
        ]);

        $parent = $this->getMockBuilder(Product::class)
            ->disableOriginalConstructor()
            ->addMethods(['getDescription'])
            ->onlyMethods([
                'getId', 'getName', 'getSku', 'getPrice', 'getFinalPrice',
                'getTypeId', 'getTypeInstance', 'getProductUrl', 'getStatus',
                'isAvailable', 'getCategoryIds', 'getAttributeText', 'getAttributes',
                'getMediaGalleryImages', 'setStoreId', 'getTierPrices', 'getWebsiteIds',
                'getVisibility',
            ])
            ->getMock();
        $parent->method('getId')->willReturn(42);
        $parent->method('getName')->willReturn('Configurable Product');
        $parent->method('getSku')->willReturn('SKU-CONFIG');
        $parent->method('getPrice')->willReturn(50.0);
        $parent->method('getFinalPrice')->willReturn(50.0);
        $parent->method('getTypeId')->willReturn('configurable');
        $parent->method('getTypeInstance')->willReturn($typeInstance);
        $parent->method('getProductUrl')->willReturn('https://shop.test/product/SKU-CONFIG');
        $parent->method('getDescription')->willReturn('Desc');
        $parent->method('getStatus')->willReturn(1);
        $parent->method('getVisibility')->willReturn(4);
        $parent->method('isAvailable')->willReturn(true);
        $parent->method('getCategoryIds')->willReturn([]);
        $parent->method('getAttributeText')->willReturn(null);
        $parent->method('getAttributes')->willReturn([]);
        $parent->method('getMediaGalleryImages')->willReturn(null);
        $parent->method('setStoreId')->willReturnSelf();
        $parent->method('getTierPrices')->willReturn([]);
        $parent->method('getWebsiteIds')->willReturn(['1']);

        // Child 101 (the one we save) belongs to configurable parent 42.
        $this->configurableType->method('getParentIdsByChild')
            ->willReturnMap([[101, [42]], [102, [42]]]);

        $this->productRepository->method('getById')->willReturnCallback(
            function ($id) use ($parent, $child1, $child2) {
                if ((int) $id === 101) {
                    return $child1;
                }
                if ((int) $id === 102) {
                    return $child2;
                }
                return $parent;
            }
        );
        $this->stockRegistry->method('getStockItem')->willReturnCallback(
            function () {
                $stockItem = $this->createMock(StockItemInterface::class);
                $stockItem->method('getIsInStock')->willReturn(true);
                $stockItem->method('getManageStock')->willReturn(true);
                $stockItem->method('getQty')->willReturn(10);
                $stockItem->method('getBackorders')->willReturn(0);
                return $stockItem;
            }
        );

        // Save the CHILD directly — the formatter must produce the PARENT.
        $events = $this->formatter->format($child1);

        $ids = array_map(static fn ($e) => $e['data']['identification_number'], $events);
        $this->assertNotContains('product-101', $ids, 'A variation must never be a standalone product-{id}');
        $this->assertContains('product-42', $ids, 'Saving a variation re-syncs its parent product');
        $this->assertContains('variation-101', $ids, 'The saved variation appears under its parent');
        $this->assertContains('variation-102', $ids, 'Sibling variations are refreshed with the parent');
    }

    /**
     * The lightweight availability event for a configurable variation must use
     * variation-{id}, not product-{id} — otherwise a stock-only change on a
     * variation creates/updates a phantom standalone availability record.
     */
    public function testFormatAvailabilityUsesVariationIdForConfigurableChild(): void
    {
        $notVisible = \Magento\Catalog\Model\Product\Visibility::VISIBILITY_NOT_VISIBLE;
        $child = $this->createSimpleProduct(101, 'Child', 'SKU-C1', 50.0, 50.0, ['1'], [], $notVisible);

        $this->configurableType->method('getParentIdsByChild')->willReturn([42]);

        $stockItem = $this->createMock(StockItemInterface::class);
        $stockItem->method('getIsInStock')->willReturn(true);
        $stockItem->method('getManageStock')->willReturn(true);
        $stockItem->method('getQty')->willReturn(7);
        $this->stockRegistry->method('getStockItem')->willReturn($stockItem);

        $events = $this->formatter->formatAvailability($child);

        $this->assertCount(1, $events);
        $this->assertEquals('product.availability', $events[0]['type']);
        $this->assertEquals('variation-101', $events[0]['data']['identification_number']);
        $this->assertEquals('SKU-C1', $events[0]['data']['sku']);
    }

    public function testGroupedProductPricingUsesMinChildPrice(): void
    {
        // Create a grouped product with getFinalPrice/getPrice returning 0
        $child1 = $this->createSimpleProduct(201, 'Group Child 1', 'GC-1', 30.0, 25.0);
        $child2 = $this->createSimpleProduct(202, 'Group Child 2', 'GC-2', 50.0, 40.0);

        $typeInstance = $this->getMockBuilder(\Magento\GroupedProduct\Model\Product\Type\Grouped::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getAssociatedProducts'])
            ->getMock();
        $typeInstance->method('getAssociatedProducts')->willReturn([$child1, $child2]);

        $product = $this->getMockBuilder(Product::class)
            ->disableOriginalConstructor()
            ->addMethods(['getDescription'])
            ->onlyMethods([
                'getId', 'getName', 'getSku', 'getPrice', 'getFinalPrice',
                'getTypeId', 'getTypeInstance', 'getProductUrl', 'getStatus',
                'isAvailable', 'getCategoryIds', 'getAttributeText', 'getAttributes',
                'getMediaGalleryImages', 'setStoreId', 'getTierPrices', 'getWebsiteIds',
            ])
            ->getMock();

        $product->method('getId')->willReturn(200);
        $product->method('getName')->willReturn('Grouped Product');
        $product->method('getSku')->willReturn('SKU-GROUPED');
        $product->method('getPrice')->willReturn(0.0);
        $product->method('getFinalPrice')->willReturn(0.0);
        $product->method('getTypeId')->willReturn('grouped');
        $product->method('getTypeInstance')->willReturn($typeInstance);
        $product->method('getProductUrl')->willReturn('https://shop.test/product/SKU-GROUPED');
        $product->method('getDescription')->willReturn('Grouped desc');
        $product->method('getStatus')->willReturn(1);
        $product->method('isAvailable')->willReturn(true);
        $product->method('getCategoryIds')->willReturn([]);
        $product->method('getAttributeText')->willReturn(null);
        $product->method('getAttributes')->willReturn([]);
        $product->method('getMediaGalleryImages')->willReturn(null);
        $product->method('setStoreId')->willReturnSelf();
        $product->method('getTierPrices')->willReturn([]);
        $product->method('getWebsiteIds')->willReturn(['1']);

        $this->productRepository->method('getById')->willReturn($product);

        $stockItem = $this->createMock(StockItemInterface::class);
        $stockItem->method('getIsInStock')->willReturn(true);
        $stockItem->method('getManageStock')->willReturn(false);
        $this->stockRegistry->method('getStockItem')->willReturn($stockItem);

        $events = $this->formatter->format($product);

        $this->assertCount(1, $events);
        $prices = $events[0]['data']['prices'][''];
        $this->assertNotEmpty($prices, 'Grouped product should have price entries from children');
        // Minimum child final price is 25.0
        $this->assertEquals(25.0, $prices[0]['current_price']);
        // Minimum child regular price is 30.0
        $this->assertEquals(30.0, $prices[0]['regular_price']);
    }

    /**
     * A dynamic bundle has no price of its own: the bundle price model's
     * minimum is the cheapest configuration in base currency, on the
     * catalog's tax basis, and it is never quoted as reduced. Its pricing
     * framework amount is not used: its currency depends on the area.
     */
    public function testDynamicBundleUsesItsPriceModelMinimum(): void
    {
        $priceModel = $this->getMockBuilder(\Magento\Bundle\Model\Product\Price::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getTotalPrices'])
            ->getMock();
        // Catalog prices without tax here, so the minimum is asked without tax.
        $priceModel->method('getTotalPrices')->with($this->anything(), 'min', false, true)->willReturn(45.0);

        $product = $this->getMockBuilder(Product::class)
            ->disableOriginalConstructor()
            ->addMethods(['getDescription'])
            ->onlyMethods([
                'getId', 'getName', 'getSku', 'getPrice', 'getFinalPrice',
                'getTypeId', 'getTypeInstance', 'getProductUrl', 'getStatus',
                'isAvailable', 'getCategoryIds', 'getAttributeText', 'getAttributes',
                'getMediaGalleryImages', 'setStoreId', 'getTierPrices', 'getPriceModel',
                'getWebsiteIds',
            ])
            ->getMock();

        $product->method('getId')->willReturn(300);
        $product->method('getName')->willReturn('Bundle Product');
        $product->method('getSku')->willReturn('SKU-BUNDLE');
        $product->method('getPrice')->willReturn(0.0);
        $product->method('getFinalPrice')->willReturn(0.0);
        $product->method('getTypeId')->willReturn('bundle');
        $product->method('getPriceModel')->willReturn($priceModel);
        $product->method('getProductUrl')->willReturn('https://shop.test/product/SKU-BUNDLE');
        $product->method('getDescription')->willReturn('Bundle desc');
        $product->method('getStatus')->willReturn(1);
        $product->method('isAvailable')->willReturn(true);
        $product->method('getCategoryIds')->willReturn([]);
        $product->method('getAttributeText')->willReturn(null);
        $product->method('getAttributes')->willReturn([]);
        $product->method('getMediaGalleryImages')->willReturn(null);
        $product->method('setStoreId')->willReturnSelf();
        $product->method('getTierPrices')->willReturn([]);
        $product->method('getWebsiteIds')->willReturn(['1']);

        $this->productRepository->method('getById')->willReturn($product);

        $stockItem = $this->createMock(StockItemInterface::class);
        $stockItem->method('getIsInStock')->willReturn(true);
        $stockItem->method('getManageStock')->willReturn(false);
        $this->stockRegistry->method('getStockItem')->willReturn($stockItem);

        $events = $this->formatter->format($product);

        $this->assertCount(1, $events);
        $prices = $events[0]['data']['prices'][''];
        $this->assertNotEmpty($prices, 'Bundle product should have price entries from PriceInfo');
        $this->assertEquals(45.0, $prices[0]['current_price']);
        $this->assertArrayNotHasKey('regular_price', $prices[0]);
    }

    public function testConfigurableParentOutOfStockWithNoEnabledChildren(): void
    {
        // All children are disabled — no child events generated
        $child1 = $this->createSimpleProduct(101, 'Disabled Child', 'SKU-DC', 50.0, 50.0);
        // Override status to disabled
        $child1 = $this->getMockBuilder(Product::class)
            ->disableOriginalConstructor()
            ->addMethods(['getDescription'])
            ->onlyMethods([
                'getId', 'getName', 'getSku', 'getPrice', 'getFinalPrice',
                'getTypeId', 'getProductUrl', 'getStatus', 'isAvailable',
                'getCategoryIds', 'getAttributeText', 'getAttributes',
                'getMediaGalleryImages', 'setStoreId', 'getTierPrices',
            ])
            ->getMock();
        $child1->method('getId')->willReturn(101);
        $child1->method('getStatus')->willReturn(\Magento\Catalog\Model\Product\Attribute\Source\Status::STATUS_DISABLED);

        $configurableAttributes = [
            ['attribute_code' => 'color', 'label' => 'Color'],
        ];

        $typeInstance = $this->getMockBuilder(\Magento\ConfigurableProduct\Model\Product\Type\Configurable::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getUsedProducts', 'getConfigurableAttributesAsArray'])
            ->getMock();
        $typeInstance->method('getUsedProducts')->willReturn([$child1]);
        $typeInstance->method('getConfigurableAttributesAsArray')->willReturn($configurableAttributes);

        $parent = $this->getMockBuilder(Product::class)
            ->disableOriginalConstructor()
            ->addMethods(['getDescription'])
            ->onlyMethods([
                'getId', 'getName', 'getSku', 'getPrice', 'getFinalPrice',
                'getTypeId', 'getTypeInstance', 'getProductUrl', 'getStatus',
                'isAvailable', 'getCategoryIds', 'getAttributeText', 'getAttributes',
                'getMediaGalleryImages', 'setStoreId', 'getTierPrices', 'getWebsiteIds',
            ])
            ->getMock();

        $parent->method('getId')->willReturn(42);
        $parent->method('getName')->willReturn('Config Product');
        $parent->method('getSku')->willReturn('SKU-CONFIG');
        $parent->method('getPrice')->willReturn(50.0);
        $parent->method('getFinalPrice')->willReturn(50.0);
        $parent->method('getTypeId')->willReturn('configurable');
        $parent->method('getTypeInstance')->willReturn($typeInstance);
        $parent->method('getProductUrl')->willReturn('https://shop.test/product/SKU-CONFIG');
        $parent->method('getDescription')->willReturn('Desc');
        $parent->method('getStatus')->willReturn(1);
        $parent->method('isAvailable')->willReturn(true);
        $parent->method('getCategoryIds')->willReturn([]);
        $parent->method('getAttributeText')->willReturn(null);
        $parent->method('getAttributes')->willReturn([]);
        $parent->method('getMediaGalleryImages')->willReturn(null);
        $parent->method('setStoreId')->willReturnSelf();
        $parent->method('getTierPrices')->willReturn([]);
        $parent->method('getWebsiteIds')->willReturn(['1']);

        $this->productRepository->method('getById')->willReturn($parent);

        $events = $this->formatter->format($parent);

        // Only parent event (no enabled children)
        $this->assertCount(1, $events);
        $parentEvent = $events[0];
        $this->assertTrue($parentEvent['data']['is_parent']);
        $this->assertEquals(
            'out_of_stock',
            $parentEvent['data']['availability_statuses'][''],
            'Configurable parent with no enabled children should be out_of_stock'
        );
    }

    public function testProductNotAssignedToWebsiteReturnsEmpty(): void
    {
        $product = $this->createSimpleProduct(42, 'Test', 'SKU-42', 10.0, 10.0, ['2']);

        $events = $this->formatter->format($product);

        $this->assertEmpty($events, 'Product not assigned to enabled store view website should return empty');
    }

    public function testMinOrderQuantityIsEmittedPerChannel(): void
    {
        $product = $this->createSimpleProduct(42, 'Min-Qty Item', 'SKU-42', 10.0, 10.0);
        $this->productRepository->method('getById')->willReturn($product);

        $stockItem = $this->createMock(StockItemInterface::class);
        $stockItem->method('getIsInStock')->willReturn(true);
        $stockItem->method('getManageStock')->willReturn(false);
        $stockItem->method('getMinSaleQty')->willReturn(5.0);
        $this->stockRegistry->method('getStockItem')->willReturn($stockItem);

        $events = $this->formatter->format($product);

        $this->assertCount(1, $events);
        $this->assertArrayHasKey('min_order_quantities', $events[0]['data']);
        $this->assertSame(['' => 5], $events[0]['data']['min_order_quantities']);
    }

    public function testMinOrderQuantityDefaultsToOneWhenStockItemReturnsZero(): void
    {
        // PS hit a bug where minimal_quantity=0 broke cart math. Clamp >=1
        // matches PrestaShop's `$parentMinQty < 1 ? 1` guard.
        $product = $this->createSimpleProduct(42, 'Zero-Qty Item', 'SKU-42', 10.0, 10.0);
        $this->productRepository->method('getById')->willReturn($product);

        $stockItem = $this->createMock(StockItemInterface::class);
        $stockItem->method('getIsInStock')->willReturn(true);
        $stockItem->method('getManageStock')->willReturn(false);
        $stockItem->method('getMinSaleQty')->willReturn(0.0);
        $this->stockRegistry->method('getStockItem')->willReturn($stockItem);

        $events = $this->formatter->format($product);

        $this->assertSame(['' => 1], $events[0]['data']['min_order_quantities']);
    }

    public function testMaxOrderQuantityIsEmittedPerChannel(): void
    {
        $product = $this->createSimpleProduct(42, 'Max-Qty Item', 'SKU-42', 10.0, 10.0);
        $this->productRepository->method('getById')->willReturn($product);

        $stockItem = $this->createMock(StockItemInterface::class);
        $stockItem->method('getIsInStock')->willReturn(true);
        $stockItem->method('getManageStock')->willReturn(false);
        $stockItem->method('getMaxSaleQty')->willReturn(8.0);
        $this->stockRegistry->method('getStockItem')->willReturn($stockItem);

        $events = $this->formatter->format($product);

        $this->assertCount(1, $events);
        $data = $events[0]['data'];
        $this->assertArrayHasKey('max_order_quantities', $data);
        $this->assertSame(['' => 8], $data['max_order_quantities']);

        // Product-level scalars travel alongside the per-channel dicts.
        $this->assertTrue($data['available_for_order']);
        $this->assertNull($data['condition']);
        $this->assertFalse($data['is_virtual']);
    }

    public function testMaxOrderQuantityIsNullWhenStockItemReturnsZeroOrLess(): void
    {
        // max_sale_qty <= 0 means "no limit" — emit null, not 0.
        $product = $this->createSimpleProduct(42, 'No-Cap Item', 'SKU-42', 10.0, 10.0);
        $this->productRepository->method('getById')->willReturn($product);

        $stockItem = $this->createMock(StockItemInterface::class);
        $stockItem->method('getIsInStock')->willReturn(true);
        $stockItem->method('getManageStock')->willReturn(false);
        $stockItem->method('getMaxSaleQty')->willReturn(0.0);
        $this->stockRegistry->method('getStockItem')->willReturn($stockItem);

        $events = $this->formatter->format($product);

        $this->assertSame(['' => null], $events[0]['data']['max_order_quantities']);
    }

    public function testIsVirtualTrueForDownloadableProduct(): void
    {
        $product = $this->createSimpleProduct(42, 'E-Book', 'SKU-42', 10.0, 10.0);
        // Override the type to downloadable for this product.
        $product = $this->getMockBuilder(Product::class)
            ->disableOriginalConstructor()
            ->addMethods(['getDescription'])
            ->onlyMethods([
                'getId', 'getName', 'getSku', 'getPrice', 'getFinalPrice',
                'getTypeId', 'getProductUrl', 'getStatus', 'isAvailable',
                'getCategoryIds', 'getAttributeText', 'getAttributes',
                'getMediaGalleryImages', 'setStoreId', 'getTierPrices',
                'getWebsiteIds', 'getVisibility', 'getData',
            ])
            ->getMock();
        $product->method('getId')->willReturn(42);
        $product->method('getName')->willReturn('E-Book');
        $product->method('getSku')->willReturn('SKU-42');
        $product->method('getPrice')->willReturn(10.0);
        $product->method('getFinalPrice')->willReturn(10.0);
        $product->method('getTypeId')->willReturn('downloadable');
        $product->method('getProductUrl')->willReturn('https://shop.test/product/SKU-42');
        $product->method('getDescription')->willReturn('<p>Digital download</p>');
        $product->method('getStatus')->willReturn(1);
        $product->method('getVisibility')->willReturn(4);
        $product->method('getData')->willReturn(null);
        $product->method('isAvailable')->willReturn(true);
        $product->method('getCategoryIds')->willReturn([]);
        $product->method('getAttributeText')->willReturn(null);
        $product->method('getAttributes')->willReturn([]);
        $product->method('getMediaGalleryImages')->willReturn(null);
        $product->method('setStoreId')->willReturnSelf();
        $product->method('getTierPrices')->willReturn([]);
        $product->method('getWebsiteIds')->willReturn(['1']);

        $this->productRepository->method('getById')->willReturn($product);

        $stockItem = $this->createMock(StockItemInterface::class);
        $stockItem->method('getIsInStock')->willReturn(true);
        $stockItem->method('getManageStock')->willReturn(false);
        $this->stockRegistry->method('getStockItem')->willReturn($stockItem);

        $events = $this->formatter->format($product);

        $this->assertTrue($events[0]['data']['is_virtual']);
    }

    /**
     * A standalone product that is "Not Visible Individually" is not sent:
     * the full sync does not list it, so a live save that sent it would be
     * deleted again by the next full sync's reconciliation (and re-added by
     * the next save). The empty result makes the live path send a delete.
     */
    public function testNotVisibleIndividuallyStandaloneProductIsNotSent(): void
    {
        $notVisible = \Magento\Catalog\Model\Product\Visibility::VISIBILITY_NOT_VISIBLE;
        $product = $this->createSimpleProduct(42, 'Hidden Item', 'SKU-42', 10.0, 10.0, visibility: $notVisible);
        $this->productRepository->method('getById')->willReturn($product);
        $this->stubUnmanagedStock();

        $this->assertSame([], $this->formatter->format($product));
        $this->assertSame(0, $this->formatter->getFormatErrorCount());
    }

    /**
     * Visibility is per store view: a product hidden in one store view is sent
     * with the store views that show it, and a product made visible again is
     * sent again.
     */
    public function testProductIsSentOnlyForTheStoreViewsThatShowIt(): void
    {
        $config = $this->createMock(Config::class);
        $config->method('getEnabledStoreViewIds')->willReturn([1, 2]);
        $config->method('getLanguageCode')->willReturnCallback(fn (int $storeId) => $storeId === 1 ? 'en-us' : 'de-de');
        $config->method('getChannel')->willReturn('');
        $formatter = new ProductFormatter(
            $config,
            $this->storeManager,
            $this->stockRegistry,
            $this->emulation,
            $this->categoryCollectionFactory,
            $this->logger,
            $this->productRepository,
            $this->taxHelper,
            $this->configurableType,
            storefrontUrl: $this->storefrontUrl,
        );

        $notVisible = \Magento\Catalog\Model\Product\Visibility::VISIBILITY_NOT_VISIBLE;
        $visible = $this->createSimpleProduct(42, 'Item', 'SKU-42', 10.0, 10.0);
        $hidden = $this->createSimpleProduct(42, 'Item', 'SKU-42', 10.0, 10.0, visibility: $notVisible);
        $hiddenIn = [2];
        $this->productRepository->method('getById')->willReturnCallback(
            function ($id, $edit = false, $storeId = null) use ($visible, $hidden, &$hiddenIn) {
                return in_array($storeId, $hiddenIn, true) ? $hidden : $visible;
            }
        );
        $this->stubUnmanagedStock();

        $events = $formatter->format($visible);
        $this->assertSame(['en-us'], array_keys($events[0]['data']['names']['']));

        $hiddenIn = [1, 2];
        $this->assertSame([], $formatter->format($visible));

        $hiddenIn = [];
        $events = $formatter->format($visible);
        $this->assertSame(['en-us', 'de-de'], array_keys($events[0]['data']['names']['']));
    }

    // --- formatAvailability() — lightweight stock/availability events ---

    public function testFormatAvailabilitySimpleProductPayloadShape(): void
    {
        // Same channel-key logic as format() (getStoreViewMap + getChannel),
        // but a type-agnostic payload with only identification_number, sku,
        // availability_statuses and stock_quantities — no names/prices/etc.
        $product = $this->createSimpleProduct(42, 'Test', 'SKU-42', 10.0, 10.0);

        $stockItem = $this->createMock(StockItemInterface::class);
        $stockItem->method('getIsInStock')->willReturn(true);
        $stockItem->method('getManageStock')->willReturn(true);
        $stockItem->method('getQty')->willReturn(7);
        $this->stockRegistry->method('getStockItem')->willReturn($stockItem);

        $events = $this->formatter->formatAvailability($product);

        $this->assertCount(1, $events);
        $event = $events[0];
        $this->assertEquals('product.availability', $event['type']);

        $data = $event['data'];
        // Type-agnostic payload: exactly these four keys, nothing else.
        $this->assertSame(
            ['identification_number', 'sku', 'availability_statuses', 'stock_quantities'],
            array_keys($data)
        );
        $this->assertEquals('product-42', $data['identification_number']);
        $this->assertEquals('SKU-42', $data['sku']);

        // Per-channel keys match the full format() output (default channel '').
        $this->assertSame([''], array_keys($data['availability_statuses']));
        $this->assertSame([''], array_keys($data['stock_quantities']));
        $this->assertEquals('available', $data['availability_statuses']['']);
        $this->assertSame(7, $data['stock_quantities']['']);
        $this->assertIsInt($data['stock_quantities']['']);
    }

    public function testFormatAvailabilityChannelKeysMatchFullFormat(): void
    {
        // The contract: lightweight availability must use the SAME per-channel
        // keys that the full product event uses, so a lightweight update
        // overwrites the same fields. Drive both off a custom channel.
        $config = $this->createMock(Config::class);
        $config->method('getEnabledStoreViewIds')->willReturn([1]);
        $config->method('getLanguageCode')->willReturn('en-us');
        $config->method('getChannel')->willReturn('b2b');
        $config->method('getBrandAttribute')->willReturn('');

        $formatter = new ProductFormatter(
            $config,
            $this->storeManager,
            $this->stockRegistry,
            $this->emulation,
            $this->categoryCollectionFactory,
            $this->logger,
            $this->productRepository,
            $this->taxHelper,
            $this->configurableType,
            storefrontUrl: $this->storefrontUrl,
        );

        $product = $this->createSimpleProduct(42, 'Test', 'SKU-42', 10.0, 10.0);
        $this->productRepository->method('getById')->willReturn($product);

        $stockItem = $this->createMock(StockItemInterface::class);
        $stockItem->method('getIsInStock')->willReturn(true);
        $stockItem->method('getManageStock')->willReturn(true);
        $stockItem->method('getQty')->willReturn(7);
        $this->stockRegistry->method('getStockItem')->willReturn($stockItem);

        $full = $formatter->format($product);
        $availability = $formatter->formatAvailability($product);

        $this->assertEquals(
            array_keys($full[0]['data']['availability_statuses']),
            array_keys($availability[0]['data']['availability_statuses']),
            'Lightweight availability keys must match the full event keys'
        );
        $this->assertEquals(['b2b'], array_keys($availability[0]['data']['availability_statuses']));
        $this->assertEquals('available', $availability[0]['data']['availability_statuses']['b2b']);
    }

    public function testFormatAvailabilityOutOfStockStatus(): void
    {
        $product = $this->createSimpleProduct(42, 'Test', 'SKU-42', 10.0, 10.0);

        $stockItem = $this->createMock(StockItemInterface::class);
        $stockItem->method('getIsInStock')->willReturn(false);
        $stockItem->method('getManageStock')->willReturn(true);
        $stockItem->method('getQty')->willReturn(0);
        $stockItem->method('getBackorders')->willReturn(0);
        $this->stockRegistry->method('getStockItem')->willReturn($stockItem);

        $events = $this->formatter->formatAvailability($product);

        $this->assertEquals('out_of_stock', $events[0]['data']['availability_statuses']['']);
        $this->assertSame(0, $events[0]['data']['stock_quantities']['']);
    }

    public function testFormatAvailabilityBackorderStatus(): void
    {
        $product = $this->createSimpleProduct(42, 'Test', 'SKU-42', 10.0, 10.0);

        $stockItem = $this->createMock(StockItemInterface::class);
        $stockItem->method('getIsInStock')->willReturn(true);
        $stockItem->method('getManageStock')->willReturn(true);
        $stockItem->method('getQty')->willReturn(0);
        $stockItem->method('getBackorders')->willReturn(1);
        $this->stockRegistry->method('getStockItem')->willReturn($stockItem);

        $events = $this->formatter->formatAvailability($product);

        $this->assertEquals('backorder', $events[0]['data']['availability_statuses']['']);
    }

    public function testFormatAvailabilityUnmanagedStockQuantityIsNull(): void
    {
        // When stock isn't managed, Magento can't report a count — quantity must
        // be null (not 0), so the lightweight event matches what format() emits.
        $product = $this->createSimpleProduct(42, 'Test', 'SKU-42', 10.0, 10.0);

        $stockItem = $this->createMock(StockItemInterface::class);
        $stockItem->method('getIsInStock')->willReturn(true);
        $stockItem->method('getManageStock')->willReturn(false);
        $this->stockRegistry->method('getStockItem')->willReturn($stockItem);

        $events = $this->formatter->formatAvailability($product);

        $this->assertEquals('available', $events[0]['data']['availability_statuses']['']);
        $this->assertNull($events[0]['data']['stock_quantities']['']);
    }

    public function testFormatAvailabilityProductNotOnWebsiteReturnsEmpty(): void
    {
        $product = $this->createSimpleProduct(42, 'Test', 'SKU-42', 10.0, 10.0, ['2']);

        $this->assertEmpty($this->formatter->formatAvailability($product));
    }

    // --- bundle and grouped: availability from isSalable(), no quantity ---

    /**
     * @dataProvider compositeTypes
     */
    public function testASalableCompositeIsAvailableWithoutAQuantityWhateverItsStockItemSays(string $type): void
    {
        // Magento keeps qty 0 with managed stock on a bundle or grouped
        // product, and MSI has no salable quantity for it: that is not
        // "out of stock" while the storefront sells it.
        $stockItem = $this->createMock(StockItemInterface::class);
        $stockItem->method('getIsInStock')->willReturn(true);
        $stockItem->method('getManageStock')->willReturn(true);
        $stockItem->method('getQty')->willReturn(0);
        $stockItem->method('getBackorders')->willReturn(0);
        $this->stockRegistry->method('getStockItem')->willReturn($stockItem);
        $formatter = $this->formatterWithSalableQty([]);

        $events = $formatter->formatAvailability($this->compositeProduct(60, $type, true, true));

        $this->assertSame('available', $events[0]['data']['availability_statuses']['']);
        $this->assertNull($events[0]['data']['stock_quantities']['']);
    }

    /**
     * @dataProvider compositeTypes
     */
    public function testAnUnsalableCompositeIsOutOfStockWithoutAQuantity(string $type): void
    {
        $formatter = $this->formatterWithSalableQty([['qty' => 5]]);

        $events = $formatter->formatAvailability($this->compositeProduct(61, $type, true, false));

        $this->assertSame('out_of_stock', $events[0]['data']['availability_statuses']['']);
        $this->assertNull($events[0]['data']['stock_quantities']['']);
    }

    public function testACompositeLoadedWithoutItsStockStatusReadsTheIndexedStatus(): void
    {
        // Without is_salable data, isSalable() only checks the status, so the
        // indexed stock status decides.
        $this->stockRegistry->method('getProductStockStatus')->with(62)->willReturn(0);

        $events = $this->formatter->formatAvailability($this->compositeProduct(62, 'bundle', false, true));

        $this->assertSame('out_of_stock', $events[0]['data']['availability_statuses']['']);
    }

    public function testACompositeInTheFullEventIsAvailableWithoutAQuantity(): void
    {
        $product = $this->compositeProduct(63, 'grouped', true, true);
        $this->productRepository->method('getById')->willReturn($product);

        $events = $this->formatter->format($product);

        $this->assertSame('available', $events[0]['data']['availability_statuses']['']);
        $this->assertNull($events[0]['data']['stock_quantities']['']);
    }

    public static function compositeTypes(): array
    {
        return ['bundle' => ['bundle'], 'grouped' => ['grouped']];
    }

    private function compositeProduct(int $id, string $type, bool $hasSalableData, bool $salable): Product&MockObject
    {
        $composite = $this->getMockBuilder(Product::class)
            ->disableOriginalConstructor()
            ->addMethods(['getDescription'])
            ->onlyMethods([
                'getId', 'getName', 'getSku', 'getPrice', 'getFinalPrice',
                'getTypeId', 'getProductUrl', 'getStatus', 'isAvailable',
                'getCategoryIds', 'getAttributeText', 'getAttributes',
                'getMediaGalleryImages', 'setStoreId', 'getTierPrices',
                'getWebsiteIds', 'getVisibility', 'getData', 'hasData', 'isSalable',
            ])
            ->getMock();
        $composite->method('getId')->willReturn($id);
        $composite->method('getName')->willReturn('Composite');
        $composite->method('getSku')->willReturn('SKU-' . $id);
        $composite->method('getPrice')->willReturn(10.0);
        $composite->method('getFinalPrice')->willReturn(10.0);
        $composite->method('getProductUrl')->willReturn('https://shop.test/product/SKU-' . $id);
        $composite->method('getDescription')->willReturn('<p>A test product</p>');
        $composite->method('getStatus')->willReturn(1);
        $composite->method('getVisibility')->willReturn(4);
        $composite->method('getData')->willReturn(null);
        $composite->method('isAvailable')->willReturn(true);
        $composite->method('getCategoryIds')->willReturn([]);
        $composite->method('getAttributeText')->willReturn(null);
        $composite->method('getAttributes')->willReturn([]);
        $composite->method('getMediaGalleryImages')->willReturn(null);
        $composite->method('getTierPrices')->willReturn([]);
        $composite->method('getWebsiteIds')->willReturn(['1']);
        $composite->method('setStoreId')->willReturnSelf();
        $composite->method('getTypeId')->willReturn($type);
        $composite->method('hasData')->willReturnCallback(fn ($key) => $key === 'is_salable' && $hasSalableData);
        $composite->method('isSalable')->willReturn($salable);

        return $composite;
    }

    private function formatterWithSalableQty(array $salableData): ProductFormatter
    {
        return new ProductFormatter(
            $this->config,
            $this->storeManager,
            $this->stockRegistry,
            $this->emulation,
            $this->categoryCollectionFactory,
            $this->logger,
            $this->productRepository,
            $this->taxHelper,
            $this->configurableType,
            $this->createSalableQtyService($salableData),
            storefrontUrl: $this->storefrontUrl,
        );
    }

    // --- formatAvailability() — configurable products ---

    public function testFormatAvailabilityConfigurableAggregatesParentAndChildren(): void
    {
        // Child 1 in stock (qty 5), child 2 out of stock. Parent should
        // aggregate to "available" (any enabled child available) with a null
        // stock quantity, and each child emits its own variation-{id} event
        // carrying its own per-channel stock.
        $child1 = $this->createConfigurableChildMock(101, 'SKU-C1');
        $child2 = $this->createConfigurableChildMock(102, 'SKU-C2');

        $typeInstance = $this->getMockBuilder(\Magento\ConfigurableProduct\Model\Product\Type\Configurable::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getUsedProducts'])
            ->getMock();
        $typeInstance->method('getUsedProducts')->willReturn([$child1, $child2]);

        $parent = $this->createConfigurableParentMock(42, 'SKU-CONFIG', $typeInstance);

        // Stock read per child via getStockItem($child->getId()): child 101 in
        // stock (qty 5), child 102 out of stock (qty 0).
        $this->stockRegistry->method('getStockItem')->willReturnCallback(
            function (int $productId) {
                $stockItem = $this->createMock(StockItemInterface::class);
                $inStock = ($productId === 101);
                $stockItem->method('getIsInStock')->willReturn($inStock);
                $stockItem->method('getManageStock')->willReturn(true);
                $stockItem->method('getQty')->willReturn($inStock ? 5 : 0);
                $stockItem->method('getBackorders')->willReturn(0);
                return $stockItem;
            }
        );

        $events = $this->formatter->formatAvailability($parent);

        // 1 parent + 2 children
        $this->assertCount(3, $events);

        // Parent event first
        $parentEvent = $events[0];
        $this->assertEquals('product.availability', $parentEvent['type']);
        $this->assertEquals('product-42', $parentEvent['data']['identification_number']);
        $this->assertEquals('SKU-CONFIG', $parentEvent['data']['sku']);
        $this->assertEquals(
            'available',
            $parentEvent['data']['availability_statuses'][''],
            'Parent is available when any enabled child is available'
        );
        // Parent stock is derived, not stored — always null.
        $this->assertNull($parentEvent['data']['stock_quantities']['']);

        // Index children by identification_number for order-independent asserts.
        $byId = [];
        foreach (array_slice($events, 1) as $childEvent) {
            $byId[$childEvent['data']['identification_number']] = $childEvent['data'];
        }

        $this->assertArrayHasKey('variation-101', $byId);
        $this->assertArrayHasKey('variation-102', $byId);

        $this->assertEquals('SKU-C1', $byId['variation-101']['sku']);
        $this->assertEquals('available', $byId['variation-101']['availability_statuses']['']);
        $this->assertSame(5, $byId['variation-101']['stock_quantities']['']);

        $this->assertEquals('SKU-C2', $byId['variation-102']['sku']);
        $this->assertEquals('out_of_stock', $byId['variation-102']['availability_statuses']['']);
        $this->assertSame(0, $byId['variation-102']['stock_quantities']['']);
    }

    public function testFormatAvailabilityConfigurableParentBackorderChildReportsBackorder(): void
    {
        // A backorder-only child surfaces the parent as 'backorder' — still
        // sellable, but more accurate than 'available'. Matches the three-state
        // aggregation in formatConfigurable() and the PrestaShop / WooCommerce
        // reference, so all integrations label a backorder-only configurable
        // product the same way.
        $child = $this->createConfigurableChildMock(101, 'SKU-C1');

        $typeInstance = $this->getMockBuilder(\Magento\ConfigurableProduct\Model\Product\Type\Configurable::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getUsedProducts'])
            ->getMock();
        $typeInstance->method('getUsedProducts')->willReturn([$child]);

        $parent = $this->createConfigurableParentMock(42, 'SKU-CONFIG', $typeInstance);

        $stockItem = $this->createMock(StockItemInterface::class);
        $stockItem->method('getIsInStock')->willReturn(true);
        $stockItem->method('getManageStock')->willReturn(true);
        $stockItem->method('getQty')->willReturn(0);
        $stockItem->method('getBackorders')->willReturn(1);
        $this->stockRegistry->method('getStockItem')->willReturn($stockItem);

        $events = $this->formatter->formatAvailability($parent);

        $this->assertCount(2, $events);
        $this->assertEquals('backorder', $events[0]['data']['availability_statuses']['']);
        $this->assertEquals('backorder', $events[1]['data']['availability_statuses']['']);
    }

    public function testFormatAvailabilityConfigurableUntrackedChildQuantityIsNull(): void
    {
        // Unmanaged child stock → quantity null even on the lightweight path.
        $child = $this->createConfigurableChildMock(101, 'SKU-C1');

        $typeInstance = $this->getMockBuilder(\Magento\ConfigurableProduct\Model\Product\Type\Configurable::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getUsedProducts'])
            ->getMock();
        $typeInstance->method('getUsedProducts')->willReturn([$child]);

        $parent = $this->createConfigurableParentMock(42, 'SKU-CONFIG', $typeInstance);

        $stockItem = $this->createMock(StockItemInterface::class);
        $stockItem->method('getIsInStock')->willReturn(true);
        $stockItem->method('getManageStock')->willReturn(false);
        $this->stockRegistry->method('getStockItem')->willReturn($stockItem);

        $events = $this->formatter->formatAvailability($parent);

        $childEvent = $events[1];
        $this->assertEquals('variation-101', $childEvent['data']['identification_number']);
        $this->assertEquals('available', $childEvent['data']['availability_statuses']['']);
        $this->assertNull($childEvent['data']['stock_quantities']['']);
    }

    public function testFormatAvailabilityConfigurableSkipsDisabledChildAndParentOutOfStock(): void
    {
        // Only child is disabled → no variation event, and parent aggregates to
        // out_of_stock (no enabled children).
        $child = $this->createConfigurableChildMock(101, 'SKU-DC', Status::STATUS_DISABLED);

        $typeInstance = $this->getMockBuilder(\Magento\ConfigurableProduct\Model\Product\Type\Configurable::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getUsedProducts'])
            ->getMock();
        $typeInstance->method('getUsedProducts')->willReturn([$child]);

        $parent = $this->createConfigurableParentMock(42, 'SKU-CONFIG', $typeInstance);

        $events = $this->formatter->formatAvailability($parent);

        // Only the parent event — disabled child is skipped.
        $this->assertCount(1, $events);
        $this->assertEquals('product-42', $events[0]['data']['identification_number']);
        $this->assertEquals('out_of_stock', $events[0]['data']['availability_statuses']['']);
        $this->assertNull($events[0]['data']['stock_quantities']['']);
    }

    /**
     * Minimal enabled configurable child for the lightweight availability path.
     * Only getId / getSku / getStatus are read (stock comes from the registry).
     */
    private function createConfigurableChildMock(int $id, string $sku, int $status = Status::STATUS_ENABLED): Product&MockObject
    {
        $child = $this->getMockBuilder(Product::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getId', 'getSku', 'getStatus'])
            ->getMock();
        $child->method('getId')->willReturn($id);
        $child->method('getSku')->willReturn($sku);
        $child->method('getStatus')->willReturn($status);

        return $child;
    }

    /**
     * Minimal configurable parent for the lightweight availability path. Only
     * getId / getSku / getTypeId / getTypeInstance / getWebsiteIds are read.
     */
    private function createConfigurableParentMock(int $id, string $sku, MockObject $typeInstance): Product&MockObject
    {
        $parent = $this->getMockBuilder(Product::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getId', 'getSku', 'getTypeId', 'getTypeInstance', 'getWebsiteIds'])
            ->getMock();
        $parent->method('getId')->willReturn($id);
        $parent->method('getSku')->willReturn($sku);
        $parent->method('getTypeId')->willReturn('configurable');
        $parent->method('getTypeInstance')->willReturn($typeInstance);
        $parent->method('getWebsiteIds')->willReturn(['1']);

        return $parent;
    }

    public function testTextSpecsAreSentNextToOptionSpecsWhichKeepTheirValue(): void
    {
        $specs = $this->specsOf(
            [
                $this->attribute('pipe', 'text', 'Pipe size'),
                $this->attribute('poles', 'text', 'Poles'),
                $this->attribute('inverter', 'boolean', 'Inverter', ['source_model' => 'Boolean']),
                $this->attribute('refrigerant', 'select', 'Refrigerant'),
                $this->attribute('links', 'multiselect', 'Connectivity'),
                $this->attribute('origin', 'text', 'Origin', ['source_model' => 'Countries']),
            ],
            ['pipe' => ' DN 50 ', 'poles' => '0', 'inverter' => '0', 'refrigerant' => '12', 'links' => '7,9', 'origin' => 'BG'],
            ['inverter' => 'No', 'refrigerant' => 'R32', 'links' => ['Wi-Fi', 'Modbus'], 'origin' => 'Bulgaria'],
        );

        ksort($specs);
        $this->assertSame([
            'Connectivity' => 'Wi-Fi, Modbus',
            'Inverter' => 'No',
            'Origin' => 'Bulgaria',
            'Pipe size' => 'DN 50',
            'Poles' => '0',
            'Refrigerant' => 'R32',
        ], $specs);
    }

    /** A dropdown sends its option's label, a text attribute its own value. */
    public function testBrandIsReadFromADropdownOrATextAttribute(): void
    {
        $brands = ['maker' => ['select', '12'], 'maker_text' => ['text', 'Acme & Söhne'], 'unset' => ['text', null]];
        $sent = [];
        foreach ($brands as $code => [$input, $value]) {
            $resource = $this->createMock(ProductResource::class);
            $resource->method('getAttribute')->with($code)->willReturn($this->attribute($code, $input, 'Brand'));
            $product = $this->createSimpleProduct(42, 'Pump', 'SKU-42', 10.0, 10.0,
                data: [$code => $value], optionTexts: ['maker' => 'Acme']);
            $product->method('getResource')->willReturn($resource);

            $this->setUp();
            $this->config->method('getBrandAttribute')->willReturn($code);
            $this->productRepository->method('getById')->willReturn($product);
            $this->stubUnmanagedStock();
            $sent[$code] = $this->formatter->format($product)[0]['data']['brands'][''] ?? null;
        }

        $this->assertSame(['maker' => 'Acme', 'maker_text' => 'Acme & Söhne', 'unset' => null], $sent);
    }

    public function testHiddenSkippedAndEmptySpecsAreNotSent(): void
    {
        $specs = $this->specsOf(
            [
                $this->attribute('voltage', 'text', 'Voltage'),
                $this->attribute('supplier_note', 'text', 'Supplier note', ['is_visible_on_front' => 0]),
                $this->attribute('short_description', 'textarea', 'Short Description'),
                $this->attribute('unset', 'text', 'Unset'),
                $this->attribute('empty', 'text', 'Empty'),
                $this->attribute('spaces', 'text', 'Spaces'),
                $this->attribute('blank_html', 'textarea', 'Blank HTML'),
                $this->attribute('no_date', 'date', 'No date', ['frontend_model' => 'Datetime']),
            ],
            [
                'voltage' => '230 V',
                'supplier_note' => 'Buy at 12 EUR',
                'short_description' => 'Short',
                'empty' => '',
                'spaces' => "  \n ",
                'blank_html' => "<p>&nbsp;</p>\n<style>p{color:red}</style>",
            ],
        );

        $this->assertSame(['Voltage' => '230 V'], $specs);
    }

    /**
     * The README's way to hide prices from guests empties `prices`; a price
     * sent as a spec would go around it. Images are paths, not specs.
     */
    public function testPriceAndImageAttributesAreNotSent(): void
    {
        $specs = $this->specsOf(
            [
                $this->attribute('voltage', 'text', 'Voltage'),
                $this->attribute('cost', 'price', 'Cost', ['backend_type' => 'decimal']),
                $this->attribute('diagram', 'media_image', 'Diagram'),
            ],
            ['voltage' => '230 V', 'cost' => '12.500000', 'diagram' => '/d/i/diagram.png'],
        );

        $this->assertSame(['Voltage' => '230 V'], $specs);
    }

    /**
     * @dataProvider specTexts
     */
    public function testSpecTextReadsAsPlainText(string $value, string $expected): void
    {
        $specs = $this->specsOf([$this->attribute('info', 'textarea', 'Info')], ['info' => $value]);

        $this->assertSame(['Info' => $expected], $specs);
    }

    public static function specTexts(): array
    {
        return [
            'link' => [
                '<p>See the <a class="pdf" href="https://cdn.test/m.pdf?a=1&amp;b=2" target="_blank"><b>manual</b></a>.</p>',
                'See the manual (https://cdn.test/m.pdf?a=1&b=2).',
            ],
            'link on its own address' => [
                "<a href='https://cdn.test/m.pdf'>https://cdn.test/m.pdf</a>",
                'https://cdn.test/m.pdf',
            ],
            'link around an image' => [
                '<a href="https://cdn.test/m.pdf"><img src="pdf.png" alt=""></a>',
                'https://cdn.test/m.pdf',
            ],
            'link from the site root' => ['<a href="/media/m.pdf">Manual</a>', 'Manual (https://shop.test/media/m.pdf)'],
            'link address on its own line' => ["<a href=\"\n/media/m.pdf\n\">Manual</a>", 'Manual (https://shop.test/media/m.pdf)'],
            'relative link' => ['<a href="media/m.pdf">Manual</a>', 'Manual (https://shop.test/b2b/media/m.pdf)'],
            'link without a scheme' => ['<a href="//cdn.test/m.pdf">Manual</a>', 'Manual (https://cdn.test/m.pdf)'],
            'link relative to the page' => ['<a href="../../media/m.pdf">Manual</a>', 'Manual (https://shop.test/b2b/media/m.pdf)'],
            'link to no page' => [
                '<a href="#specs">Specs</a>, <a href="JavaScript:void(0)">open</a>, <a href="data:application/pdf;base64,AAAA">data</a>',
                'Specs, open, data',
            ],
            'mail link' => ['<a href="mailto:help@shop.test">Ask us</a>', 'Ask us (mailto:help@shop.test)'],
            'link to the admin' => [
                '<a href="/admin_3k05m86/catalog/">Edit</a>, <a href="https://shop.test/b2b/admin_3k05m86/">list</a>',
                'Edit, list',
            ],
            'hidden link to the admin' => ['<a href="&#47;admin_3k05m86/catalog/">Edit</a>', 'Edit'],
            'link to the admin on its own address' => [
                'Seals <a href="https://shop.test/admin_3k05m86/x">https://shop.test/admin_3k05m86/x</a>',
                'Seals',
            ],
            'folder named like the admin path on another site' => [
                '<a href="https://vendor.test/admin_3k05m86/guide.pdf">Guide</a>',
                'Guide (https://vendor.test/admin_3k05m86/guide.pdf)',
            ],
            'more than in a quoted attribute' => [
                '<p title="a > b">See <a title="Size > 40" href="/x.html">the <b class=\'>\'>sizes</b></a></p>',
                'See the sizes (https://shop.test/x.html)',
            ],
            'stray quote in a tag' => ['<p class=a">5" or <a title=5" href="/x.html">6"</a> pipe</p>', '5" or 6" (https://shop.test/x.html) pipe'],
            'link that is never closed' => [
                '<p><a href="/a.html">Seals, <a href="/b.html">rings</a> and <a href="/c.html">hoses</p>',
                'Seals, rings (https://shop.test/b.html) and hoses',
            ],
            'text with an invalid byte' => ["230\xB0 V", '230? V'],
            'plain address' => ['https://cdn.test/m.pdf', 'https://cdn.test/m.pdf'],
            'rows and lines' => [
                "<table><tr><td>Voltage</td><td>230&nbsp;V</td></tr>\r\n<tr><td>CO<sub>2</sub></td><td>5&deg;</td></tr></table>A<br/>B",
                "Voltage 230 V\nCO2 5°\nA\nB",
            ],
            'less than is not a tag' => ['Noise <40 dB, flow < 5 & > 2', 'Noise <40 dB, flow < 5 & > 2'],
        ];
    }

    /**
     * Magento's own pages may answer nowhere when a Storefront base URL is set.
     *
     * @dataProvider specLinksOnAnotherStorefront
     */
    public function testSpecLinksFollowTheStorefrontBaseUrl(string $href, string $expected): void
    {
        $this->storefrontUrl = $this->makeStorefrontUrl(
            fn (Product $product) => $product->getProductUrl(),
            storefrontBase: 'https://www.front.test'
        );

        $specs = $this->specsOf(
            [$this->attribute('info', 'textarea', 'Info')],
            ['info' => '<a href="' . $href . '">Info</a>'],
            formatter: $this->formatterWith(),
        );

        $this->assertSame(['Info' => $expected], $specs);
    }

    public static function specLinksOnAnotherStorefront(): array
    {
        return [
            'page from the site root' => ['/b2b/pump.html', 'Info (https://www.front.test/pump.html)'],
            'relative page' => ['pump.html?a=1&amp;b=2', 'Info (https://www.front.test/pump.html?a=1&b=2)'],
            'absolute page from before HTTPS' => ['http://shop.test/b2b/pump.html', 'Info (https://www.front.test/pump.html)'],
            'absolute page' => ['https://shop.test/b2b/pump.html', 'Info (https://www.front.test/pump.html)'],
            'media from the site root' => ['/b2b/media/m.pdf', 'Info (https://shop.test/b2b/media/m.pdf)'],
            'media at the host root' => ['/media/m.pdf', 'Info (https://shop.test/media/m.pdf)'],
            'relative media' => ['pub/media/m.pdf', 'Info (https://shop.test/b2b/pub/media/m.pdf)'],
            'absolute media' => ['https://shop.test/b2b/media/m.pdf', 'Info (https://shop.test/b2b/media/m.pdf)'],
            'another site' => ['https://shop.test.example/pump.html', 'Info (https://shop.test.example/pump.html)'],
            'admin' => ['/admin_3k05m86/catalog/', 'Info'],
            'route only Magento serves' => ['/b2b/catalog/product/view/id/7/', 'Info'],
        ];
    }

    public function testDescriptionLinksFollowTheStorefrontBaseUrl(): void
    {
        $html = '<p>See <a href="/b2b/pump.html">the pump</a> and <a href="media/m.pdf">its manual</a>.</p>';
        $product = $this->createSimpleProduct(42, 'Pump', 'SKU-42', 10.0, 10.0, description: $html);
        $this->productRepository->method('getById')->willReturn($product);
        $this->stubUnmanagedStock();
        $sent = fn (): string => $this->formatterWith()->format($product)[0]['data']['descriptions']['']['en-us'];

        $this->assertSame($html, $sent());

        $this->storefrontUrl = $this->makeStorefrontUrl(
            fn (Product $product) => $product->getProductUrl(),
            storefrontBase: 'https://www.front.test'
        );
        $this->assertSame(
            '<p>See <a href="https://www.front.test/pump.html">the pump</a>'
            . ' and <a href="https://shop.test/b2b/media/m.pdf">its manual</a>.</p>',
            $sent()
        );
    }

    public function testLongSpecTextIsCutAtAWord(): void
    {
        $specs = $this->specsOf(
            [
                $this->attribute('fits', 'textarea', 'Fits'),
                $this->attribute('care', 'textarea', 'Care'),
                $this->attribute('notes', 'textarea', 'Notes'),
            ],
            [
                'fits' => str_repeat('ж', 2000),
                'care' => str_repeat('ж', 1990) . ' https://cdn.test/manual.pdf',
                'notes' => '注 ' . str_repeat('意', 2500),
            ],
        );

        $this->assertSame([
            'Fits' => str_repeat('ж', 2000),
            'Care' => str_repeat('ж', 1990) . '…',
            'Notes' => '注 ' . str_repeat('意', 1998) . '…',
        ], $specs);
    }

    /** A pattern that goes back takes seconds for 5,000 open links, and gives up on more. */
    public function testHugeAndBrokenLinksAreReadQuickly(): void
    {
        $start = microtime(true);
        $specs = $this->specsOf(
            [
                $this->attribute('open', 'textarea', 'Open'),
                $this->attribute('cut', 'textarea', 'Cut'),
                $this->attribute('long', 'textarea', 'Long'),
            ],
            [
                'open' => str_repeat('<a href="/x.html">seal ', 20000),
                'cut' => 'Seals ' . str_repeat('<a href="/x.html ', 20000),
                'long' => '<a href="/x.html">' . str_repeat('seal ', 200000) . '</a>',
            ],
        );

        $this->assertLessThan(3, microtime(true) - $start);
        $this->assertStringStartsWith('seal seal ', $specs['Open']);
        $this->assertStringStartsWith('Seals', $specs['Cut']);
        $this->assertStringStartsWith('seal seal ', $specs['Long']);
    }

    public function testLinksThatCannotBeReadAreLoggedOnceAndTheTextIsKept(): void
    {
        $this->logger->expects($this->once())->method('warning')
            ->with($this->stringContains('could not be read'), $this->callback(
                fn (array $context) => $context['product_id'] === 42 && $context['attribute'] === 'info'
            ));
        $read = fn (): array => $this->specsOf(
            [$this->attribute('info', 'textarea', 'Info')],
            // More attributes than PHP lets one pattern step through.
            ['info' => '<p>Seals</p><a ' . str_repeat('a="b" ', 600000) . '>rings</a>'],
        );

        $this->assertSame(['Info' => 'Sealsrings'], $read());
        $this->assertSame(['Info' => 'Sealsrings'], $read());
    }

    public function testDatesAndDecimalsReadLikeOnTheStorefront(): void
    {
        $specs = $this->specsOf(
            [
                $this->attribute('released', 'date', 'Released', ['backend_type' => 'datetime', 'frontend_model' => 'Datetime']),
                $this->attribute('imported', 'date', 'Imported', ['backend_type' => 'datetime']),
                $this->attribute('flow', 'text', 'Flow', ['backend_type' => 'decimal']),
                $this->attribute('length', 'text', 'Length', ['backend_type' => 'decimal']),
                $this->attribute('drift', 'text', 'Drift', ['backend_type' => 'decimal']),
                $this->attribute('typed', 'text', 'Typed'),
            ],
            [
                'released' => '2026-01-15 00:00:00',
                'imported' => '2026-02-20 00:00:00',
                'flow' => '12.500000',
                'length' => '100.000000',
                'drift' => '0.000000',
                'typed' => '1.50',
            ],
        );

        $this->assertSame([
            'Released' => '15 Jan 2026',
            'Imported' => '2026-02-20',
            'Flow' => '12.5',
            'Length' => '100',
            'Drift' => '0',
            'Typed' => '1.50',
        ], $specs);
    }

    /**
     * Magento keeps one attribute object per process, with the label of the
     * store view that loaded it first.
     */
    public function testEachStoreViewGetsItsOwnLabelAndValue(): void
    {
        $this->useEnglishAndGermanStoreViews();

        $attributes = [
            $this->attribute('pipe', 'text', 'Pipe size', ['store_label' => 'Pipe size'], [2 => 'Rohrgröße']),
            $this->attribute('gas', 'select', 'Refrigerant', ['store_label' => 'Refrigerant'], [2 => 'Kältemittel']),
            $this->attribute('plug', 'text', 'Plug', ['store_label' => 'Plug']),
        ];
        $english = $this->createSimpleProduct(42, 'Pump', 'SKU-42', 10.0, 10.0,
            attributes: $attributes, data: ['pipe' => '2 in', 'plug' => 'Type F'], optionTexts: ['gas' => 'R32']);
        $german = $this->createSimpleProduct(42, 'Pumpe', 'SKU-42', 10.0, 10.0,
            attributes: $attributes, data: ['pipe' => '2 Zoll', 'plug' => 'Typ F'], optionTexts: ['gas' => 'R32 (brennbar)']);
        $this->productRepository->method('getById')->willReturnCallback(
            fn ($id, $edit = false, $store = null) => $store === 2 ? $german : $english
        );
        $this->stubUnmanagedStock();

        $sent = $this->formatterWith()->format($english)[0]['data']['attributes'][''];

        $this->assertEquals(['Pipe size' => '2 in', 'Plug' => 'Type F', 'Refrigerant' => 'R32'], $sent['en-us']);
        $this->assertEquals(['Rohrgröße' => '2 Zoll', 'Plug' => 'Typ F', 'Kältemittel' => 'R32 (brennbar)'], $sent['de-de']);
    }

    /**
     * A configurable's `label` is the admin's in every store view, and the
     * option's attribute is often not one of the visible specs.
     */
    public function testEachStoreViewGetsItsOwnNameOfAVariationOption(): void
    {
        $this->useEnglishAndGermanStoreViews();
        $this->formatter = $this->formatterWith();
        $size = $this->attribute('size', 'select', 'Size', ['store_label' => 'Size', 'is_visible_on_front' => 0], [2 => 'Größe']);

        $byId = $this->formatTwoChildConfigurable(parentAttributes: [$size], child1Size: 'M', sizeAttribute: $size);

        $this->assertSame(['en-us' => ['Size'], 'de-de' => ['Größe']], $byId['product-42']['variation_attributes']['']);
        $this->assertSame(['en-us' => ['Size' => 'M'], 'de-de' => ['Größe' => 'M']], $byId['variation-101']['attributes']['']);
    }

    private function useEnglishAndGermanStoreViews(): void
    {
        $this->config = $this->createMock(Config::class);
        $this->config->method('getEnabledStoreViewIds')->willReturn([1, 2]);
        $this->config->method('getLanguageCode')->willReturnCallback(fn (int $id) => $id === 2 ? 'de-de' : 'en-us');
        $this->config->method('getChannel')->willReturn('');
        $this->emulation->method('startEnvironmentEmulation')->willReturnCallback(function (int $id): void {
            $this->currentStoreId = $id;
        });
    }

    public function testDirectivesAreRenderedOnlyWhereTheStorefrontRendersThem(): void
    {
        $value = '<a href="{{media url=m.pdf}}">Manual</a>';
        $outputHelper = $this->createMock(\Magento\Catalog\Helper\Output::class);
        $outputHelper->method('productAttribute')->willReturnCallback(
            fn ($product, $html, $code) => $code === 'broken'
                ? 'Error filtering template: no such file'
                : str_replace('{{media url=m.pdf}}', 'https://cdn.test/m.pdf', (string) $html)
        );
        $appState = $this->createMock(State::class);
        $appState->method('getAreaCode')->willReturn(Area::AREA_FRONTEND);
        $wysiwyg = ['is_wysiwyg_enabled' => 1, 'is_html_allowed_on_front' => 1];

        $specs = $this->specsOf(
            [
                $this->attribute('manual', 'textarea', 'Manual', $wysiwyg),
                $this->attribute('broken', 'textarea', 'Broken', $wysiwyg),
                $this->attribute('code', 'text', 'Code'),
            ],
            ['manual' => $value, 'broken' => $value, 'code' => '{{media url=m.pdf}}'],
            formatter: $this->formatterWith($outputHelper, $appState),
        );

        $this->assertSame(['Manual' => 'Manual (https://cdn.test/m.pdf)', 'Code' => '{{media url=m.pdf}}'], $specs);
    }

    /** A sync runs in the cron or admin area, where the storefront's widget templates do not exist. */
    public function testSpecsAreRenderedInTheStorefrontArea(): void
    {
        $area = Area::AREA_CRONTAB;
        $appState = $this->createMock(State::class);
        $appState->method('getAreaCode')->willReturnCallback(function () use (&$area): string {
            return $area;
        });
        $appState->method('emulateAreaCode')->willReturnCallback(
            function (string $emulated, callable $callback) use (&$area): string {
                [$before, $area] = [$area, $emulated];
                $result = $callback();
                $area = $before;
                return $result;
            }
        );
        $outputHelper = $this->createMock(\Magento\Catalog\Helper\Output::class);
        $outputHelper->method('productAttribute')->willReturnCallback(function () use (&$area): string {
            return "rendered in $area";
        });

        $specs = $this->specsOf(
            [$this->attribute('sizes', 'textarea', 'Sizes', ['is_wysiwyg_enabled' => 1, 'is_html_allowed_on_front' => 1])],
            ['sizes' => '{{widget type="Sizes"}}'],
            formatter: $this->formatterWith($outputHelper, $appState),
        );

        $this->assertSame(['Sizes' => 'rendered in frontend'], $specs);
    }

    /**
     * Page Builder saves the HTML of its "HTML Code" element escaped, and
     * decodes it in the filter behind the catalog output helper.
     */
    public function testAPageBuilderHtmlCodeElementReadsAsPlainText(): void
    {
        $outputHelper = $this->createMock(\Magento\Catalog\Helper\Output::class);
        $outputHelper->method('productAttribute')->willReturnCallback(
            fn ($product, $html) => html_entity_decode((string) $html)
        );
        $appState = $this->createMock(State::class);
        $appState->method('getAreaCode')->willReturn(Area::AREA_FRONTEND);
        $wysiwyg = ['is_wysiwyg_enabled' => 1, 'is_html_allowed_on_front' => 1];

        $specs = $this->specsOf(
            [
                $this->attribute('sizes', 'textarea', 'Sizes', $wysiwyg),
                $this->attribute('typed', 'textarea', 'Typed'),
            ],
            [
                'sizes' => '<div data-content-type="html" data-appearance="default" data-element="main">'
                    . '&lt;p&gt;DN 50&lt;/p&gt;&lt;p&gt;DN 65&lt;/p&gt;</div>',
                'typed' => 'Use the &lt;p&gt; tag',
            ],
            formatter: $this->formatterWith($outputHelper, $appState),
        );

        $this->assertSame(['Sizes' => "DN 50\nDN 65", 'Typed' => 'Use the <p> tag'], $specs);
    }

    public function testAnUnreadableSpecIsLoggedAndTheRestAreSent(): void
    {
        $this->logger->expects($this->once())->method('warning')
            ->with($this->anything(), $this->callback(fn (array $context) => $context['attribute'] === 'broken'));

        $specs = $this->specsOf(
            [
                $this->attribute('broken', 'text', 'Broken', ['frontend_model' => 'Missing']),
                $this->attribute('voltage', 'text', 'Voltage'),
            ],
            ['broken' => 'x', 'voltage' => '230 V'],
        );

        $this->assertSame(['Voltage' => '230 V'], $specs);
    }

    public function testAnOptionSpecWinsOverATextSpecWithTheSameLabel(): void
    {
        $specs = $this->specsOf(
            [
                $this->attribute('material', 'select', 'Material'),
                $this->attribute('material_note', 'text', 'Material'),
                $this->attribute('voltage', 'text', 'Voltage'),
            ],
            ['material_note' => 'see the data sheet', 'voltage' => '230 V'],
            ['material' => 'Steel'],
        );

        $this->assertSame(['Material' => 'Steel', 'Voltage' => '230 V'], $specs);
    }

    public function testVariationsCarryTheParentsTextSpecsAndKeepTheirOwnOption(): void
    {
        $byId = $this->formatTwoChildConfigurable(
            parentAttributes: [
                $this->attribute('voltage', 'text', 'Voltage'),
                $this->attribute('size_note', 'text', 'Size'),
                $this->attribute('power', 'text', '230'),
            ],
            parentData: ['voltage' => '230 V', 'size_note' => 'S to XL', 'power' => '5 A'],
            child1Size: 'M',
        );

        $this->assertSame(['Voltage' => '230 V', 'Size' => 'S to XL', 230 => '5 A'], $byId['product-42']['attributes']['']['en-us']);
        $this->assertSame(['Voltage' => '230 V', 'Size' => 'M', 230 => '5 A'], $byId['variation-101']['attributes']['']['en-us']);
        $this->assertSame('Configurable Product - M', $byId['variation-101']['names']['']['en-us']);
        $this->assertSame([['Size']], array_values($byId['product-42']['variation_attributes']['']));
    }

    /**
     * The attributes sent for a simple product with these EAV attributes.
     *
     * @param Attribute[] $attributes
     * @param array<string, mixed> $data Raw values by attribute code
     * @param array<string, string|string[]> $optionTexts What getAttributeText() returns by attribute code
     * @return array<string, string>
     */
    private function specsOf(
        array $attributes,
        array $data,
        array $optionTexts = [],
        ?ProductFormatter $formatter = null,
    ): array {
        $product = $this->createSimpleProduct(42, 'Pump', 'SKU-42', 10.0, 10.0,
            attributes: $attributes, data: $data, optionTexts: $optionTexts);
        $this->productRepository->method('getById')->willReturn($product);
        $this->stubUnmanagedStock();

        return (array) ($formatter ?? $this->formatter)->format($product)[0]['data']['attributes']['']['en-us'];
    }

    /**
     * A real EAV attribute with Magento's own frontend models, visible on the
     * storefront unless $data says otherwise.
     *
     * @param array<int, string> $storeLabels Store view ID => translated label
     */
    private function attribute(string $code, string $input, string $label, array $data = [], array $storeLabels = []): Attribute
    {
        $objectManager = new ObjectManagerHelper($this);
        $timezone = $this->createMock(TimezoneInterface::class);
        $timezone->method('formatDateTime')->willReturnCallback(fn (\DateTime $date) => $date->format('j M Y'));
        $frontends = [
            'Default' => fn () => $objectManager->getObject(DefaultFrontend::class),
            'Datetime' => fn () => $objectManager->getObject(DatetimeFrontend::class, ['localeDate' => $timezone]),
        ];
        $universalFactory = $this->createMock(UniversalFactory::class);
        $universalFactory->method('create')->willReturnCallback(fn (string $model) => $frontends[$model]());
        $resource = $this->createMock(AttributeResource::class);
        $resource->method('getStoreLabelsByAttributeId')->willReturn($storeLabels);

        $attribute = $objectManager->getObject(Attribute::class, [
            'storeManager' => $this->storeManager,
            'universalFactory' => $universalFactory,
            'resource' => $resource,
        ]);

        return $attribute->setData($data + [
            'attribute_id' => crc32($code),
            'attribute_code' => $code,
            'frontend_input' => $input,
            'frontend_label' => $label,
            'frontend_model' => 'Default',
            'backend_type' => 'varchar',
            'is_visible_on_front' => 1,
        ]);
    }

    private function formatterWith(?\Magento\Catalog\Helper\Output $outputHelper = null, ?State $appState = null): ProductFormatter
    {
        return new ProductFormatter(
            $this->config,
            $this->storeManager,
            $this->stockRegistry,
            $this->emulation,
            $this->categoryCollectionFactory,
            $this->logger,
            $this->productRepository,
            $this->taxHelper,
            $this->configurableType,
            outputHelper: $outputHelper,
            appState: $appState,
            storefrontUrl: $this->storefrontUrl,
        );
    }

    private function createSimpleProduct(int $id, string $name, string $sku, float $price, float $finalPrice, array $websiteIds = ['1'], array $tierPrices = [], int $visibility = 4, ?string $ownUrl = null, array $attributes = [], array $data = [], array $optionTexts = [], string $description = '<p>A test product</p>'): Product&MockObject
    {
        $product = $this->getMockBuilder(Product::class)
            ->disableOriginalConstructor()
            ->addMethods(['getDescription'])
            ->onlyMethods([
                'getId', 'getName', 'getSku', 'getPrice', 'getFinalPrice',
                'getTypeId', 'getProductUrl', 'getStatus', 'isAvailable',
                'getCategoryIds', 'getAttributeText', 'getAttributes',
                'getMediaGalleryImages', 'setStoreId', 'getTierPrices',
                'getWebsiteIds', 'getVisibility', 'getData', 'getResource',
            ])
            ->getMock();

        $product->method('getId')->willReturn($id);
        $product->method('getName')->willReturn($name);
        $product->method('getSku')->willReturn($sku);
        $product->method('getPrice')->willReturn($price);
        $product->method('getFinalPrice')->willReturn($finalPrice);
        $product->method('getTypeId')->willReturn('simple');
        $product->method('getProductUrl')->willReturn($ownUrl ?? 'https://shop.test/product/' . $sku);
        $product->method('getDescription')->willReturn($description);
        $product->method('getStatus')->willReturn(1);
        $product->method('getVisibility')->willReturn($visibility); // default 4 = VISIBILITY_BOTH (catalog + search)
        $product->method('getData')->willReturnCallback(fn ($key = '') => $data[$key] ?? null);
        $product->method('isAvailable')->willReturn(true);
        $product->method('getCategoryIds')->willReturn([]);
        $product->method('getAttributeText')->willReturnCallback(fn ($code) => $optionTexts[$code] ?? null);
        $product->method('getAttributes')->willReturn($attributes);
        $product->method('getMediaGalleryImages')->willReturn(null);
        $product->method('setStoreId')->willReturnSelf();
        $product->method('getTierPrices')->willReturn($tierPrices);
        $product->method('getWebsiteIds')->willReturn($websiteIds);

        return $product;
    }

    /**
     * Configurable parent stub for price tests: only needs to satisfy the
     * formatStandalone path (treated as a non-configurable in this minimal
     * test) — we just need getTypeId() === 'configurable' to flow into the
     * display-currency normalization branch in buildPriceEntry.
     *
     * Note: This stub uses type 'configurable' so the type-id check matches,
     * but we bypass formatConfigurable by configuring the formatter so that
     * the configurable code path falls through to standalone-style price
     * building. We achieve that by stubbing getTypeInstance to return an
     * object that yields no children — see formatConfigurable's children loop.
     */
    /** A pricing-framework price whose amount, without adjustments, is $baseAmount. */
    private function frameworkPrice(float $baseAmount): \Magento\Framework\Pricing\Price\PriceInterface&MockObject
    {
        $amount = $this->createMock(\Magento\Framework\Pricing\Amount\AmountInterface::class);
        $amount->method('getBaseAmount')->willReturn($baseAmount);
        $price = $this->createMock(\Magento\Framework\Pricing\Price\PriceInterface::class);
        $price->method('getValue')->willReturn($baseAmount);
        $price->method('getAmount')->willReturn($amount);

        return $price;
    }

    private function createConfigurableProductForPriceTest(int $id, string $sku, float $finalPriceInDisplayCurrency, ?MockObject $priceInfo = null): Product&MockObject
    {
        $typeInstance = $this->createMock(\Magento\ConfigurableProduct\Model\Product\Type\Configurable::class);
        $typeInstance->method('getUsedProducts')->willReturn([]);
        $typeInstance->method('getConfigurableAttributesAsArray')->willReturn([]);

        $product = $this->getMockBuilder(Product::class)
            ->disableOriginalConstructor()
            ->addMethods(['getDescription'])
            ->onlyMethods([
                'getId', 'getName', 'getSku', 'getPrice', 'getFinalPrice',
                'getTypeId', 'getProductUrl', 'getStatus', 'isAvailable',
                'getCategoryIds', 'getAttributeText', 'getAttributes',
                'getMediaGalleryImages', 'setStoreId', 'getTierPrices',
                'getWebsiteIds', 'getTypeInstance', 'getPriceInfo',
            ])
            ->getMock();

        if ($priceInfo === null) {
            // Same value as getFinalPrice(): the currency test needs no tax.
            $finalPrice = $this->frameworkPrice($finalPriceInDisplayCurrency);
            $priceInfo = $this->createMock(\Magento\Framework\Pricing\PriceInfo\Base::class);
            $priceInfo->method('getPrice')->willReturn($finalPrice);
        }
        $product->method('getPriceInfo')->willReturn($priceInfo);
        $product->method('getId')->willReturn($id);
        $product->method('getName')->willReturn('Configurable ' . $sku);
        $product->method('getSku')->willReturn($sku);
        $product->method('getPrice')->willReturn(0.0);
        $product->method('getFinalPrice')->willReturn($finalPriceInDisplayCurrency);
        $product->method('getTypeId')->willReturn('configurable');
        $product->method('getProductUrl')->willReturn($ownUrl ?? 'https://shop.test/product/' . $sku);
        $product->method('getDescription')->willReturn('');
        $product->method('getStatus')->willReturn(1);
        $product->method('isAvailable')->willReturn(true);
        $product->method('getCategoryIds')->willReturn([]);
        $product->method('getAttributeText')->willReturn(null);
        $product->method('getAttributes')->willReturn([]);
        $product->method('getMediaGalleryImages')->willReturn(null);
        $product->method('setStoreId')->willReturnSelf();
        $product->method('getTierPrices')->willReturn([]);
        $product->method('getWebsiteIds')->willReturn(['1']);
        $product->method('getTypeInstance')->willReturn($typeInstance);

        return $product;
    }

    /**
     * Build a tier-price stub with the given customer group + website + qty + value.
     * Mirrors the shape of `\Magento\Catalog\Api\Data\ProductTierPriceInterface`.
     *
     * @param int $customerGroupId 32000 (CUST_GROUP_ALL) = public tier,
     *                              anything else = group-bound (B2B) tier
     * @param int $websiteId        0 = "All Websites" (global). Anything else =
     *                              scoped to that specific website.
     */
    private function createTierPriceStub(int $customerGroupId, float $qty, float $value, int $websiteId = 0): MockObject
    {
        $tier = $this->getMockBuilder(\stdClass::class)
            ->addMethods(['getCustomerGroupId', 'getQty', 'getValue', 'getWebsiteId'])
            ->getMock();
        $tier->method('getCustomerGroupId')->willReturn($customerGroupId);
        $tier->method('getQty')->willReturn($qty);
        $tier->method('getValue')->willReturn($value);
        $tier->method('getWebsiteId')->willReturn($websiteId);

        return $tier;
    }
}
