<?php

declare(strict_types=1);

namespace Emporiqa\ChatAssistant\Model;

use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Catalog\Helper\Data as TaxHelper;
use Magento\Catalog\Model\Product;
use Magento\Catalog\Model\Product\Attribute\Source\Status;
use Magento\Catalog\Model\ResourceModel\Category\CollectionFactory as CategoryCollectionFactory;
use Magento\CatalogInventory\Api\StockRegistryInterface;
use Magento\Catalog\Model\Product\Type\AbstractType;
use Magento\ConfigurableProduct\Model\Product\Type\Configurable;
use Magento\Customer\Model\Group as CustomerGroup;
use Magento\Store\Model\App\Emulation;
use Magento\Store\Model\StoreManagerInterface;
use Psr\Log\LoggerInterface;

class ProductFormatter
{
    private const AVAILABILITY_AVAILABLE = 'available';
    private const AVAILABILITY_OUT_OF_STOCK = 'out_of_stock';
    private const AVAILABILITY_BACKORDER = 'backorder';

    private ?object $salableQtyService = null;

    /** @var array<int, array{website_id: string, channel: string}> store view ID → metadata */
    private ?array $storeViewMap = null;

    public function __construct(
        private Config $config,
        private StoreManagerInterface $storeManager,
        private StockRegistryInterface $stockRegistry,
        private Emulation $emulation,
        private CategoryCollectionFactory $categoryCollectionFactory,
        private LoggerInterface $logger,
        private ProductRepositoryInterface $productRepository,
        private TaxHelper $taxHelper,
        // MSI is optional — nullable mixed so Magento DI can inject or skip gracefully
        mixed $salableQty = null,
    ) {
        if (is_object($salableQty) && method_exists($salableQty, 'execute')) {
            $this->salableQtyService = $salableQty;
        }
    }

    /**
     * Format a product as a consolidated event with all translations.
     *
     * Returns a single-element array with one consolidated event (plus child
     * variation events for configurable products).
     */
    public function format(Product $product, bool $isNew = false): array
    {
        $map = $this->getStoreViewMap();
        if (empty($map)) {
            return [];
        }

        $productWebsiteIds = $product->getWebsiteIds();

        $channelGroups = [];
        foreach ($map as $storeId => $meta) {
            if (!in_array($meta['website_id'], $productWebsiteIds)) {
                continue;
            }
            $channelGroups[$meta['channel']][] = $storeId;
        }

        if (empty($channelGroups)) {
            return [];
        }

        $eventType = $isNew ? 'product.created' : 'product.updated';
        $productType = $product->getTypeId();

        if ($productType === Configurable::TYPE_CODE) {
            return $this->formatConfigurable($product, $channelGroups, $eventType);
        }

        return $this->formatStandalone($product, $channelGroups, $eventType);
    }

    /**
     * Lazy-build a map of enabled store view IDs to their website ID and channel.
     * Cached for the lifetime of this instance (stable during a full sync).
     *
     * @return array<int, array{website_id: string, channel: string}>
     */
    private function getStoreViewMap(): array
    {
        if ($this->storeViewMap !== null) {
            return $this->storeViewMap;
        }

        $this->storeViewMap = [];
        foreach ($this->config->getEnabledStoreViewIds() as $storeId) {
            try {
                $store = $this->storeManager->getStore($storeId);
                $this->storeViewMap[$storeId] = [
                    'website_id' => $store->getWebsiteId(),
                    'channel' => $this->config->getChannel($storeId),
                ];
            } catch (\Throwable $e) {
                // Invalid store view — skip
            }
        }

        return $this->storeViewMap;
    }

    /**
     * Format product deletion event — only identification_number needed.
     */
    public function formatForDeletion(Product $product): array
    {
        $events = [
            [
                'type' => 'product.deleted',
                'data' => ['identification_number' => 'product-' . $product->getId()],
            ],
        ];

        if ($product->getTypeId() === Configurable::TYPE_CODE) {
            try {
                $children = $product->getTypeInstance()->getUsedProducts($product);
                foreach ($children as $child) {
                    $events[] = [
                        'type' => 'product.deleted',
                        'data' => ['identification_number' => 'variation-' . $child->getId()],
                    ];
                }
            } catch (\Throwable $e) {
                // If children can't be loaded (product being deleted), that's ok
            }
        }

        return $events;
    }

