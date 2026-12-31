<?php

declare(strict_types=1);

namespace Emporiqa\ChatAssistant\Test\Unit\Model\Actions;

use Emporiqa\ChatAssistant\Model\Actions\CustomerPrices;
use Emporiqa\ChatAssistant\Model\Config;
use Emporiqa\ChatAssistant\Model\PriceAudience;
use Emporiqa\ChatAssistant\Model\ProductFormatter;
use Emporiqa\ChatAssistant\Model\StorefrontProducts;
use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Catalog\Model\Product;
use Magento\ConfigurableProduct\Model\Product\Type\Configurable;
use Magento\Customer\Api\CustomerRepositoryInterface;
use Magento\Customer\Api\Data\AddressInterface;
use Magento\Customer\Api\Data\CustomerInterface;
use Magento\Customer\Api\Data\GroupInterface;
use Magento\Customer\Api\GroupRepositoryInterface;
use Magento\Customer\Model\Address;
use Magento\Customer\Model\AddressFactory;
use Magento\Customer\Model\Config\Share;
use Magento\Customer\Model\Session as CustomerSession;
use Magento\Framework\App\Area;
use Magento\Framework\App\State;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Store\Model\App\Emulation;
use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;
use Magento\Store\Model\Website;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * customer_prices: prices as one customer, for products they can see, with
 * the store view and customer group swapped in only for the computation.
 * Unknown customers and customers of another website are not_found; a
 * known customer who can see none of the products is found with no products; a
 * request without a customer is refused before anything is loaded.
 */
class CustomerPricesTest extends TestCase
{
    private const GROUP = 4;

    private CustomerPrices $prices;
    private CustomerRepositoryInterface&MockObject $customers;
    private ProductRepositoryInterface&MockObject $products;
    private ProductFormatter&MockObject $formatter;
    private Emulation&MockObject $emulation;
    private CustomerSession&MockObject $session;
    private Configurable&MockObject $configurable;
    private Share&MockObject $share;
    /** @var array<string, mixed> */
    private array $sessionData = [];
    /** @var PriceAudience[] */
    private array $audiences = [];
    /** @var array<int, mixed> the session's group while each price was computed */
    private array $groupsDuring = [];
    private string $area = Area::AREA_WEBAPI_REST;
    /** @var string[] the area while each price was computed */
    private array $areasDuring = [];
    private bool $inclTax = false;

