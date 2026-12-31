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
use Magento\Catalog\Model\Category;
use Magento\Catalog\Model\Product;
use Magento\Catalog\Model\Product\Attribute\Source\Status;
use Magento\Catalog\Model\ResourceModel\Attribute as AttributeResource;
use Magento\Catalog\Model\ResourceModel\Category\Collection as CategoryCollection;
use Magento\Catalog\Model\ResourceModel\Category\CollectionFactory;
use Magento\Catalog\Model\ResourceModel\Eav\Attribute;
use Magento\Catalog\Model\ResourceModel\Product as ProductResource;
use Magento\CatalogInventory\Api\StockRegistryInterface;
use Magento\CatalogInventory\Api\Data\StockItemInterface;
use Magento\ConfigurableProduct\Model\Product\Type\Configurable;
use Magento\ConfigurableProduct\Pricing\Price\LowestPriceOptionsProviderInterface;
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
        $store->method('getRootCategoryId')->willReturn('2');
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

    /**
     * Names no visitor of the store view can see must not reach the chat:
     * switched off, or in another website's tree. The rest is unchanged.
     */
    public function testOnlyActiveCategoriesUnderTheStoresRootAreSent(): void
    {
        $tree = [
            2 => ['Default Category', '1/2', 1],
            3 => ['Men', '1/2/3', 1],
            4 => ['Tops', '1/2/3/4', 1],
            5 => ['Clearance March (internal)', '1/2/3/5', 0],
            6 => ['Shoes', '1/2/3/5/6', 1],
            7 => ['Wholesale root', '1/7', 1],
            8 => ['Wholesale', '1/7/8', 1],
        ];
        $this->categoryCollectionFactory->method('create')->willReturnCallback(function () use ($tree) {
            $wanted = [];
            $collection = $this->createMock(CategoryCollection::class);
            $collection->method('addFieldToFilter')->willReturnCallback(
                function ($field, $condition) use ($collection, &$wanted) {
                    $wanted = $condition['in'];
                    return $collection;
                }
            );
            $collection->method('getIterator')->willReturnCallback(function () use ($tree, &$wanted) {
                $rows = [];
                foreach (array_intersect_key($tree, array_flip($wanted)) as $id => [$name, $path, $active]) {
                    $category = $this->createMock(Category::class);
                    $category->method('getId')->willReturn($id);
                    $category->method('getName')->willReturn($name);
                    $category->method('getPath')->willReturn($path);
                    $category->method('getIsActive')->willReturn($active);
                    $rows[] = $category;
                }
                return new \ArrayIterator($rows);
            });
            return $collection;
        });
        $product = $this->createSimpleProduct(42, 'Test', 'SKU-42', 10.0, 10.0, categoryIds: [2, 3, 4, 5, 6, 8]);
        $this->productRepository->method('getById')->willReturn($product);

        $events = $this->formatter->format($product);

        $this->assertSame(
            ['Men', 'Men > Tops', 'Men > Shoes'],
            $events[0]['data']['categories']['']['en-us']
        );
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
            lowestPriceOptions: $this->lowestPriceOptions(),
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

    /**
     * Magento sells nothing that a merchant set to "Out of Stock", however
     * many there are.
     */
    public function testAProductSetToOutOfStockByHandIsOutOfStock(): void
    {
        $product = $this->createSimpleProduct(44, 'Held back', 'SKU-44', 10.0, 10.0);
        $this->productRepository->method('getById')->willReturn($product);

        $stockItem = $this->createMock(StockItemInterface::class);
        $stockItem->method('getIsInStock')->willReturn(false);
        $stockItem->method('getManageStock')->willReturn(true);
        $stockItem->method('getQty')->willReturn(5);
        $stockItem->method('getBackorders')->willReturn(1);
        $this->stockRegistry->method('getStockItem')->willReturn($stockItem);

        $full = $this->formatter->format($product)[0]['data'];
        $light = $this->formatter->formatAvailability($product)[0]['data'];

        $this->assertSame(['' => 'out_of_stock'], $full['availability_statuses']);
        $this->assertSame(['' => 'out_of_stock'], $light['availability_statuses']);
    }

    /**
     * Two websites with a stock each: neither may show the other's quantity.
     * "outlet" is assigned to a stock that this product is not in.
     */
    public function testEachWebsiteGetsTheQuantityOfItsOwnStock(): void
    {
        $this->config = $this->createMock(Config::class);
        $this->config->method('getEnabledStoreViewIds')->willReturn([1, 2, 3, 4]);
        $this->config->method('getLanguageCode')->willReturn('en-us');
        $this->config->method('getChannel')->willReturnCallback(
            fn (int $id) => [1 => 'base', 2 => 'eu', 3 => 'outlet', 4 => 'unassigned'][$id]
        );
        $stocks = $this->createMock(SalableQtyProxy::class);
        $stocks->method('execute')->willReturn([
            ['stock_id' => 1, 'qty' => 3, 'manage_stock' => true],
            ['stock_id' => 2, 'qty' => 0, 'manage_stock' => true],
        ]);
        $stocks->method('getWebsiteStockId')->willReturnCallback(
            fn (string $website) => ['base' => 1, 'eu' => 2, 'outlet' => 9, 'unassigned' => null][$website]
        );
        // Backorders are allowed: they may not make a product orderable where it has no stock at all.
        $stockItem = $this->createMock(StockItemInterface::class);
        $stockItem->method('getManageStock')->willReturn(true);
        $stockItem->method('getBackorders')->willReturn(1);
        $this->stockRegistry->method('getStockItem')->willReturn($stockItem);
        $product = $this->createSimpleProduct(42, 'Jacket', 'SKU-42', 10.0, 10.0);
        $this->productRepository->method('getById')->willReturn($product);
        $formatter = new ProductFormatter(
            $this->config, $this->storeManager, $this->stockRegistry, $this->emulation,
            $this->categoryCollectionFactory, $this->logger, $this->productRepository, $this->taxHelper,
            $this->configurableType, $stocks, storefrontUrl: $this->storefrontUrl,
        );

        $statuses = ['base' => 'available', 'eu' => 'backorder', 'outlet' => 'out_of_stock', 'unassigned' => 'available'];
        $quantities = ['base' => 3, 'eu' => 0, 'outlet' => 0, 'unassigned' => 3];
        foreach ([$formatter->format($product), $formatter->formatAvailability($product)] as $events) {
            $this->assertSame($statuses, $events[0]['data']['availability_statuses']);
            $this->assertSame($quantities, $events[0]['data']['stock_quantities']);
        }
    }

    /**
     * @dataProvider descriptionPairs
     */
    public function testTheShortDescriptionComesFirstAndNeverTwice(string $short, string $long, string $expected): void
    {
        $product = $this->createSimpleProduct(42, 'Jacket', 'SKU-42', 10.0, 10.0,
            description: $long, shortDescription: $short);
        $this->productRepository->method('getById')->willReturn($product);
        $this->stubUnmanagedStock();

        $sent = $this->formatterWith()->format($product)[0]['data']['descriptions']['']['en-us'];

        $this->assertSame($expected, $sent);
    }

    public static function descriptionPairs(): array
    {
        return [
            'both' => ['<p>Warm.</p>', '<p>Made of wool.</p>', "<p>Warm.</p>\n<p>Made of wool.</p>"],
            'only the short one' => ['<p>Warm.</p>', '', '<p>Warm.</p>'],
            'only the long one' => ['', '<p>Made of wool.</p>', '<p>Made of wool.</p>'],
            'the same text' => ['Warm &amp; dry.', "<p>Warm\n & <b>dry</b>.</p>", "<p>Warm\n & <b>dry</b>.</p>"],
            'the start of the long one' => ['<p>Warm.</p>', '<p>Warm. Made of wool.</p>', '<p>Warm. Made of wool.</p>'],
        ];
    }

    public function testAShortDescriptionThatCannotBeRenderedLeavesTheRest(): void
    {
        $outputHelper = $this->createMock(\Magento\Catalog\Helper\Output::class);
        $outputHelper->method('productAttribute')->willReturnCallback(
            fn ($product, $html, $code) => $code === 'short_description'
                ? 'Error filtering template: no such file'
                : (string) $html
        );
        $appState = $this->createMock(State::class);
        $appState->method('getAreaCode')->willReturn(Area::AREA_FRONTEND);
        $product = $this->createSimpleProduct(42, 'Jacket', 'SKU-42', 10.0, 10.0, shortDescription: '{{widget}}');
        $this->productRepository->method('getById')->willReturn($product);
        $this->stubUnmanagedStock();
        $this->logger->expects($this->once())->method('warning');

        $events = $this->formatterWith($outputHelper, $appState)->format($product);

        $this->assertSame('<p>A test product</p>', $events[0]['data']['descriptions']['']['en-us']);
    }

    /**
     * A block in a text can need the product page around it. Up to Magento
     * 2.4.6 emulateAreaCode() also lets go of its area after an \Exception only.
     *
     * @testWith ["short_description", "<p>Wool.</p>"]
     *           ["description", "<p>Warm.</p>"]
     */
    public function testATextThatBreaksCostsOnlyTheText(string $broken, string $sent): void
    {
        $outputHelper = $this->createMock(\Magento\Catalog\Helper\Output::class);
        $outputHelper->method('productAttribute')->willReturnCallback(
            fn ($product, $html, $code) => $code === $broken
                ? throw new \Error('Call to a member function getId() on null')
                : (string) $html
        );
        $area = Area::AREA_CRONTAB;
        $appState = $this->createMock(State::class);
        $appState->method('getAreaCode')->willReturnCallback(function () use (&$area): string {
            return $area;
        });
        $appState->method('emulateAreaCode')->willReturnCallback(
            function (string $emulated, callable $callback) use (&$area): string {
                [$before, $area] = [$area, $emulated];
                try {
                    $result = $callback();
                } catch (\Exception $e) {
                    $area = $before;
                    throw $e;
                }
                $area = $before;
                return $result;
            }
        );
        $product = $this->createSimpleProduct(42, 'Jacket', 'SKU-42', 10.0, 10.0,
            description: '<p>Wool.</p>', shortDescription: '<p>Warm.</p>');
        $this->productRepository->method('getById')->willReturn($product);
        $this->stubUnmanagedStock();
        $this->logger->expects($this->once())->method('warning');
        $this->logger->expects($this->never())->method('error');

        $data = $this->formatterWith($outputHelper, $appState)->format($product)[0]['data'];

        $this->assertSame($sent, $data['descriptions']['']['en-us']);
        $this->assertSame(10.0, $data['prices'][''][0]['current_price']);
        $this->assertSame('available', $data['availability_statuses']['']);
        $this->assertNotEmpty($data['links']['']);
        $this->assertSame(Area::AREA_CRONTAB, $area);
    }

    /** Deleted between reading the list and formatting: its delete is sent on its own. */
    public function testAProductDeletedMeanwhileIsLeftOutWithoutAnError(): void
    {
        $product = $this->createSimpleProduct(42, 'Gone', 'SKU-42', 10.0, 10.0);
        $this->productRepository->method('getById')->willThrowException(
            new \Magento\Framework\Exception\NoSuchEntityException()
        );
        $this->logger->expects($this->never())->method('error');

        $this->assertSame([], $this->formatter->format($product));
        $this->assertSame(0, $this->formatter->getFormatErrorCount());
    }

    public function testAVariationDeletedMeanwhileIsLeftOutWithoutAnError(): void
    {
        $this->logger->expects($this->never())->method('error');

        $this->assertSame(['product-42', 'variation-102'], array_keys($this->formatTwoChildConfigurable(deletedId: 101)));
        $this->assertSame(0, $this->formatter->getFormatErrorCount());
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
     * The parent's entry equals the one of a plain product with the same
     * catalog prices, whether they include tax or not.
     *
     * @dataProvider catalogAndDisplayTax
     */
    public function testConfigurablePriceKeepsTheCatalogsTaxBasis(bool $catalogInclTax, int $display, array $expected): void
    {
        $formatter = $this->formatterWithTaxConfig($catalogInclTax, $display, 0.2);
        $parent = $this->createConfigurableProductForPriceTest(557, 'SKU-557', 0.0, $this->catalogPrices(120.0, 150.0, $catalogInclTax));
        $simple = $this->createSimpleProduct(42, 'Simple', 'SKU-42', 150.0, 120.0);

        $entry = $formatter->buildCustomerPriceEntry($parent, 1, 'USD', new \Emporiqa\ChatAssistant\Model\PriceAudience());

        $this->assertSame(['currency' => 'USD'] + $expected, $entry);
        $this->assertSame(
            $entry,
            $formatter->buildCustomerPriceEntry($simple, 1, 'USD', new \Emporiqa\ChatAssistant\Model\PriceAudience())
        );
    }

    public static function catalogAndDisplayTax(): array
    {
        $entry = fn (float $current, float $regular, float $incl, float $excl) => [
            'current_price' => $current, 'regular_price' => $regular, 'price_incl_tax' => $incl, 'price_excl_tax' => $excl,
        ];

        return [
            'with tax, shown without' => [true, 1, $entry(100.0, 125.0, 120.0, 100.0)],
            'with tax, shown with' => [true, 2, $entry(120.0, 150.0, 120.0, 100.0)],
            'with tax, shown both' => [true, 3, $entry(120.0, 150.0, 120.0, 100.0)],
            'without tax, shown without' => [false, 1, $entry(120.0, 150.0, 144.0, 120.0)],
            'without tax, shown with' => [false, 2, $entry(144.0, 180.0, 144.0, 120.0)],
            'without tax, shown both' => [false, 3, $entry(144.0, 180.0, 144.0, 120.0)],
        ];
    }

    /**
     * Shown in a second currency, the final price comes rounded in that
     * currency and the regular price in base currency: no conversion is done
     * twice, and the rounding is not taken for a reduction.
     */
    public function testConfigurablePriceIncludingTaxInASecondCurrency(): void
    {
        $formatter = $this->formatterWithTaxConfig(true, 2, 0.2, ['USD' => 1.0, 'EUR' => 0.4], 'EUR');
        $prices = function (float $final, float $regular) use ($formatter): array {
            $product = $this->createConfigurableProductForPriceTest(557, 'SKU-557', 0.0, $this->catalogPrices($final, $regular, true));

            return array_map(
                fn (string $currency) => array_diff_key(
                    $formatter->buildCustomerPriceEntry($product, 1, $currency, new \Emporiqa\ChatAssistant\Model\PriceAudience()),
                    ['price_incl_tax' => 0, 'price_excl_tax' => 0]
                ),
                ['USD', 'EUR']
            );
        };

        // 19.99 USD is 7.996 EUR, shown as 8.00; 19.96 is 7.984, shown as 7.98.
        $this->assertSame([
            ['currency' => 'USD', 'current_price' => 19.99],
            ['currency' => 'EUR', 'current_price' => 8.0],
        ], $prices(8.0, 19.99));
        $this->assertSame([
            ['currency' => 'USD', 'current_price' => 19.96],
            ['currency' => 'EUR', 'current_price' => 7.98],
        ], $prices(7.98, 19.96));
        $this->assertSame([
            ['currency' => 'USD', 'current_price' => 20.0, 'regular_price' => 25.0],
            ['currency' => 'EUR', 'current_price' => 8.0, 'regular_price' => 10.0],
        ], $prices(8.0, 25.0));
    }

    /**
     * A signed-in customer taxed at 10% instead of the store's 20%: a catalog
     * price of 120 with tax is 110 for them, worked out once.
     */
    public function testConfigurablePriceIncludingTaxForACustomerWithAnotherRate(): void
    {
        $taxHelper = $this->createMock(TaxHelper::class);
        $taxHelper->method('getTaxPrice')->willReturnCallback(
            fn ($product, $price, $inclTax, $shipping, $billing, $taxClass) =>
                round($price / 1.2 * ($inclTax ? ($taxClass === 7 ? 1.1 : 1.2) : 1), 2)
        );
        $formatter = $this->formatterWithTaxConfig(true, 2, 0.2, taxHelper: $taxHelper);
        $product = $this->createConfigurableProductForPriceTest(557, 'SKU-557', 0.0, $this->catalogPrices(120.0, 120.0, true, 0.1));

        $this->assertSame(
            ['currency' => 'USD', 'current_price' => 110.0, 'price_incl_tax' => 110.0, 'price_excl_tax' => 100.0],
            $formatter->buildCustomerPriceEntry($product, 1, 'USD', new \Emporiqa\ChatAssistant\Model\PriceAudience(4, 7))
        );
    }

    /**
     * With fixed product taxes on, Magento 2.4.9 takes the tax off the
     * configurable's own final price (100 of 120) but not off its regular
     * one: the chat must not call that a reduction. Its variations' final
     * prices stay as the catalog has them.
     */
    public function testConfigurablePriceIncludingTaxIsNoReductionWithFixedProductTaxesOn(): void
    {
        $formatter = $this->formatterWithTaxConfig(true, 2, 0.2);
        $prices = $this->catalogPrices(120.0, 120.0, true, parentFinal: 100.0);

        $this->assertSame(
            ['currency' => 'USD', 'current_price' => 120.0, 'price_incl_tax' => 120.0, 'price_excl_tax' => 100.0],
            $formatter->buildCustomerPriceEntry(
                $this->createConfigurableProductForPriceTest(557, 'SKU-557', 0.0, $prices),
                1,
                'USD',
                new \Emporiqa\ChatAssistant\Model\PriceAudience()
            )
        );
    }

    /**
     * With fixed product taxes switched on, even without any amount, Magento
     * 2.4.8 returns a configurable's own final price with the tax in it (120
     * of 100). Taken for a price without tax it went out as 144, though its
     * sizes and the cart cost 120.
     */
    public function testConfigurablePriceExcludingTaxIsNotTaxedTwiceWithFixedProductTaxesOn(): void
    {
        $formatter = $this->formatterWithTaxConfig(false, 2, 0.2);
        $prices = $this->catalogPrices(100.0, 100.0, false, parentFinal: 120.0);

        $this->assertSame(
            ['currency' => 'USD', 'current_price' => 120.0, 'price_incl_tax' => 120.0, 'price_excl_tax' => 100.0],
            $formatter->buildCustomerPriceEntry(
                $this->createConfigurableProductForPriceTest(557, 'SKU-557', 0.0, $prices),
                1,
                'USD',
                new \Emporiqa\ChatAssistant\Model\PriceAudience()
            )
        );
    }

    /**
     * Magento adds a fixed product tax to the regular price and takes it off
     * again, which can leave it a trace above the final price. At half a cent
     * in a second currency that must not become "was 5.03, now 5.02".
     */
    public function testTheTraceOfAFixedProductTaxIsNoReductionInASecondCurrency(): void
    {
        $formatter = $this->formatterWithTaxConfig(false, 1, 0.0, ['USD' => 1.0, 'EUR' => 0.5]);
        $prices = $this->catalogPrices(10.0499999999, 10.05, false, 0.0);

        $this->assertArrayNotHasKey('regular_price', $formatter->buildCustomerPriceEntry(
            $this->createConfigurableProductForPriceTest(557, 'SKU-557', 0.0, $prices),
            1,
            'EUR',
            new \Emporiqa\ChatAssistant\Model\PriceAudience()
        ));
    }

    /** @var float[] Final prices of the variations Magento prices the configurable by */
    private array $variationPrices = [];

    private function lowestPriceOptions(): LowestPriceOptionsProviderInterface&MockObject
    {
        $options = $this->createMock(LowestPriceOptionsProviderInterface::class);
        $options->method('getProducts')->willReturnCallback(fn () => array_map(function (float $value) {
            $price = $this->createMock(\Magento\Framework\Pricing\Price\PriceInterface::class);
            $price->method('getValue')->willReturn($value);
            $priceInfo = $this->createMock(\Magento\Framework\Pricing\PriceInfo\Base::class);
            $priceInfo->method('getPrice')->with('final_price')->willReturn($price);
            $variation = $this->createMock(Product::class);
            $variation->method('getPriceInfo')->willReturn($priceInfo);

            return $variation;
        }, $this->variationPrices));

        return $options;
    }

    /**
     * Price info of a configurable as Magento builds it: plain values, and
     * amounts by its own calculator and tax adjustment, for a visitor taxed
     * at $rate in a store whose own rate is 20%. $final is the final price of
     * its cheapest variation, $parentFinal its own when that differs.
     */
    private function catalogPrices(float $final, float $regular, bool $inclTax, float $rate = 0.2, ?float $parentFinal = null): \Magento\Framework\Pricing\PriceInfo\Base&MockObject
    {
        $this->variationPrices = [$final + 20, $final];
        $tax = $this->createMock(\Magento\Tax\Helper\Data::class);
        $tax->method('priceIncludesTax')->willReturn($inclTax);
        $tax->method('displayPriceIncludingTax')->willReturn(true);
        $catalogHelper = $this->createMock(TaxHelper::class);
        $catalogHelper->method('getTaxPrice')->willReturnCallback(
            fn ($product, $price, $withTax) => $price / ($inclTax ? 1.2 : 1) * ($withTax ? 1 + $rate : 1)
        );
        $priceInfo = $this->createMock(\Magento\Framework\Pricing\PriceInfo\Base::class);
        $priceInfo->method('getAdjustments')->willReturn(['tax' => new \Magento\Tax\Pricing\Adjustment($tax, $catalogHelper, 20)]);
        $saleable = $this->createMock(Product::class);
        $saleable->method('getPriceInfo')->willReturn($priceInfo);
        $amountFactory = $this->createMock(\Magento\Framework\Pricing\Amount\AmountFactory::class);
        $amountFactory->method('create')->willReturnCallback(
            fn ($amount, $adjustments) => new \Magento\Framework\Pricing\Amount\Base($amount, $adjustments)
        );
        $calculator = new \Magento\Framework\Pricing\Adjustment\Calculator($amountFactory);

        $price = function (float $value) use ($calculator, $saleable) {
            $price = $this->createMock(\Magento\Framework\Pricing\Price\PriceInterface::class);
            $price->method('getValue')->willReturn($value);
            $price->method('getAmount')->willReturn($calculator->getAmount($value, $saleable));

            return $price;
        };
        $priceInfo->method('getPrice')->willReturnMap([['final_price', $price($parentFinal ?? $final)], ['regular_price', $price($regular)]]);

        return $priceInfo;
    }

    /**
     * By schedule, a new configurable has no price in Magento's index yet
     * (its framework price is 0): it takes the whole price of its cheapest
     * variation on sale, without that variation's own quantity breaks.
     */
    public function testNewConfigurableTakesThePriceOfItsCheapestVariationOnSale(): void
    {
        [$parent, $first, $second] = $this->pricesOfConfigurable(
            $this->formatterWithTaxConfig(false, 2, 0.2),
            0.0,
            [[90.0, 90.0, 5], [100.0, 80.0, 5, [$this->createTierPriceStub(32000, 10, 70.0, 0)]], [10.0, 10.0, 0]],
        );

        $this->assertSame([[
            'currency' => 'USD',
            'current_price' => 96.0,
            'regular_price' => 120.0,
            'price_incl_tax' => 96.0,
            'price_excl_tax' => 80.0,
        ]], $parent);
        $this->assertArrayHasKey('tier_prices', $second[0]);
        $this->assertSame(108.0, $first[0]['current_price']);
    }

    public function testNewConfigurableIsPricedInEveryCurrencyAndWithoutTaxWhenTheShopShowsNone(): void
    {
        [$parent] = $this->pricesOfConfigurable(
            $this->formatterWithTaxConfig(false, 1, 0.2, ['USD' => 1.0, 'EUR' => 0.5]),
            0.0,
            [[90.0, 90.0, 5], [80.0, 80.0, 5]],
        );

        $this->assertSame(['USD' => 80.0, 'EUR' => 40.0], array_column($parent, 'current_price', 'currency'));
        $this->assertSame(['USD' => 96.0, 'EUR' => 48.0], array_column($parent, 'price_incl_tax', 'currency'));
    }

    /**
     * A price Magento gives stays, also above a variation's: a size chosen by
     * its quantity break or taxed in another class is no error. No price
     * stays none when nothing is on sale, or a size on sale has none.
     *
     * @dataProvider configurablePricesLeftAlone
     */
    public function testConfigurablePriceOfMagentoIsLeftAlone(float $parentPrice, array $sizes, array $expected): void
    {
        [$parent] = $this->pricesOfConfigurable($this->formatterWithTaxConfig(false, 1, 0.0), $parentPrice, $sizes);

        $this->assertSame($expected, $parent);
    }

    public static function configurablePricesLeftAlone(): array
    {
        return [
            'equal' => [62.0, [[62.0, 62.0, 5], [64.0, 64.0, 5]], [['currency' => 'USD', 'current_price' => 62.0]]],
            'higher' => [64.0, [[62.0, 62.0, 5], [64.0, 64.0, 5]], [['currency' => 'USD', 'current_price' => 64.0]]],
            'all sold out' => [0.0, [[62.0, 62.0, 0], [64.0, 64.0, 0]], []],
            'a size on sale without a price' => [0.0, [[0.0, 0.0, 5], [64.0, 64.0, 5]], []],
        ];
    }

    /**
     * @param array<int, array{0: float, 1: float, 2: int, 3?: array}> $sizes [price, final price, quantity, tiers]
     * @return array<int, array<int, array<string, mixed>>> price entries of the parent, then of each size
     */
    private function pricesOfConfigurable(ProductFormatter $formatter, float $parentPrice, array $sizes): array
    {
        $products = [];
        foreach ($sizes as $i => $size) {
            $products[100 + $i] = $this->createSimpleProduct(100 + $i, 'Size', 'SKU-' . $i, $size[0], $size[1], tierPrices: $size[3] ?? [], visibility: 1);
        }
        $parent = $this->createConfigurableProductForPriceTest(557, 'SKU-557', $parentPrice, children: array_values($products));
        $this->productRepository->method('getById')->willReturnCallback(fn ($id) => $products[(int) $id] ?? $parent);
        $this->stockRegistry->method('getStockItem')->willReturnCallback(function ($id) use ($sizes) {
            $stockItem = $this->createMock(StockItemInterface::class);
            $stockItem->method('getIsInStock')->willReturn($sizes[$id - 100][2] > 0);
            $stockItem->method('getManageStock')->willReturn(true);
            $stockItem->method('getQty')->willReturn($sizes[$id - 100][2]);

            return $stockItem;
        });

        return array_map(fn (array $event) => $event['data']['prices'][''], $formatter->format($parent));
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
    private function formatterWithTaxConfig(bool $catalogInclTax, int $displayType, float $taxRate, array $rates = ['USD' => 1.0], string $displayCurrency = 'USD', ?TaxHelper $taxHelper = null): ProductFormatter
    {
        $baseCurrency = $this->createMock(Currency::class);
        $baseCurrency->method('getRate')->willReturnCallback(fn (string $currency) => $rates[$currency]);
        $store = $this->createMock(Store::class);
        $store->method('getCurrentCurrencyCode')->willReturn($displayCurrency);
        $store->method('getBaseCurrencyCode')->willReturn('USD');
        $store->method('getAvailableCurrencyCodes')->willReturn(array_keys($rates));
        $store->method('getBaseCurrency')->willReturn($baseCurrency);
        $store->method('getWebsiteId')->willReturn('1');
        $store->method('getConfig')->willReturnMap([
            ['tax/calculation/price_includes_tax', $catalogInclTax ? '1' : '0'],
            ['tax/display/type', (string) $displayType],
        ]);
        $storeManager = $this->createMock(StoreManagerInterface::class);
        $storeManager->method('getStore')->willReturn($store);

        $flatRate = $this->createMock(TaxHelper::class);
        $flatRate->method('getTaxPrice')->willReturnCallback(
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
            $taxHelper ?? $flatRate,
            $this->configurableType,
            storefrontUrl: $this->storefrontUrl,
            lowestPriceOptions: $this->lowestPriceOptions(),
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
        array $child1Websites = ['1', '3'],
        ?int $deletedId = null,
    ): array {
        $notVisible = \Magento\Catalog\Model\Product\Visibility::VISIBILITY_NOT_VISIBLE;
        $child1 = $this->createSimpleProduct(101, 'Child 1', 'SKU-C1', 50.0, 50.0, $child1Websites, [], $notVisible, optionTexts: ['size' => $child1Size]);
        $child2 = $this->createSimpleProduct(102, 'Child 2', 'SKU-C2', 60.0, 60.0, ['1', '3'], [], $notVisible);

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
        $parent->method('getWebsiteIds')->willReturn(['1', '3']);

        $this->productRepository->method('getById')->willReturnCallback(
            function ($id) use ($parent, $child1, $child2, $deletedId) {
                if ((int) $id === $deletedId) {
                    throw new \Magento\Framework\Exception\NoSuchEntityException();
                }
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
     * A product with a page of its own, linked to a configurable product that
     * is still being prepared: the shop goes on selling it alone.
     *
     * @testWith [2, ["1"], 4, "product-101"]
     *           [1, ["1"], 1, "product-101"]
     *           [1, ["9"], 4, "product-101"]
     *           [1, ["1"], 4, "variation-101"]
     */
    public function testAVisibleProductIsAVariationOnlyWhileItsConfigurableIsShown(
        int $parentStatus,
        array $parentWebsites,
        int $parentVisibility,
        string $expected
    ): void {
        $product = $this->createSimpleProduct(101, 'Jacket', 'SKU-101', 50.0, 40.0);
        $parent = $this->createMock(Product::class);
        $parent->method('getStatus')->willReturn($parentStatus);
        $parent->method('getVisibility')->willReturn($parentVisibility);
        $parent->method('getWebsiteIds')->willReturn($parentWebsites);
        $parent->method('getTypeId')->willReturn('configurable');
        $this->configurableType->method('getParentIdsByChild')->willReturn(['42']);
        $this->productRepository->method('getById')
            ->willReturnCallback(fn ($id) => (int) $id === 42 ? $parent : $product);
        $this->stubUnmanagedStock();

        $isVariation = $expected === 'variation-101';
        $this->assertSame($isVariation ? [42] : [], $this->formatter->getParentIds($product));
        $this->assertSame(
            $expected,
            $this->formatter->formatAvailability($product)[0]['data']['identification_number']
        );
        if (!$isVariation) {
            $data = $this->formatter->format($product)[0]['data'];
            $this->assertSame('product-101', $data['identification_number']);
            $this->assertSame(40.0, $data['prices'][''][0]['current_price']);
        }
    }

    public function testAHiddenVariationStaysOneWhateverItsConfigurable(): void
    {
        $variation = $this->createSimpleProduct(101, 'M', 'SKU-101', 50.0, 50.0, visibility: 1);
        $this->configurableType->method('getParentIdsByChild')->willReturn(['42', '42']);
        $this->productRepository->expects($this->never())->method('getById');

        $this->assertSame([42], $this->formatter->getParentIds($variation));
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

    /**
     * A storefront request filters sold-out products out of the parts, so a
     * sold-out bundle had no price for a signed-in customer. One in stock
     * keeps the price Magento shows: it is not touched.
     *
     * @testWith [false, 45.0]
     *           [true, 30.0]
     */
    public function testASoldOutBundleIsPricedWithAllItsParts(bool $isSalable, float $expected): void
    {
        $filtered = true;
        $parts = $this->createMock(\Magento\Bundle\Model\ResourceModel\Selection\Collection::class);
        $parts->method('setFlag')->with('has_stock_status_filter', true)->willReturnSelf();
        $options = $this->createMock(\Magento\Bundle\Model\ResourceModel\Option\Collection::class);
        $options->method('appendSelections')->with($parts, false, false)->willReturnCallback(
            function () use (&$filtered): array {
                $filtered = false;
                return [];
            }
        );
        $type = $this->createMock(\Magento\Bundle\Model\Product\Type::class);
        $type->method('getOptionsIds')->willReturn([7]);
        $type->method('getOptionsCollection')->willReturn($options);
        $type->method('getSelectionsCollection')->with([7])->willReturn($parts);
        $priceModel = $this->createMock(\Magento\Bundle\Model\Product\Price::class);
        $priceModel->method('getTotalPrices')->willReturnCallback(function () use (&$filtered): float {
            return $filtered ? 30.0 : 45.0;
        });
        $bundle = $this->createMock(Product::class);
        $bundle->method('getTypeId')->willReturn('bundle');
        $bundle->method('getTypeInstance')->willReturn($type);
        $bundle->method('getPriceModel')->willReturn($priceModel);
        $bundle->method('isSalable')->willReturn($isSalable);

        $entry = $this->formatter->buildCustomerPriceEntry(
            $bundle,
            1,
            'USD',
            new \Emporiqa\ChatAssistant\Model\PriceAudience()
        );

        $this->assertSame($expected, $entry['current_price']);
    }

    /**
     * A bundle with a price of its own (100) goes out as "From" on its page: that
     * price and the cheapest choice of every required option, with the bundle's
     * special, group and tier percentages taken off both. It went out as 100, a
     * price nobody can buy it at. Without such an option its price is its own.
     *
     * @dataProvider fixedBundles
     * @param array<int, array{0: bool, 1: array<int, array{0: string, 1: float, 2: int, 3?: bool}>}> $options
     *     required, then per part: "fixed" or "percent", price, default quantity, salable
     * @param array<int, array{0: int, 1: int, 2: float}> $tiers customer group, quantity, percent off
     */
    public function testFixedBundleIsPricedWithItsCheapestRequiredParts(
        array $options,
        array $tiers,
        ?float $payPercent,
        array $expected,
        int $group = 0,
        float $price = 100.0
    ): void {
        $entry = $this->formatterWithTaxConfig(false, 1, 0.0)->buildCustomerPriceEntry(
            $this->fixedBundle($price, $options, $tiers, $payPercent),
            1,
            'USD',
            new \Emporiqa\ChatAssistant\Model\PriceAudience($group)
        );

        $this->assertEquals(['currency' => 'USD'] + $expected, $entry);
    }

    public static function fixedBundles(): array
    {
        $part = [[true, [['fixed', 50.0, 1]]]];
        $tiers = [[2, 1, 20.0], [32000, 5, 10.0]];
        $tier = fn (float $price): array => [['min_quantity' => 5, 'price' => $price]];

        return [
            'a required part' => [$part, [], null, ['current_price' => 150.0]],
            'the group pays 20 % less' => [$part, [[2, 1, 20.0]], null, ['current_price' => 120.0, 'regular_price' => 150.0], 2],
            'a guest does not' => [$part, $tiers, null, ['current_price' => 150.0, 'tier_prices' => $tier(135.0)]],
            'special price' => [$part, [], 80.0, ['current_price' => 120.0, 'regular_price' => 150.0]],
            'a part in percent' => [[[true, [['percent', 10.0, 1]]]], [], null, ['current_price' => 110.0]],
            'a part in percent, special price' => [[[true, [['percent', 10.0, 1]]]], [], 80.0, ['current_price' => 88.0, 'regular_price' => 110.0]],
            'the cheapest of each required option' => [
                [
                    [true, [['fixed', 50.0, 1], ['fixed', 30.0, 2], ['percent', 40.0, 1]]],
                    [false, [['fixed', 5.0, 1]]],
                    [true, [['fixed', 7.0, 1]]],
                ],
                [],
                null,
                ['current_price' => 147.0],
            ],
            'default quantity 3' => [[[true, [['fixed', 10.0, 3]]]], [], null, ['current_price' => 130.0]],
            'a sold-out part' => [[[true, [['fixed', 10.0, 1, false], ['fixed', 50.0, 1]]]], [], null, ['current_price' => 150.0]],
            'no price of its own' => [$part, [], 80.0, ['current_price' => 40.0, 'regular_price' => 50.0], 0, 0.0],
            'only an optional part' => [[[false, [['fixed', 50.0, 1]]]], $tiers, null, ['current_price' => 100.0, 'tier_prices' => $tier(90.0)]],
            'parts without a price' => [[[true, [['fixed', 0.0, 1]]]], $tiers, 80.0, ['current_price' => 80.0, 'regular_price' => 100.0]],
        ];
    }

    /**
     * Without a discount the two sums are one, to the last digit: at half a cent
     * PHP 8.4 and later round 185.145 down and 185.14500000000001 up, which went
     * out as "was 185.15, now 185.14".
     */
    public function testAPartInPercentIsNoReduction(): void
    {
        $options = [[true, [['percent', 37.5, 3]]], [true, [['fixed', 10.25, 2]]]];

        $entry = $this->formatterWithTaxConfig(false, 1, 0.0)->buildCustomerPriceEntry(
            $this->fixedBundle(77.48, $options, [], null),
            1,
            'USD',
            new \Emporiqa\ChatAssistant\Model\PriceAudience()
        );

        $this->assertArrayNotHasKey('regular_price', $entry);
        $this->assertEqualsWithDelta(185.145, $entry['current_price'], 0.0051);
    }

    /**
     * The same bundle where catalog prices include tax or not, in a second
     * currency, and sold out: still with its parts. The product itself keeps its
     * own tiers for the next currency.
     */
    public function testFixedBundleWithTaxInASecondCurrencyAndSoldOut(): void
    {
        $guest = new \Emporiqa\ChatAssistant\Model\PriceAudience();
        $rates = ['USD' => 1.0, 'EUR' => 0.5];
        $bundle = $this->fixedBundle(100.0, [[true, [['fixed', 50.0, 1]]]], [[32000, 5, 10.0]], null, false);

        foreach ([[true, 75.0, 62.5], [false, 90.0, 75.0]] as [$catalogInclTax, $inclTax, $exclTax]) {
            $this->assertEquals(
                [
                    'currency' => 'EUR',
                    'current_price' => $inclTax,
                    'price_incl_tax' => $inclTax,
                    'price_excl_tax' => $exclTax,
                    'tier_prices' => [['min_quantity' => 5, 'price' => $inclTax * 0.9]],
                ],
                $this->formatterWithTaxConfig($catalogInclTax, 2, 0.2, $rates)->buildCustomerPriceEntry($bundle, 1, 'EUR', $guest)
            );
        }
        $this->assertEquals(90.0, $bundle->getData('tier_price')[0]['website_price']);
    }

    /** Priced by Magento's own bundle price model; only its options are made up. */
    private function fixedBundle(float $price, array $options, array $tiers, ?float $payPercent, bool $isSalable = true): Product
    {
        $optionModels = [];
        foreach ($options as [$required, $parts]) {
            $optionModels[] = new \Magento\Framework\DataObject([
                'required' => $required ? '1' : '0',
                'selections' => array_map(function (array $part): Product&MockObject {
                    $selection = $this->getMockBuilder(Product::class)
                        ->disableOriginalConstructor()
                        ->onlyMethods(['isSalable'])
                        ->getMock();
                    $selection->method('isSalable')->willReturn($part[3] ?? true);

                    return $selection->setData([
                        'selection_price_type' => $part[0] === 'percent' ? '1' : '0',
                        'selection_price_value' => (string) $part[1],
                        'selection_qty' => (string) $part[2],
                    ]);
                }, $parts),
            ]);
        }
        $collection = $this->createMock(\Magento\Bundle\Model\ResourceModel\Option\Collection::class);
        // A sold-out bundle has its parts only once they were asked for without the stock filter.
        $collection->method('appendSelections')->willReturnCallback(function ($parts) use ($optionModels, $isSalable, &$loaded) {
            $loaded = $loaded || $isSalable || $parts->getFlag('has_stock_status_filter');
            return $loaded ? $optionModels : [];
        });
        $selections = $this->createMock(\Magento\Bundle\Model\ResourceModel\Selection\Collection::class);
        $selections->method('setFlag')->willReturnCallback(function () use ($selections) {
            $selections->method('getFlag')->willReturn(true);
            return $selections;
        });
        $type = $this->createMock(\Magento\Bundle\Model\Product\Type::class);
        $type->method('getOptionsIds')->willReturn([7]);
        $type->method('getOptionsCollection')->willReturn($collection);
        $type->method('getSelectionsCollection')->willReturn($selections);

        $allGroups = $this->createMock(\Magento\Customer\Api\Data\GroupInterface::class);
        $allGroups->method('getId')->willReturn(32000);
        $groups = $this->createMock(\Magento\Customer\Api\GroupManagementInterface::class);
        $groups->method('getAllCustomersGroup')->willReturn($allGroups);
        $dates = $this->createMock(TimezoneInterface::class);
        $dates->method('isScopeDateInInterval')->willReturn(true);
        $priceModel = (new ObjectManagerHelper($this))->getObject(
            \Magento\Bundle\Model\Product\Price::class,
            ['groupManagement' => $groups, 'localeDate' => $dates]
        );

        $bundle = new class extends Product {
            public function __construct(public ?\Magento\Bundle\Model\Product\Price $model = null, public mixed $type = null)
            {
            }

            public function getPriceModel()
            {
                return $this->model;
            }

            public function getTypeInstance()
            {
                return $this->type;
            }

            public function isSalable()
            {
                return $this->getData('salable');
            }

            public function getTierPrices()
            {
                return array_map(fn (array $tier) => new class ($tier) {
                    public function __construct(private array $tier)
                    {
                    }

                    public function getCustomerGroupId(): int
                    {
                        return $this->tier['cust_group'];
                    }

                    public function getQty(): int
                    {
                        return $this->tier['price_qty'];
                    }

                    public function getValue(): float
                    {
                        return $this->tier['website_price'];
                    }
                }, $this->getData('tier_price'));
            }
        };
        $bundle->model = $priceModel;
        $bundle->type = $type;

        return $bundle->setData([
            'type_id' => 'bundle',
            'store_id' => 1,
            'price_type' => '1',
            'price' => (string) $price,
            'special_price' => $payPercent,
            'salable' => $isSalable,
            'tier_price' => array_map(fn (array $tier): array => [
                'cust_group' => $tier[0],
                'price_qty' => $tier[1],
                'percentage_value' => $tier[2],
                'website_price' => $price * (1 - $tier[2] / 100),
            ], $tiers),
        ]);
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

    /** US clothing sizes start at 0, and PHP counts "0" as empty. */
    public function testAnOptionNamedZeroIsSent(): void
    {
        $byId = $this->formatTwoChildConfigurable(child1Size: '0');

        $this->assertSame('Configurable Product - 0', $byId['variation-101']['names']['']['en-us']);
        $this->assertSame(['Size' => '0'], $byId['variation-101']['attributes']['']['en-us']);
    }

    /**
     * Magento's cart refuses a size on a website it was taken off, whatever websites the parent is on.
     */
    public function testAVariationIsSentOnlyForItsOwnWebsites(): void
    {
        $this->formatter = $this->multiWebsiteFormatter($this->storefrontUrl);

        $byId = $this->formatTwoChildConfigurable(child1Websites: ['1']);

        $this->assertSame(['base', 'eu'], $byId['product-42']['channels']);
        $this->assertSame(['base'], $byId['variation-101']['channels']);
        $this->assertSame(['base'], array_keys($byId['variation-101']['prices']));
        $this->assertSame(['base', 'eu'], $byId['variation-102']['channels']);
    }

    public function testASpecNamedZeroIsSentAndSpecsWithoutAnOptionAreNot(): void
    {
        $specs = $this->specsOf(
            [
                $this->attribute('size', 'select', 'Size'),
                $this->attribute('fit', 'select', 'Fit'),
                $this->attribute('colour', 'select', 'Colour'),
                $this->attribute('links', 'multiselect', 'Links'),
            ],
            [],
            ['size' => '0', 'fit' => false, 'colour' => '', 'links' => []],
        );

        $this->assertSame(['Size' => '0'], $specs);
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

    private function createSimpleProduct(int $id, string $name, string $sku, float $price, float $finalPrice, array $websiteIds = ['1'], array $tierPrices = [], int $visibility = 4, ?string $ownUrl = null, array $attributes = [], array $data = [], array $optionTexts = [], string $description = '<p>A test product</p>', string $shortDescription = '', array $categoryIds = []): Product&MockObject
    {
        $product = $this->getMockBuilder(Product::class)
            ->disableOriginalConstructor()
            ->addMethods(['getDescription', 'getShortDescription'])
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
        $product->method('getShortDescription')->willReturn($shortDescription);
        $product->method('getStatus')->willReturn(1);
        $product->method('getVisibility')->willReturn($visibility); // default 4 = VISIBILITY_BOTH (catalog + search)
        $product->method('getData')->willReturnCallback(fn ($key = '') => $data[$key] ?? null);
        $product->method('isAvailable')->willReturn(true);
        $product->method('getCategoryIds')->willReturn($categoryIds);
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

    private function createConfigurableProductForPriceTest(int $id, string $sku, float $finalPriceInDisplayCurrency, ?MockObject $priceInfo = null, array $children = []): Product&MockObject
    {
        $typeInstance = $this->createMock(\Magento\ConfigurableProduct\Model\Product\Type\Configurable::class);
        $typeInstance->method('getUsedProducts')->willReturn($children);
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
        $this->variationPrices = $this->variationPrices ?: [$priceInfo->getPrice('final_price')->getValue()];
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