    /**
     * Format a disabled product as deletion events.
     */
    public function formatDisabledAsDelete(Product $product): array
    {
        return $this->formatForDeletion($product);
    }

    /**
     * Format a simple/grouped/bundle/virtual/downloadable product as a consolidated event.
     *
     * @param array<string, int[]> $channelGroups Channel → store view IDs mapping
     */
    private function formatStandalone(Product $product, array $channelGroups, string $eventType = 'product.updated'): array
    {
        $channels = array_keys($channelGroups);
        $allNames = [];
        $allDescriptions = [];
        $allLinks = [];
        $allAttributes = [];
        $allPrices = [];
        $allCategories = [];
        $allBrands = [];
        $allAvailability = [];
        $allStock = [];
        $allImages = [];

        foreach ($channelGroups as $channel => $storeViewIds) {
            $channel = (string) $channel;
            $names = [];
            $descriptions = [];
            $links = [];
            $attributes = [];
            $prices = [];
            $seenCurrencies = [];
            $categories = [];
            $brand = null;
            $images = null;
            $availabilityStatus = null;
            $stockQuantity = null;
            $isFirstStoreView = true;

            foreach ($storeViewIds as $storeId) {
                $language = $this->config->getLanguageCode($storeId);

                $this->emulation->startEnvironmentEmulation($storeId, \Magento\Framework\App\Area::AREA_FRONTEND, true);

                try {
                    /** @var Product $storeProduct */
                    $storeProduct = $this->productRepository->getById(
                        (int) $product->getId(),
                        false,
                        $storeId
                    );

                    $names[$language] = $storeProduct->getName();
                    $descriptions[$language] = $storeProduct->getDescription()
                        ? strip_tags($storeProduct->getDescription())
                        : '';
                    $links[$language] = $storeProduct->getProductUrl();
                    $attrs = $this->getProductAttributes($storeProduct);
                    $attributes[$language] = $attrs ?: (object) [];
                    $categories[$language] = $this->getCategories($storeProduct);

                    $newPrices = $this->buildPriceEntries($storeProduct, $storeId, $seenCurrencies);
                    array_push($prices, ...$newPrices);

                    if ($isFirstStoreView) {
                        $brand = $this->getBrand($storeProduct);
                        $images = $this->getProductImages($storeProduct);
                        $stockInfo = $this->getStockInfo($storeProduct);
                        $availabilityStatus = $stockInfo['status'];
                        $stockQuantity = $stockInfo['quantity'];
                        $isFirstStoreView = false;
                    }
                } catch (\Throwable $e) {
                    $this->logger->error('Failed to format product for store view', [
                        'product_id' => $product->getId(),
                        'store_id' => $storeId,
                        'error' => $e->getMessage(),
                    ]);
                } finally {
                    $this->emulation->stopEnvironmentEmulation();
                }
            }

            if (empty($names)) {
                continue;
            }

            $allNames[$channel] = $names;
            $allDescriptions[$channel] = $descriptions;
            $allLinks[$channel] = $links;
            $allAttributes[$channel] = $attributes;
            $allPrices[$channel] = $prices;
            $allCategories[$channel] = $categories;
            if ($brand !== null) {
                $allBrands[$channel] = $brand;
            }
            $allAvailability[$channel] = $availabilityStatus ?? self::AVAILABILITY_OUT_OF_STOCK;
            $allStock[$channel] = $stockQuantity;
            $allImages[$channel] = $images ?? [];
        }

        if (empty($allNames)) {
            return [];
        }

        $data = [
            'identification_number' => 'product-' . $product->getId(),
            'sku' => $product->getSku(),
            'channels' => $channels,
            'names' => $allNames,
            'descriptions' => $allDescriptions,
            'links' => $allLinks,
            'attributes' => $allAttributes,
            'categories' => $allCategories,
            'prices' => $allPrices,
            'availability_statuses' => $allAvailability,
            'stock_quantities' => $allStock,
            'images' => $allImages,
            'is_parent' => false,
            'parent_sku' => null,
            'variation_attributes' => (object) [],
        ];

        if (!empty($allBrands)) {
            $data['brands'] = $allBrands;
        }

        return [['type' => $eventType, 'data' => $data]];
    }

