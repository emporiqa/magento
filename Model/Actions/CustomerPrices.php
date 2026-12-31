<?php

declare(strict_types=1);

namespace Emporiqa\ChatAssistant\Model\Actions;

use Emporiqa\ChatAssistant\Model\Config;
use Emporiqa\ChatAssistant\Model\PriceAudience;
use Emporiqa\ChatAssistant\Model\ProductFormatter;
use Emporiqa\ChatAssistant\Model\StorefrontProducts;
use Magento\Catalog\Model\Product;
use Magento\ConfigurableProduct\Model\Product\Type\Configurable;
use Magento\Customer\Api\CustomerRepositoryInterface;
use Magento\Customer\Api\Data\AddressInterface;
use Magento\Customer\Api\Data\CustomerInterface;
use Magento\Customer\Api\GroupRepositoryInterface;
use Magento\Customer\Model\Address\AbstractAddress;
use Magento\Customer\Model\AddressFactory;
use Magento\Customer\Model\Config\Share;
use Magento\Customer\Model\Session as CustomerSession;
use Magento\Framework\App\Area;
use Magento\Framework\App\ObjectManager;
use Magento\Framework\App\State;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Store\Api\Data\StoreInterface;
use Magento\Store\Model\App\Emulation;
use Magento\Store\Model\StoreManagerInterface;

/**
 * The `customer_prices` action: what one signed-in customer pays for up to
 * 20 products, computed by Magento's own price engine as that customer:
 * their group's group prices, tier prices and catalog price rules, special
 * prices on their dates, and tax for their tax class and default address
 * (the requested country when they have none), shown with or without tax
 * as the store view does.
 *
 * Read-only. The store view and the customer group are swapped in for the
 * computation and always restored; nothing is saved and no cart is touched.
 * Products the customer cannot see in that store view are left out, never
 * reported as such. The answer carries prices only, nothing about the
 * customer, and product-level prices only: cart rules and coupons are not
 * part of it.
 */
class CustomerPrices
{
    public const MAX_PRODUCTS = 20;

    /** The ids the sync sends: product-123, variation-456 (a bare number is a product). */
    private const ID_PATTERN = '/^(?:(product|variation)-)?([1-9][0-9]{0,9})$/D';

    /** Answers stay under the 64 KB envelope limit; variations go first if not. */
    private const MAX_BYTES = 60000;

    private const ENTRY_FIELDS = ['current_price', 'regular_price', 'price_incl_tax', 'price_excl_tax', 'tier_prices'];

    public function __construct(
        private Config $config,
        private StoreManagerInterface $storeManager,
        private CustomerRepositoryInterface $customerRepository,
        private GroupRepositoryInterface $groupRepository,
        private AddressFactory $addressFactory,
        private Share $shareConfig,
        private Configurable $configurableType,
        private ProductFormatter $productFormatter,
        private Emulation $emulation,
        private CustomerSession $customerSession,
        private StorefrontProducts $storefrontProducts,
        private ?State $appState = null,
    ) {}