    protected function setUp(): void
    {
        $config = $this->createMock(Config::class);
        $config->method('getEnabledStoreViewIds')->willReturn([1, 4]);
        $config->method('getChannel')->willReturnMap([[1, 'base'], [4, 'eu']]);
        $config->method('getLanguageCode')->willReturnMap([[1, 'en-us'], [4, 'en-us']]);

        $stores = [];
        foreach ([1 => 1, 4 => 3] as $storeId => $websiteId) {
            $store = $this->createMock(Store::class);
            $store->method('getId')->willReturn($storeId);
            $store->method('getIsActive')->willReturn(true);
            $store->method('getWebsiteId')->willReturn($websiteId);
            $store->method('getAvailableCurrencyCodes')->willReturn($websiteId === 1 ? ['USD', 'EUR'] : ['EUR']);
            $store->method('getDefaultCurrencyCode')->willReturn($websiteId === 1 ? 'USD' : 'EUR');
            $stores[$storeId] = $store;
        }
        $storeManager = $this->createMock(StoreManagerInterface::class);
        $storeManager->method('getStore')->willReturnCallback(fn ($id) => $stores[(int) $id]);
        $storeManager->method('getWebsite')->willReturnCallback(function ($websiteId) {
            $website = $this->createMock(Website::class);
            $website->method('getDefaultGroupId')->willReturn((int) $websiteId);
            return $website;
        });
        $storeManager->method('getGroup')->willReturnCallback(function ($groupId) {
            $group = $this->createMock(\Magento\Store\Model\Group::class);
            $group->method('getDefaultStoreId')->willReturn((int) $groupId === 1 ? 1 : 4);
            return $group;
        });

        $this->customers = $this->createMock(CustomerRepositoryInterface::class);
        $group = $this->createMock(GroupInterface::class);
        $group->method('getTaxClassId')->willReturn(3);
        $groups = $this->createMock(GroupRepositoryInterface::class);
        $groups->method('getById')->willReturn($group);
        $addressFactory = $this->createMock(AddressFactory::class);
        $addressFactory->method('create')->willReturnCallback(function () {
            return $this->getMockBuilder(Address::class)
                ->disableOriginalConstructor()
                ->onlyMethods([])
                ->getMock();
        });
        $this->share = $this->createMock(Share::class);
        $this->share->method('isWebsiteScope')->willReturn(true);
        $this->products = $this->createMock(ProductRepositoryInterface::class);
        $this->configurable = $this->createMock(Configurable::class);
        $this->formatter = $this->createMock(ProductFormatter::class);
        $this->formatter->method('displaysPricesInclTax')->willReturnCallback(fn () => $this->inclTax);
        $this->emulation = $this->createMock(Emulation::class);

        $this->session = $this->getMockBuilder(CustomerSession::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getData', 'setCustomerGroupId'])
            ->getMock();
        $this->session->method('getData')->willReturnCallback(function ($key, $clear = false) {
            $value = $this->sessionData[$key] ?? null;
            if ($clear) {
                unset($this->sessionData[$key]);
            }
            return $value;
        });
        $this->session->method('setCustomerGroupId')->willReturnCallback(function ($id) {
            $this->sessionData['customer_group_id'] = $id;
            return $this->session;
        });

        // As up to Magento 2.4.6: the area comes back after an \Exception, not after an \Error.
        $appState = $this->createMock(State::class);
        $appState->method('emulateAreaCode')->willReturnCallback(function (string $area, callable $callback): array {
            [$before, $this->area] = [$this->area, $area];
            try {
                $result = $callback();
            } catch (\Exception $e) {
                $this->area = $before;
                throw $e;
            }
            $this->area = $before;
            return $result;
        });

        $this->prices = new CustomerPrices(
            $config,
            $storeManager,
            $this->customers,
            $groups,
            $addressFactory,
            $this->share,
            $this->configurable,
            $this->formatter,
            $this->emulation,
            $this->session,
            new StorefrontProducts($this->products, $storeManager),
            $appState,
        );
    }

    private function customer(int $websiteId = 1, ?string $country = null): void
    {
        $customer = $this->createMock(CustomerInterface::class);
        $customer->method('getGroupId')->willReturn(self::GROUP);
        $customer->method('getWebsiteId')->willReturn($websiteId);
        $addresses = [];
        if ($country !== null) {
            $address = $this->createMock(AddressInterface::class);
            $address->method('isDefaultShipping')->willReturn(true);
            $address->method('isDefaultBilling')->willReturn(true);
            $address->method('getCountryId')->willReturn($country);
            $address->method('getPostcode')->willReturn('10115');
            $addresses[] = $address;
        }
        $customer->method('getAddresses')->willReturn($addresses);
        $this->customers->method('getById')->willReturnCallback(function ($id) use ($customer) {
            if ((int) $id !== 77) {
                throw new NoSuchEntityException();
            }
            return $customer;
        });
    }

    /**
     * @param array<int, array{visibility?: int, status?: int, websites?: int[], type?: string}> $catalog
     */
    private function catalog(array $catalog): void
    {
        $this->products->method('getById')->willReturnCallback(function ($id) use ($catalog) {
            if (!isset($catalog[(int) $id])) {
                throw new NoSuchEntityException();
            }
            $spec = $catalog[(int) $id];
            $product = $this->getMockBuilder(Product::class)
                ->disableOriginalConstructor()
                ->onlyMethods(['getId', 'getVisibility', 'getStatus', 'getWebsiteIds', 'getTypeId'])
                ->getMock();
            $product->method('getId')->willReturn((int) $id);
            $product->method('getVisibility')->willReturn($spec['visibility'] ?? 4);
            $product->method('getStatus')->willReturn($spec['status'] ?? 1);
            $product->method('getWebsiteIds')->willReturn($spec['websites'] ?? [1, 3]);
            $product->method('getTypeId')->willReturn($spec['type'] ?? 'simple');
            return $product;
        });
        $this->formatter->method('buildCustomerPriceEntry')->willReturnCallback(
            function (Product $product, int $storeId, string $currency, PriceAudience $audience) {
                $this->audiences[] = $audience;
                $this->groupsDuring[] = $this->sessionData['customer_group_id'] ?? null;
                $this->areasDuring[] = $this->area;
                return ['currency' => $currency, 'current_price' => 10.0 + $product->getId()];
            }
        );
    }

    private function request(array $override = []): array
    {
        return $override + [
            'rule' => 'customer_prices',
            'request_id' => 'r-1',
            'currency' => 'USD',
            'country' => 'US',
            'channel' => 'base',
            'language' => 'en',
            'customer' => ['id' => '77'],
            'products' => ['product-1'],
        ];
    }

    public function testPricesAsTheCustomerInTheRequestedCurrency(): void
    {
        $this->customer();
        $this->catalog([1 => []]);

        $answer = $this->prices->handle($this->request(['currency' => 'EUR']));

        $this->assertSame('found', $answer['status']);
        $this->assertSame('EUR', $answer['data']['currency']);
        $this->assertFalse($answer['data']['prices_include_tax']);
        $this->assertSame(['current_price' => 11.0, 'prices_include_tax' => false], $answer['data']['products']['product-1']);
        $this->assertSame(self::GROUP, $this->audiences[0]->groupId);
        $this->assertSame(3, $this->audiences[0]->customerTaxClassId);
    }

    public function testTheSessionGroupIsSwappedInAndRestored(): void
    {
        $this->customer();
        $this->catalog([1 => []]);
        $this->formatter->expects($this->once())->method('buildCustomerPriceEntry');
        $this->emulation->expects($this->once())->method('startEnvironmentEmulation')->with(1);
        $this->emulation->expects($this->once())->method('stopEnvironmentEmulation');

        $this->prices->handle($this->request());

        $this->assertSame([self::GROUP], $this->groupsDuring);
        $this->assertArrayNotHasKey('customer_group_id', $this->sessionData);
    }

    public function testContextIsRestoredWhenTheComputationThrows(): void
    {
        $this->customer();
        $this->sessionData['customer_group_id'] = 1;
        $this->products->method('getById')->willThrowException(new \RuntimeException('db down'));
        $this->emulation->expects($this->once())->method('stopEnvironmentEmulation');

        try {
            $this->prices->handle($this->request());
            $this->fail('the error reaches the endpoint, which answers internal');
        } catch (\RuntimeException $e) {
            $this->assertSame('db down', $e->getMessage());
        }

        $this->assertSame(1, $this->sessionData['customer_group_id']);
    }

    /**
     * From Magento 2.4.9 the session says "guest" in the REST area, whatever
     * group it holds: a wholesale customer was quoted the public price of a
     * configurable or bundle product.
     *
     * @testWith ["webapi_rest"]
     *           ["frontend"]
     */
    public function testPricesAreReadInTheStorefrontArea(string $area): void
    {
        $this->area = $area;
        $this->customer();
        $this->catalog([1 => []]);
        $this->formatter->expects($this->once())->method('buildCustomerPriceEntry');

        $this->prices->handle($this->request());

        $this->assertSame([Area::AREA_FRONTEND], $this->areasDuring);
        $this->assertSame($area, $this->area);
    }

    /**
     * The area, store view and group come back after a PHP error too, and the
     * log still names the place that broke.
     */
    public function testContextIsRestoredAfterAnError(): void
    {
        $this->customer();
        $this->sessionData['customer_group_id'] = 1;
        $error = new \TypeError('broken extension');
        $this->products->method('getById')->willThrowException($error);
        $this->emulation->expects($this->once())->method('stopEnvironmentEmulation');

        try {
            $this->prices->handle($this->request());
            $this->fail('the error reaches the endpoint, which answers internal');
        } catch (\ErrorException $e) {
            $this->assertSame([$error->getFile(), $error->getLine()], [$e->getFile(), $e->getLine()]);
            $this->assertSame($error, $e->getPrevious());
        }

        $this->assertSame(Area::AREA_WEBAPI_REST, $this->area);
        $this->assertSame(1, $this->sessionData['customer_group_id']);
    }

    public function testHiddenDisabledOtherWebsiteAndUnknownProductsAreLeftOut(): void
    {
        $this->customer();
        $this->catalog([
            1 => [],
            2 => ['visibility' => 1],
            3 => ['status' => 2],
            5 => ['websites' => [3]],
        ]);

        $answer = $this->prices->handle($this->request([
            'products' => ['product-1', 'product-2', 'product-3', 'product-4', 'product-5'],
        ]));

        $this->assertSame(['product-1'], array_keys($answer['data']['products']));
    }

    /**
     * A known customer who can see none of the products is still found, with
     * an empty products object: not_found is only for an unknown customer.
     */
    public function testOnlyHiddenProductsAnswerFoundWithNoProducts(): void
    {
        $this->customer();
        $this->catalog([2 => ['visibility' => 1], 3 => ['status' => 2]]);

        $answer = $this->prices->handle($this->request(['products' => ['product-2', 'product-3', 'variation-9']]));

        $this->assertSame('found', $answer['status']);
        $this->assertSame('USD', $answer['data']['currency']);
        $this->assertTrue($answer['data']['prices_include_tax']);
        $this->assertSame('{}', json_encode($answer['data']['products']));
    }

    public function testAConfigurableListsItsVisibleVariations(): void
    {
        $this->customer();
        $this->catalog([1 => ['type' => 'configurable'], 11 => ['visibility' => 1], 12 => ['visibility' => 1, 'status' => 2]]);
        $children = [];
        foreach ([11, 12] as $id) {
            $child = $this->createMock(Product::class);
            $child->method('getId')->willReturn($id);
            $children[] = $child;
        }
        $this->configurable->method('getUsedProducts')->willReturn($children);

        $product = $this->prices->handle($this->request())['data']['products']['product-1'];

        $this->assertSame(['variation-11' => ['current_price' => 21.0, 'prices_include_tax' => false]], $product['variations']);
    }

    public function testAVariationNeedsAVisibleParent(): void
    {
        $this->customer();
        $this->catalog([1 => ['type' => 'configurable'], 2 => ['type' => 'configurable', 'visibility' => 1], 11 => ['visibility' => 1], 12 => ['visibility' => 1]]);
        $this->configurable->method('getParentIdsByChild')->willReturnMap([[11, [1]], [12, [2]]]);

        $answer = $this->prices->handle($this->request(['products' => ['variation-11', 'variation-12']]));

        $this->assertSame(['variation-11'], array_keys($answer['data']['products']));
    }

    public function testUnknownCustomerIsNotFound(): void
    {
        $this->customer();
        $this->catalog([1 => []]);

        $this->assertSame(['status' => 'not_found'], $this->prices->handle($this->request(['customer' => ['id' => '78']])));
    }

    public function testACustomerOfAnotherWebsiteIsNotFoundThere(): void
    {
        $this->customer(1);
        $this->catalog([1 => []]);

        $this->assertSame(['status' => 'not_found'], $this->prices->handle($this->request(['channel' => 'eu'])));
    }

    public function testWithoutACustomerNothingIsLoaded(): void
    {
        $this->customers->expects($this->never())->method('getById');
        $this->products->expects($this->never())->method('getById');

        foreach ([['customer' => null], ['customer' => ['id' => 'abc']], ['customer' => ['id' => '0']]] as $override) {
            $this->assertSame(
                ['status' => 'rejected', 'message_code' => 'identity_required'],
                $this->prices->handle($this->request($override))
            );
        }
    }

    public function testMalformedOrTooManyIdsAreRejected(): void
    {
        $this->products->expects($this->never())->method('getById');
        $tooMany = array_map(fn ($i) => 'product-' . $i, range(1, CustomerPrices::MAX_PRODUCTS + 1));

        foreach ([[], ['sku-1'], [42], $tooMany] as $ids) {
            $this->assertSame('rejected', $this->prices->handle($this->request(['products' => $ids]))['status']);
        }
    }

    public function testTheDefaultAddressDecidesTheTaxCountryOverTheRequest(): void
    {
        $this->customer(3, 'DE');
        $this->catalog([1 => []]);

        $this->prices->handle($this->request(['channel' => 'eu', 'country' => 'FR', 'currency' => 'USD']));

        $this->assertSame('DE', $this->audiences[0]->shippingAddress->getCountryId());
        $this->assertSame('DE', $this->audiences[0]->billingAddress->getCountryId());
    }

    public function testWithoutAnAddressTheRequestedCountryIsUsed(): void
    {
        $this->customer();
        $this->catalog([1 => []]);

        $answer = $this->prices->handle($this->request(['country' => 'fr', 'currency' => 'GBP']));

        $this->assertSame('FR', $this->audiences[0]->shippingAddress->getCountryId());
        // A currency the store view does not offer falls back to its default.
        $this->assertSame('USD', $answer['data']['currency']);
    }

    /**
     * Every product and variation entry says whether its prices include
     * tax; the top-level flag is true only when all of them do.
     */
    public function testEachEntryAndTheAnswerSayWhetherPricesIncludeTax(): void
    {
        $this->inclTax = true;
        $this->customer();
        $this->catalog([1 => ['type' => 'configurable'], 2 => [], 11 => ['visibility' => 1]]);
        $child = $this->createMock(Product::class);
        $child->method('getId')->willReturn(11);
        $this->configurable->method('getUsedProducts')->willReturn([$child]);

        $data = $this->prices->handle($this->request(['products' => ['product-1', 'product-2']]))['data'];

        $this->assertTrue($data['prices_include_tax']);
        $this->assertTrue($data['products']['product-1']['prices_include_tax']);
        $this->assertTrue($data['products']['product-1']['variations']['variation-11']['prices_include_tax']);
        $this->assertTrue($data['products']['product-2']['prices_include_tax']);

        $this->inclTax = false;
        $this->assertFalse($this->prices->handle($this->request())['data']['prices_include_tax']);
    }
}