    /**
     * Format a configurable product (parent + child variations), all consolidated.
     *
     * @param array<string, int[]> $channelGroups Channel → store view IDs mapping
     */
    private function formatConfigurable(Product $product, array $channelGroups, string $eventType = 'product.updated'): array
    {
        $typeInstance = $product->getTypeInstance();
        $channels = array_keys($channelGroups);

        $allNames = [];
        $allDescriptions = [];
        $allLinks = [];
        $allAttributes = [];
        $allPrices = [];
        $allCategories = [];
        $allBrands = [];
        $allImages = [];
        $allVariationAttributes = [];

        foreach ($channelGroups as $channel => $storeViewIds) {
            $channel = (string) $channel;
            $names = [];
            $descriptions = [];
            $links = [];
            $attributes = [];
            $prices = [];
            $seenCurrencies = [];
            $categories = [];
            $variationAttrs = [];
            $brand = null;
            $images = null;
            $isFirstStoreView = true;

            foreach ($storeViewIds as $storeId) {
                $language = $this->config->getLanguageCode($storeId);

                $this->emulation->startEnvironmentEmulation($storeId, \Magento\Framework\App\Area::AREA_FRONTEND, true);

                try {
                    /** @var Product $storeProduct */
                    $storeProduct = $this->productRepository->getById(
                        (int) $product->getId(),
                        false,
                        $storeId
                    );

                    $names[$language] = $storeProduct->getName();
                    $descriptions[$language] = $storeProduct->getDescription()
                        ? strip_tags($storeProduct->getDescription())
                        : '';
                    $links[$language] = $storeProduct->getProductUrl();
                    $attrs = $this->getProductAttributes($storeProduct);
                    $attributes[$language] = $attrs ?: (object) [];
                    $categories[$language] = $this->getCategories($storeProduct);

                    $configurableAttributes = $typeInstance->getConfigurableAttributesAsArray($storeProduct);
                    $langVariationNames = [];
                    foreach ($configurableAttributes as $attr) {
                        $langVariationNames[] = $attr['label'] ?? $attr['attribute_code'] ?? '';
                    }
                    $variationAttrs[$language] = $langVariationNames;

                    $newPrices = $this->buildPriceEntries($storeProduct, $storeId, $seenCurrencies);
                    array_push($prices, ...$newPrices);

                    if ($isFirstStoreView) {
                        $brand = $this->getBrand($storeProduct);
                        $images = $this->getProductImages($storeProduct);
                        $isFirstStoreView = false;
                    }
                } catch (\Throwable $e) {
                    $this->logger->error('Failed to format configurable product for store view', [
                        'product_id' => $product->getId(),
                        'store_id' => $storeId,
                        'error' => $e->getMessage(),
                    ]);
                } finally {
                    $this->emulation->stopEnvironmentEmulation();
                }
            }

            if (empty($names)) {
                continue;
            }

            $allNames[$channel] = $names;
            $allDescriptions[$channel] = $descriptions;
            $allLinks[$channel] = $links;
            $allAttributes[$channel] = $attributes;
            $allPrices[$channel] = $prices;
            $allCategories[$channel] = $categories;
            if ($brand !== null) {
                $allBrands[$channel] = $brand;
            }
            $allImages[$channel] = $images ?? [];
            $allVariationAttributes[$channel] = $variationAttrs;
        }

        if (empty($allNames)) {
            return [];
        }

        // Child variations
        $children = $typeInstance->getUsedProducts($product);
        $childEvents = [];

        foreach ($children as $child) {
            if ((int) $child->getStatus() !== Status::STATUS_ENABLED) {
                continue;
            }
            $childEvent = $this->formatVariation(
                $child,
                $product,
                $typeInstance,
                $channelGroups,
                $eventType,
            );
            if ($childEvent !== null) {
                $childEvents[] = $childEvent;
            }
        }

        // Aggregate parent availability from children:
        // available if at least one child is available, otherwise out_of_stock
        $parentAvailability = [];
        foreach ($channels as $ch) {
            $ch = (string) $ch;
            $hasAvailable = false;
            foreach ($childEvents as $childEvent) {
                $childStatus = $childEvent['data']['availability_statuses'][$ch] ?? null;
                if ($childStatus === self::AVAILABILITY_AVAILABLE || $childStatus === self::AVAILABILITY_BACKORDER) {
                    $hasAvailable = true;
                    break;
                }
            }
            $parentAvailability[$ch] = $hasAvailable ? self::AVAILABILITY_AVAILABLE : self::AVAILABILITY_OUT_OF_STOCK;
        }

        $data = [
            'identification_number' => 'product-' . $product->getId(),
            'sku' => $product->getSku(),
            'channels' => $channels,
            'names' => $allNames,
            'descriptions' => $allDescriptions,
            'links' => $allLinks,
            'attributes' => $allAttributes,
            'categories' => $allCategories,
            'prices' => $allPrices,
            'availability_statuses' => $parentAvailability,
            'stock_quantities' => array_fill_keys(array_map('strval', $channels), null),
            'images' => $allImages,
            'is_parent' => true,
            'parent_sku' => null,
            'variation_attributes' => $allVariationAttributes,
        ];

        if (!empty($allBrands)) {
            $data['brands'] = $allBrands;
        }

        $events = [['type' => $eventType, 'data' => $data]];

        array_push($events, ...$childEvents);

        return $events;
    }

