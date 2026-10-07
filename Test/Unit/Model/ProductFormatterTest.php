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
use Magento\Catalog\Model\ResourceModel\Category\CollectionFactory;
use Magento\CatalogInventory\Api\StockRegistryInterface;
use Magento\CatalogInventory\Api\Data\StockItemInterface;
use Magento\ConfigurableProduct\Model\Product\Type\Configurable;
use Emporiqa\ChatAssistant\Model\Inventory\SalableQtyProxy;
use Magento\Directory\Model\Currency;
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
        $this->storeManager->method('getStore')->willReturn($store);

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

    public function testFormatForDeletionOnlyHasIdentificationNumber(): void
    {
        $product = $this->createSimpleProduct(42, 'Test', 'SKU-42', 10.0, 10.0);

        $events = $this->formatter->formatForDeletion($product);

        $this->assertCount(1, $events);
        $this->assertEquals('product.deleted', $events[0]['type']);
        $this->assertEquals('product-42', $events[0]['data']['identification_number']);
        $this->assertArrayNotHasKey('language', $events[0]['data']);
        $this->assertArrayNotHasKey('channel', $events[0]['data']);
        $this->assertCount(1, $events[0]['data']);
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
    private function makeStorefrontUrl(callable $urlFor, ?LoggerInterface $logger = null): StorefrontUrl
    {
        $productUrl = $this->createMock(ProductUrl::class);
        $productUrl->method('getProductUrl')->willReturnCallback($urlFor);
        $frontName = $this->createMock(FrontNameResolver::class);
        $frontName->method('getFrontName')->willReturn('admin_3k05m86');

        return new StorefrontUrl(
            $productUrl,
            $frontName,
            $logger ?? $this->logger,
            $this->createMock(\Magento\Framework\App\Config\ScopeConfigInterface::class),
            $this->createMock(\Magento\Store\Model\StoreManagerInterface::class),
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
    private function formatTwoChildConfigurable(int $parentVisibility = 4): array
    {
        $notVisible = \Magento\Catalog\Model\Product\Visibility::VISIBILITY_NOT_VISIBLE;
        $child1 = $this->createSimpleProduct(101, 'Child 1', 'SKU-C1', 50.0, 50.0, ['1'], [], $notVisible);
        $child2 = $this->createSimpleProduct(102, 'Child 2', 'SKU-C2', 60.0, 60.0, ['1'], [], $notVisible);

        $typeInstance = $this->getMockBuilder(\Magento\ConfigurableProduct\Model\Product\Type\Configurable::class)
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
        $parent->method('getVisibility')->willReturn($parentVisibility);
        $parent->method('isAvailable')->willReturn(true);
        $parent->method('getCategoryIds')->willReturn([]);
        $parent->method('getAttributeText')->willReturn(null);
        $parent->method('getAttributes')->willReturn([]);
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

    private function createSimpleProduct(int $id, string $name, string $sku, float $price, float $finalPrice, array $websiteIds = ['1'], array $tierPrices = [], int $visibility = 4, ?string $ownUrl = null): Product&MockObject
    {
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

        $product->method('getId')->willReturn($id);
        $product->method('getName')->willReturn($name);
        $product->method('getSku')->willReturn($sku);
        $product->method('getPrice')->willReturn($price);
        $product->method('getFinalPrice')->willReturn($finalPrice);
        $product->method('getTypeId')->willReturn('simple');
        $product->method('getProductUrl')->willReturn($ownUrl ?? 'https://shop.test/product/' . $sku);
        $product->method('getDescription')->willReturn('<p>A test product</p>');
        $product->method('getStatus')->willReturn(1);
        $product->method('getVisibility')->willReturn($visibility); // default 4 = VISIBILITY_BOTH (catalog + search)
        $product->method('getData')->willReturn(null);
        $product->method('isAvailable')->willReturn(true);
        $product->method('getCategoryIds')->willReturn([]);
        $product->method('getAttributeText')->willReturn(null);
        $product->method('getAttributes')->willReturn([]);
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