    /**
     * @param array<string, mixed> $payload decoded, signature-verified request body
     * @return array<string, mixed> response envelope
     */
    public function handle(array $payload): array
    {
        $customerId = $this->customerId($payload);
        if ($customerId <= 0) {
            return ['status' => 'rejected', 'message_code' => 'identity_required'];
        }
        $ids = $payload['products'] ?? null;
        if (!is_array($ids) || $ids === []) {
            return ['status' => 'rejected', 'message_code' => 'missing_field'];
        }
        $requested = [];
        foreach (array_values($ids) as $id) {
            if (!is_string($id) || !preg_match(self::ID_PATTERN, $id, $m)) {
                return ['status' => 'rejected', 'message_code' => 'invalid_field'];
            }
            $requested[$id] = [$m[1] === 'variation' ? 'variation' : 'product', (int) $m[2]];
        }
        if (count($ids) > self::MAX_PRODUCTS) {
            return ['status' => 'rejected', 'message_code' => 'invalid_field'];
        }

        $store = $this->resolveStore($this->text($payload, 'channel'), $this->text($payload, 'language'));
        if ($store === null) {
            return ['status' => 'rejected', 'message_code' => 'invalid_field'];
        }
        $customer = $this->findCustomer($customerId, (int) $store->getWebsiteId());
        if ($customer === null) {
            return ['status' => 'not_found'];
        }

        $storeId = (int) $store->getId();
        $currency = $this->currency($store, strtoupper($this->text($payload, 'currency')));
        $audience = $this->audience($customer, strtoupper($this->text($payload, 'country')));

        $previousGroup = $this->customerSession->getData('customer_group_id');
        $this->emulation->startEnvironmentEmulation($storeId, Area::AREA_FRONTEND, true);
        try {
            // The pricing framework (configurable and bundle prices) reads the
            // group from the session, not the product.
            $this->customerSession->setCustomerGroupId($audience->groupId);
            $products = $this->inStorefrontArea(function () use ($requested, $storeId, $currency, $audience): array {
                $products = [];
                foreach ($requested as $key => [$kind, $id]) {
                    $entry = $kind === 'variation'
                        ? $this->variationEntry($id, $storeId, $currency, $audience)
                        : $this->productEntry($id, $storeId, $currency, $audience);
                    if ($entry !== null) {
                        $products[$key] = $entry;
                    }
                }

                return $products;
            });
        } finally {
            if ($previousGroup === null) {
                $this->customerSession->getData('customer_group_id', true);
            } else {
                $this->customerSession->setCustomerGroupId($previousGroup);
            }
            $this->emulation->stopEnvironmentEmulation();
        }

        $allInclTax = true;
        array_walk_recursive($products, function ($value, $key) use (&$allInclTax) {
            $allInclTax = $allInclTax && ($key !== 'prices_include_tax' || $value === true);
        });

        $data = $this->fit([
            'currency' => $currency,
            'prices_include_tax' => $allInclTax,
            'products' => $products,
        ]);
        // None visible is still a found customer; an empty map must encode as {}.
        if ($data['products'] === []) {
            $data['products'] = new \stdClass();
        }

        return ['status' => 'found', 'data' => $data];
    }

    /**
     * From Magento 2.4.9 the session answers "guest" in the REST area, whatever
     * group it holds, so the prices are read as on the storefront.
     */
    private function inStorefrontArea(\Closure $prices): array
    {
        $this->appState ??= ObjectManager::getInstance()->get(State::class);

        return $this->appState->emulateAreaCode(Area::AREA_FRONTEND, function () use ($prices): array {
            try {
                return $prices();
            } catch (\Error $e) {
                // Up to Magento 2.4.6 the emulated area stays set after an \Error.
                throw new \ErrorException($e->getMessage(), 0, E_ERROR, $e->getFile(), $e->getLine(), $e);
            }
        });
    }

    public function customerId(array $payload): int
    {
        $id = $payload['customer']['id'] ?? null;
        if (is_int($id) || (is_string($id) && ctype_digit($id) && strlen($id) <= 10)) {
            return (int) $id;
        }

        return 0;
    }

    private function text(array $payload, string $name): string
    {
        $value = $payload[$name] ?? '';

        return is_string($value) ? trim($value) : '';
    }

    /**
     * The enabled store view for the channel (website code) and language;
     * the website's default store view, then its first enabled one, when no
     * language matches. Without a channel, any enabled store view.
     */
    private function resolveStore(string $channel, string $language): ?StoreInterface
    {
        $candidates = [];
        foreach ($this->config->getEnabledStoreViewIds() as $storeId) {
            try {
                $store = $this->storeManager->getStore($storeId);
            } catch (NoSuchEntityException $e) {
                continue;
            }
            if (!$store->getIsActive()) {
                continue;
            }
            if ($channel === '' || $this->config->getChannel((int) $storeId) === $channel) {
                $candidates[(int) $storeId] = $store;
            }
        }
        if ($candidates === []) {
            return null;
        }

        $language = strtolower(str_replace('_', '-', $language));
        if ($language !== '') {
            foreach ([true, false] as $exact) {
                foreach ($candidates as $storeId => $store) {
                    $code = $this->config->getLanguageCode($storeId);
                    if ($exact ? $code === $language : strtok($code, '-') === strtok($language, '-')) {
                        return $store;
                    }
                }
            }
        }
        foreach ($candidates as $storeId => $store) {
            $website = $this->storeManager->getWebsite($store->getWebsiteId());
            if ($storeId === (int) $this->storeManager->getGroup((string) $website->getDefaultGroupId())->getDefaultStoreId()) {
                return $store;
            }
        }

        return reset($candidates);
    }

    /**
     * The customer, when they can sign in to that website: with accounts
     * per website (Magento's default), a customer of another website is
     * unknown there.
     */
    private function findCustomer(int $customerId, int $websiteId): ?CustomerInterface
    {
        try {
            $customer = $this->customerRepository->getById($customerId);
        } catch (NoSuchEntityException $e) {
            return null;
        }
        if ($this->shareConfig->isWebsiteScope() && (int) $customer->getWebsiteId() !== $websiteId) {
            return null;
        }

        return $customer;
    }