    /**
     * Format a child simple product as a consolidated variation event.
     *
     * @param array<string, int[]> $channelGroups Channel → store view IDs mapping
     */
    private function formatVariation(
        Product $child,
        Product $parent,
        AbstractType $typeInstance,
        array $channelGroups,
        string $eventType = 'product.updated',
    ): ?array {
        $channels = array_keys($channelGroups);
        $allNames = [];
        $allDescriptions = [];
        $allLinks = [];
        $allAttributes = [];
        $allPrices = [];
        $allCategories = [];
        $allBrands = [];
        $allImages = [];
        $allAvailability = [];
        $allStock = [];

        foreach ($channelGroups as $channel => $storeViewIds) {
            $channel = (string) $channel;
            $names = [];
            $descriptions = [];
            $links = [];
            $attributes = [];
            $prices = [];
            $seenCurrencies = [];
            $categories = [];
            $brand = null;
            $images = null;
            $stockInfo = null;
            $isFirstStoreView = true;

            foreach ($storeViewIds as $storeId) {
                $language = $this->config->getLanguageCode($storeId);

                $this->emulation->startEnvironmentEmulation($storeId, \Magento\Framework\App\Area::AREA_FRONTEND, true);

                try {
                    /** @var Product $storeParent */
                    $storeParent = $this->productRepository->getById(
                        (int) $parent->getId(),
                        false,
                        $storeId
                    );

                    // Re-fetch the child per store so its prices, tier prices,
                    // and store-scoped data (currency, website-scoped tiers)
                    // reflect the emulated store. The $child argument was
                    // loaded once globally via getUsedProducts() and is stale
                    // across channels with different websites/currencies.
                    /** @var Product $storeChild */
                    $storeChild = $this->productRepository->getById(
                        (int) $child->getId(),
                        false,
                        $storeId
                    );
                    $storeChild->setStoreId($storeId);

                    $configurableAttributes = $typeInstance->getConfigurableAttributesAsArray($storeParent);
                    $variantAttributes = [];
                    foreach ($configurableAttributes as $attr) {
                        $attrCode = $attr['attribute_code'];
                        $label = $attr['label'] ?? $attrCode;
                        try {
                            $value = $storeChild->getAttributeText($attrCode);
                        } catch (\Throwable $e) {
                            continue;
                        }
                        if ($value) {
                            $variantAttributes[$label] = is_array($value) ? implode(', ', $value) : (string) $value;
                        }
                    }

                    $variantName = $storeParent->getName();
                    if (!empty($variantAttributes)) {
                        $variantName .= ' - ' . implode(' / ', $variantAttributes);
                    }

                    $names[$language] = $variantName;
                    $descriptions[$language] = $storeParent->getDescription()
                        ? strip_tags($storeParent->getDescription())
                        : '';
                    $links[$language] = $storeParent->getProductUrl();
                    $merged = array_merge(
                        $this->getProductAttributes($storeParent),
                        $variantAttributes
                    );
                    $attributes[$language] = $merged ?: (object) [];
                    $categories[$language] = $this->getCategories($storeParent);

                    $newPrices = $this->buildPriceEntries($storeChild, $storeId, $seenCurrencies);
                    array_push($prices, ...$newPrices);

                    if ($isFirstStoreView) {
                        $brand = $this->getBrand($storeParent);
                        $childImages = $this->getProductImages($storeChild);
                        $images = !empty($childImages) ? $childImages : $this->getProductImages($storeParent);
                        $stockInfo = $this->getStockInfo($storeChild);
                        $isFirstStoreView = false;
                    }
                } catch (\Throwable $e) {
                    $this->logger->error('Failed to format variation for store view', [
                        'child_id' => $child->getId(),
                        'parent_id' => $parent->getId(),
                        'store_id' => $storeId,
                        'error' => $e->getMessage(),
                    ]);
                } finally {
                    $this->emulation->stopEnvironmentEmulation();
                }
            }

            if (empty($names)) {
                continue;
            }

            $allNames[$channel] = $names;
            $allDescriptions[$channel] = $descriptions;
            $allLinks[$channel] = $links;
            $allAttributes[$channel] = $attributes;
            $allPrices[$channel] = $prices;
            $allCategories[$channel] = $categories;
            if ($brand !== null) {
                $allBrands[$channel] = $brand;
            }
            $allImages[$channel] = $images ?? [];
            $allAvailability[$channel] = $stockInfo ? $stockInfo['status'] : self::AVAILABILITY_OUT_OF_STOCK;
            $allStock[$channel] = $stockInfo ? $stockInfo['quantity'] : null;
        }

        if (empty($allNames)) {
            return null;
        }

        $data = [
            'identification_number' => 'variation-' . $child->getId(),
            'sku' => $child->getSku(),
            'channels' => $channels,
            'names' => $allNames,
            'descriptions' => $allDescriptions,
            'links' => $allLinks,
            'attributes' => $allAttributes,
            'categories' => $allCategories,
            'prices' => $allPrices,
            'availability_statuses' => $allAvailability,
            'stock_quantities' => $allStock,
            'images' => $allImages,
            'is_parent' => false,
            'parent_sku' => $parent->getSku(),
            'variation_attributes' => (object) [],
        ];

        if (!empty($allBrands)) {
            $data['brands'] = $allBrands;
        }

        return ['type' => $eventType, 'data' => $data];
    }

