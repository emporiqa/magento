<?php

declare(strict_types=1);

namespace Emporiqa\ChatAssistant\Test\Unit\Model;

use Emporiqa\ChatAssistant\Model\Config;
use Emporiqa\ChatAssistant\Model\ProductFormatter;
use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Catalog\Helper\Data as TaxHelper;
use Magento\Catalog\Model\Product;
use Magento\Catalog\Model\ResourceModel\Category\CollectionFactory;
use Magento\CatalogInventory\Api\StockRegistryInterface;
use Magento\CatalogInventory\Api\Data\StockItemInterface;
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

        $this->productRepository->method('getById')->willReturn($parent);

        // Alternate stock status per child — use a counter to return different values
        $callCount = 0;
        $this->stockRegistry->method('getStockItem')->willReturnCallback(
            function () use (&$callCount) {
                $callCount++;
                $stockItem = $this->createMock(StockItemInterface::class);
                // First child in stock, second out of stock
                $inStock = ($callCount === 1);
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

    public function testBundleProductPricingUsesMinimalPrice(): void
    {
        $minimalAmount = $this->createMock(\Magento\Framework\Pricing\Amount\AmountInterface::class);
        $minimalAmount->method('getValue')->willReturn(45.0);

        $finalPrice = $this->getMockBuilder(\Magento\Bundle\Pricing\Price\FinalPrice::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getMinimalPrice'])
            ->getMock();
        $finalPrice->method('getMinimalPrice')->willReturn($minimalAmount);

        $priceInfo = $this->createMock(\Magento\Framework\Pricing\PriceInfo\Base::class);
        $priceInfo->method('getPrice')->with('final_price')->willReturn($finalPrice);

        $product = $this->getMockBuilder(Product::class)
            ->disableOriginalConstructor()
            ->addMethods(['getDescription'])
            ->onlyMethods([
                'getId', 'getName', 'getSku', 'getPrice', 'getFinalPrice',
                'getTypeId', 'getTypeInstance', 'getProductUrl', 'getStatus',
                'isAvailable', 'getCategoryIds', 'getAttributeText', 'getAttributes',
                'getMediaGalleryImages', 'setStoreId', 'getTierPrices', 'getPriceInfo',
                'getWebsiteIds',
            ])
            ->getMock();

        $product->method('getId')->willReturn(300);
        $product->method('getName')->willReturn('Bundle Product');
        $product->method('getSku')->willReturn('SKU-BUNDLE');
        $product->method('getPrice')->willReturn(0.0);
        $product->method('getFinalPrice')->willReturn(0.0);
        $product->method('getTypeId')->willReturn('bundle');
        $product->method('getPriceInfo')->willReturn($priceInfo);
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

    private function createSimpleProduct(int $id, string $name, string $sku, float $price, float $finalPrice, array $websiteIds = ['1'], array $tierPrices = []): Product&MockObject
    {
        $product = $this->getMockBuilder(Product::class)
            ->disableOriginalConstructor()
            ->addMethods(['getDescription'])
            ->onlyMethods([
                'getId', 'getName', 'getSku', 'getPrice', 'getFinalPrice',
                'getTypeId', 'getProductUrl', 'getStatus', 'isAvailable',
                'getCategoryIds', 'getAttributeText', 'getAttributes',
                'getMediaGalleryImages', 'setStoreId', 'getTierPrices',
                'getWebsiteIds',
            ])
            ->getMock();

        $product->method('getId')->willReturn($id);
        $product->method('getName')->willReturn($name);
        $product->method('getSku')->willReturn($sku);
        $product->method('getPrice')->willReturn($price);
        $product->method('getFinalPrice')->willReturn($finalPrice);
        $product->method('getTypeId')->willReturn('simple');
        $product->method('getProductUrl')->willReturn('https://shop.test/product/' . $sku);
        $product->method('getDescription')->willReturn('<p>A test product</p>');
        $product->method('getStatus')->willReturn(1);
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
    private function createConfigurableProductForPriceTest(int $id, string $sku, float $finalPriceInDisplayCurrency): Product&MockObject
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
                'getWebsiteIds', 'getTypeInstance',
            ])
            ->getMock();

        $product->method('getId')->willReturn($id);
        $product->method('getName')->willReturn('Configurable ' . $sku);
        $product->method('getSku')->willReturn($sku);
        $product->method('getPrice')->willReturn(0.0);
        $product->method('getFinalPrice')->willReturn($finalPriceInDisplayCurrency);
        $product->method('getTypeId')->willReturn('configurable');
        $product->method('getProductUrl')->willReturn('https://shop.test/product/' . $sku);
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