    private function currency(StoreInterface $store, string $requested): string
    {
        /** @var \Magento\Store\Model\Store $store */
        $allowed = (array) $store->getAvailableCurrencyCodes(true);

        return in_array($requested, $allowed, true) ? $requested : (string) $store->getDefaultCurrencyCode();
    }

    /**
     * The customer's group and its tax class, and the address the storefront
     * taxes their catalog prices for: the default shipping and billing
     * addresses (Magento\Tax\Model\TaxAddressManager), or, without either,
     * the requested country. Neither: the store's default tax destination.
     */
    private function audience(CustomerInterface $customer, string $country): PriceAudience
    {
        $groupId = (int) $customer->getGroupId();
        $taxClassId = (int) $this->groupRepository->getById($groupId)->getTaxClassId();

        $shipping = null;
        $billing = null;
        foreach ((array) $customer->getAddresses() as $address) {
            if ($address->isDefaultShipping()) {
                $shipping = $this->taxAddress($address->getCountryId(), $address->getRegionId(), $address->getPostcode());
            }
            if ($address->isDefaultBilling()) {
                $billing = $this->taxAddress($address->getCountryId(), $address->getRegionId(), $address->getPostcode());
            }
        }
        if ($shipping === null && $billing === null && preg_match('/^[A-Z]{2}$/D', $country)) {
            $shipping = $billing = $this->taxAddress($country, null, null);
        }

        return new PriceAudience($groupId, $taxClassId, $shipping, $billing);
    }

    private function taxAddress(?string $countryId, mixed $regionId, ?string $postcode): AbstractAddress
    {
        $address = $this->addressFactory->create();
        $address->setData('country_id', $countryId);
        $address->setData('region_id', $regionId ? (string) $regionId : null);
        $address->setData('postcode', $postcode);

        return $address;
    }

    /**
     * A product the customer can open in this store view: on its website,
     * enabled there, visible in the catalog or search. A configurable one
     * also lists its enabled variations.
     */
    private function productEntry(int $id, int $storeId, string $currency, PriceAudience $audience): ?array
    {
        $product = $this->load($id, $storeId);
        if ($product === null || !$this->storefrontProducts->isVisible($product)) {
            return null;
        }
        $entry = $this->entry($product, $storeId, $currency, $audience);
        if ($entry === null || $product->getTypeId() !== Configurable::TYPE_CODE) {
            return $entry;
        }

        $variations = [];
        foreach ($this->configurableType->getUsedProducts($product) as $child) {
            $variation = $this->load((int) $child->getId(), $storeId);
            $variationEntry = $variation === null ? null : $this->entry($variation, $storeId, $currency, $audience);
            if ($variationEntry !== null) {
                $variations['variation-' . $variation->getId()] = $variationEntry;
            }
        }
        if ($variations !== []) {
            $entry['variations'] = $variations;
        }

        return $entry;
    }

    /** A variation is visible through any visible, enabled configurable parent. */
    private function variationEntry(int $id, int $storeId, string $currency, PriceAudience $audience): ?array
    {
        $variation = $this->load($id, $storeId);
        if ($variation === null) {
            return null;
        }
        $parentIds = $this->configurableType->getParentIdsByChild($id);
        if ($this->storefrontProducts->visibleParent($parentIds, $storeId) === null) {
            return null;
        }

        return $this->entry($variation, $storeId, $currency, $audience);
    }

    /** The product as this store view has it, when it is on its website and enabled there. */
    private function load(int $id, int $storeId): ?Product
    {
        return $this->storefrontProducts->load($id, $storeId);
    }

    private function entry(Product $product, int $storeId, string $currency, PriceAudience $audience): ?array
    {
        $entry = $this->productFormatter->buildCustomerPriceEntry($product, $storeId, $currency, $audience);
        if ($entry === null) {
            return null;
        }

        // Magento sets tax display per store view, so every entry of one
        // answer agrees; the flag is per entry because the contract is.
        return array_intersect_key($entry, array_flip(self::ENTRY_FIELDS)) + [
            'prices_include_tax' => $this->productFormatter->displaysPricesInclTax($this->storeManager->getStore($storeId)),
        ];
    }

    /**
     * Drop variations, last product first, until the answer fits.
     *
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    private function fit(array $data): array
    {
        $keys = array_reverse(array_keys($data['products']));
        foreach ($keys as $key) {
            if (strlen((string) json_encode($data)) <= self::MAX_BYTES) {
                break;
            }
            unset($data['products'][$key]['variations']);
        }

        return $data;
    }
}