    /**
     * Build price entries for all available currencies of a store view.
     *
     * @param array<string, bool> $seenCurrencies Tracks already-collected currencies to avoid duplicates
     * @return array<int, array<string, mixed>>
     */
    private function buildPriceEntries(Product $product, int $storeId, array &$seenCurrencies): array
    {
        $store = $this->storeManager->getStore($storeId);
        $baseCurrencyCode = $store->getBaseCurrencyCode();

        try {
            $availableCurrencies = $store->getAvailableCurrencyCodes(true);
        } catch (\Throwable $e) {
            // Fallback to default display currency
            $availableCurrencies = [$store->getCurrentCurrencyCode()];
        }

        $entries = [];
        foreach ($availableCurrencies as $currency) {
            if (isset($seenCurrencies[$currency])) {
                continue;
            }
            $entry = $this->buildPriceEntry($product, $storeId, $currency, $baseCurrencyCode, $store);
            if ($entry !== null) {
                $entries[] = $entry;
                $seenCurrencies[$currency] = true;
            }
        }

        return $entries;
    }

    /**
     * Build a price entry for a product in a given currency.
     *
     * Handles currency conversion from the store's base currency using
     * Magento's configured exchange rates.
     *
     * @param object $store Concrete Store model for currency conversion
     */
    private function buildPriceEntry(Product $product, int $storeId, string $currency, string $baseCurrencyCode, object $store): ?array
    {
        $currentPrice = (float) $product->getFinalPrice();
        $regularPrice = (float) $product->getPrice();

        // Configurable parents return getFinalPrice() in the store's *display*
        // currency: Magento's Configurable\Price runs the value through
        // PriceCurrency->convert(). Simple/grouped/virtual return base
        // currency. When display != base (e.g. store de = USD-base + EUR-
        // display), the raw getFinalPrice() is already EUR; if we then
        // multiply by the per-currency rate below we double-convert. Pull the
        // value back to base currency here so the rate logic stays uniform
        // across product types.
        if ($product->getTypeId() === Configurable::TYPE_CODE
            && $currentPrice > 0
            && $store->getCurrentCurrencyCode() !== $baseCurrencyCode
        ) {
            try {
                $displayRate = (float) $store->getBaseCurrency()->getRate($store->getCurrentCurrencyCode());
                if ($displayRate > 0) {
                    $currentPrice = $currentPrice / $displayRate;
                }
            } catch (\Throwable $e) {
                // Best-effort: fall back to raw value.
            }
        }

        // Grouped products don't have their own price — use minimum child price
        if ($product->getTypeId() === 'grouped' && $currentPrice <= 0 && $regularPrice <= 0) {
            /** @var \Magento\GroupedProduct\Model\Product\Type\Grouped $groupedType */
            $groupedType = $product->getTypeInstance();
            $children = $groupedType->getAssociatedProducts($product);
            foreach ($children as $child) {
                $childPrice = (float) $child->getFinalPrice();
                if ($childPrice > 0 && ($currentPrice <= 0 || $childPrice < $currentPrice)) {
                    $currentPrice = $childPrice;
                }
                $childRegular = (float) $child->getPrice();
                if ($childRegular > 0 && ($regularPrice <= 0 || $childRegular < $regularPrice)) {
                    $regularPrice = $childRegular;
                }
            }
        }

        // Bundle products with dynamic pricing — use minimal configuration price
        if ($product->getTypeId() === 'bundle' && $currentPrice <= 0) {
            try {
                $priceModel = $product->getPriceInfo()->getPrice('final_price');
                /** @var \Magento\Framework\Pricing\Amount\AmountInterface $minimalPrice */
                $minimalPrice = $priceModel->getMinimalPrice(); /** @phpstan-ignore-line */
                $currentPrice = (float) $minimalPrice->getValue();
                if ($regularPrice <= 0) {
                    $regularPrice = $currentPrice;
                }
            } catch (\Throwable $e) {
                // Fall through to standard check below
            }
        }

        if ($currentPrice <= 0 && $regularPrice <= 0) {
            return null;
        }

        if ($currentPrice <= 0) {
            $currentPrice = $regularPrice;
        }

        // Convert from base currency if needed
        $rate = 1.0;
        if ($currency !== $baseCurrencyCode) {
            try {
                $rate = (float) $store->getBaseCurrency()->getRate($currency);
                if ($rate <= 0) {
                    return null;
                }
            } catch (\Throwable $e) {
                return null;
            }
        }

        $convertedCurrent = round($currentPrice * $rate, 2);
        $convertedRegular = round($regularPrice * $rate, 2);

        $entry = [
            'currency' => $currency,
            'current_price' => $convertedCurrent,
        ];

        if ($convertedRegular > $convertedCurrent) {
            $entry['regular_price'] = $convertedRegular;
        }

        // Tax prices — calculated on base prices, then converted
        try {
            $priceInclTax = (float) $this->taxHelper->getTaxPrice($product, $currentPrice, true, null, null, null, $storeId);
            $priceExclTax = (float) $this->taxHelper->getTaxPrice($product, $currentPrice, false, null, null, null, $storeId);

            $convertedInclTax = round($priceInclTax * $rate, 2);
            $convertedExclTax = round($priceExclTax * $rate, 2);

            if (abs($convertedInclTax - $convertedExclTax) > 0.001) {
                $entry['price_incl_tax'] = $convertedInclTax;
                $entry['price_excl_tax'] = $convertedExclTax;
            }
        } catch (\Throwable $e) {
            // Tax calculation unavailable, skip tax fields
        }

        // Tier prices — also converted.
        // Two filters apply: (1) customer group, (2) website scope.
        //
        // (1) Customer group: only tiers configured for ALL customer groups (the
        //     public/guest tier) are exposed. Tiers bound to a specific customer
        //     group are Adobe Commerce B2B pricing and must NOT leak to the chat
        //     assistant (which talks to public shoppers).
        //
        // (2) Website scope: tier prices on Magento can be scoped per website
        //     (when `catalog/price/scope = Website`). $product->getTierPrices()
        //     returns the raw EAV rows including tiers for other websites — we
        //     must exclude those so the chat for Website A never sees a tier
        //     configured for Website B. website_id=0 means "All Websites".
        $tierPrices = $product->getTierPrices();
        if (!empty($tierPrices)) {
            $currentWebsiteId = (int) $store->getWebsiteId();
            $tiers = [];
            foreach ($tierPrices as $tier) {
                if ((int) $tier->getCustomerGroupId() !== CustomerGroup::CUST_GROUP_ALL) {
                    continue;
                }
                $tierWebsiteId = $this->getTierWebsiteId($tier);
                if ($tierWebsiteId !== 0 && $tierWebsiteId !== $currentWebsiteId) {
                    continue;
                }
                $qty = (int) $tier->getQty();
                $price = (float) $tier->getValue();
                if ($qty > 0 && $price > 0) {
                    $tiers[] = ['min_quantity' => $qty, 'price' => round($price * $rate, 2)];
                }
            }
            if (!empty($tiers)) {
                $entry['tier_prices'] = $tiers;
            }
        }

        return $entry;
    }

    /**
     * Extract the website_id a tier price is scoped to.
     *
     * Magento exposes this either via a direct getter (legacy) or via
     * extension attributes (newer SOAP-style data interfaces). 0 means
     * "All Websites" (global tier — applies everywhere).
     *
     * @param object $tier ProductTierPriceInterface or similar
     */
    private function getTierWebsiteId(object $tier): int
    {
        if (method_exists($tier, 'getWebsiteId')) {
            $direct = $tier->getWebsiteId();
            if ($direct !== null) {
                return (int) $direct;
            }
        }
        if (method_exists($tier, 'getExtensionAttributes')) {
            $ext = $tier->getExtensionAttributes();
            if ($ext !== null && method_exists($ext, 'getWebsiteId')) {
                $fromExt = $ext->getWebsiteId();
                if ($fromExt !== null) {
                    return (int) $fromExt;
                }
            }
        }
        // Default to "All Websites" when no scope info is available.
        return 0;
    }

    private function getStockInfo(Product $product): array
    {
        // Try MSI first
        if ($this->salableQtyService !== null) {
            try {
                $salableData = $this->salableQtyService->execute($product->getSku());
                if (!empty($salableData)) {
                    $totalQty = 0;
                    foreach ($salableData as $stockData) {
                        $totalQty += (float) ($stockData['qty'] ?? 0);
                    }
                    return [
                        'status' => $totalQty > 0 ? self::AVAILABILITY_AVAILABLE : self::AVAILABILITY_OUT_OF_STOCK,
                        'quantity' => (int) $totalQty,
                    ];
                }
            } catch (\Throwable $e) {
                // Fall through to legacy stock
            }
        }

        // Legacy CatalogInventory fallback
        try {
            $stockItem = $this->stockRegistry->getStockItem($product->getId());
            $isInStock = $stockItem->getIsInStock();
            $qty = $stockItem->getManageStock() ? (int) $stockItem->getQty() : null;

            $status = self::AVAILABILITY_OUT_OF_STOCK;
            if ($isInStock) {
                $status = ($qty !== null && $qty <= 0 && $stockItem->getBackorders() > 0)
                    ? self::AVAILABILITY_BACKORDER
                    : self::AVAILABILITY_AVAILABLE;
            }

            return [
                'status' => $status,
                'quantity' => $qty,
            ];
        } catch (\Throwable $e) {
            return [
                'status' => self::AVAILABILITY_OUT_OF_STOCK,
                'quantity' => null,
            ];
        }
    }

    /**
     * Get hierarchical category paths for a product.
     *
     * Returns array of path strings like ["Electronics > Laptops", "Featured"].
     */
    private function getCategories(Product $product): array
    {
        $categoryIds = $product->getCategoryIds();
        if (empty($categoryIds)) {
            return [];
        }

        try {
            $collection = $this->categoryCollectionFactory->create();
            $collection->addAttributeToSelect(['name', 'path']);
            $collection->addFieldToFilter('entity_id', ['in' => $categoryIds]);

            // Build ID-to-name map for all assigned categories + their parents
            $allCatIds = [];
            $pathMap = [];
            foreach ($collection as $category) {
                $catId = (int) $category->getId();
                $pathIds = explode('/', $category->getPath());
                $pathMap[$catId] = $pathIds;
                foreach ($pathIds as $pid) {
                    $allCatIds[(int) $pid] = true;
                }
            }

            // Load all parent category names
            $nameMap = [];
            if (!empty($allCatIds)) {
                $parentCollection = $this->categoryCollectionFactory->create();
                $parentCollection->addAttributeToSelect('name');
                $parentCollection->addFieldToFilter('entity_id', ['in' => array_keys($allCatIds)]);
                foreach ($parentCollection as $cat) {
                    $nameMap[(int) $cat->getId()] = $cat->getName();
                }
                $parentCollection->clear();
            }

            $paths = [];
            foreach ($collection as $category) {
                $catId = (int) $category->getId();
                $pathIds = $pathMap[$catId] ?? [];

                // Skip root catalog (depth 0) and store root category (depth 1)
                $pathNames = [];
                foreach ($pathIds as $depth => $pid) {
                    if ($depth < 2) {
                        continue;
                    }
                    $pid = (int) $pid;
                    if (isset($nameMap[$pid])) {
                        $pathNames[] = $nameMap[$pid];
                    }
                }

                if (!empty($pathNames)) {
                    $paths[] = implode(' > ', $pathNames);
                }
            }

            $collection->clear();

            return array_values(array_unique($paths));
        } catch (\Throwable $e) {
            return [];
        }
    }

    private function getBrand(Product $product): ?string
    {
        $attrCode = $this->config->getBrandAttribute();
        if ($attrCode === '') {
            return null;
        }

        try {
            $value = $product->getAttributeText($attrCode);
        } catch (\Throwable $e) {
            return null;
        }

        if ($value) {
            return is_array($value) ? implode(', ', $value) : (string) $value;
        }

        return null;
    }

    private function getProductAttributes(Product $product): array
    {
        $attributes = [];
        $skipCodes = ['name', 'description', 'short_description', 'sku', 'price', 'special_price',
            'image', 'small_image', 'thumbnail', 'url_key', 'status', 'visibility',
            'tax_class_id', 'weight', 'category_ids'];

        $brandAttribute = $this->config->getBrandAttribute();
        if ($brandAttribute !== '') {
            $skipCodes[] = $brandAttribute;
        }

        foreach ($product->getAttributes() as $attribute) {
            $code = $attribute->getAttributeCode();
            if (in_array($code, $skipCodes, true)) {
                continue;
            }
            if (!$attribute->getIsVisibleOnFront()) {
                continue;
            }

            try {
                $value = $product->getAttributeText($code);
            } catch (\Throwable $e) {
                continue;
            }
            if ($value && $value !== '') {
                $label = $attribute->getStoreLabel() ?: $code;
                $attributes[$label] = is_array($value) ? implode(', ', $value) : (string) $value;
            }
        }

        return $attributes;
    }

    private function getProductImages(Product $product): array
    {
        $images = [];
        $gallery = $product->getMediaGalleryImages();

        if ($gallery) {
            foreach ($gallery as $image) {
                $url = $image->getUrl();
                if ($url) {
                    $images[] = $url;
                }
            }
        }

        return $images;
    }
}
