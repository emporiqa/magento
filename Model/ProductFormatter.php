<?php

declare(strict_types=1);

namespace Emporiqa\ChatAssistant\Model;

use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Catalog\Helper\Data as TaxHelper;
use Magento\Catalog\Helper\Output as OutputHelper;
use Magento\Catalog\Model\Product;
use Magento\Catalog\Model\Product\Attribute\Source\Status;
use Magento\Catalog\Model\Product\Visibility;
use Magento\Catalog\Model\ResourceModel\Category\CollectionFactory as CategoryCollectionFactory;
use Magento\CatalogInventory\Api\StockRegistryInterface;
use Magento\Catalog\Model\Product\Type\AbstractType;
use Magento\ConfigurableProduct\Model\Product\Type\Configurable;
use Emporiqa\ChatAssistant\Model\Inventory\SalableQtyProxy;
use Magento\Customer\Model\Group as CustomerGroup;
use Magento\Framework\App\Area;
use Magento\Framework\App\ObjectManager;
use Magento\Framework\App\State;
use Magento\Framework\Exception\LocalizedException;
use Magento\Store\Model\App\Emulation;
use Magento\Store\Model\StoreManagerInterface;
use Psr\Log\LoggerInterface;

class ProductFormatter
{
    private const AVAILABILITY_AVAILABLE = 'available';
    private const AVAILABILITY_OUT_OF_STOCK = 'out_of_stock';
    private const AVAILABILITY_BACKORDER = 'backorder';

    /** Product types whose stock lives in their children (bundle, grouped). */
    public const COMPOSITE_TYPES = ['bundle', 'grouped'];

    // Magento\Tax\Model\Config paths and display types, spelled out so the
    // module does not depend on Magento_Tax's class.
    private const XML_PATH_PRICE_INCLUDES_TAX = 'tax/calculation/price_includes_tax';
    private const XML_PATH_PRICE_DISPLAY_TYPE = 'tax/display/type';
    private const DISPLAY_TYPE_INCLUDING_TAX = 2;
    private const DISPLAY_TYPE_BOTH = 3;

    /**
     * Attribute inputs whose value is typed in rather than picked from options.
     * Price inputs are left out on purpose: a store that hides its prices
     * removes them from `prices` only.
     */
    private const TYPED_INPUTS = ['text', 'textarea', 'date', 'datetime', 'weight'];

    /**
     * Longest typed spec sent, in characters: enough for a full ingredient
     * list. Emporiqa indexes a product and all its specs as one text of limited
     * size, so documents pasted into text areas could keep it from being indexed.
     */
    private const MAX_SPEC_LENGTH = 2000;

    private ?object $salableQtyService = null;

    /** @var array<int, array{website_id: string, channel: string}> store view ID → metadata */
    private ?array $storeViewMap = null;

    /** Store views that failed to format, counted across this instance's lifetime. */
    private int $formatErrorCount = 0;

    /** @var array<string, true> Specs whose unread links are already in the log */
    private array $loggedTexts = [];

    public function __construct(
        private Config $config,
        private StoreManagerInterface $storeManager,
        private StockRegistryInterface $stockRegistry,
        private Emulation $emulation,
        private CategoryCollectionFactory $categoryCollectionFactory,
        private LoggerInterface $logger,
        private ProductRepositoryInterface $productRepository,
        private TaxHelper $taxHelper,
        private Configurable $configurableType,
        // MSI is optional, but SalableQtyProxy is the module's own class and is
        // always constructible (it resolves the real MSI service at runtime and
        // returns empty when MSI is absent). Inject it by type so DI wiring is
        // independent of constructor argument order — a previous `mixed` +
        // di.xml named-argument setup silently failed to inject once another
        // constructor param was added before it, falling back to legacy qty.
        // Not promoted (no `private`): it is copied into $salableQtyService, so
        // a promoted property would be written-but-never-read.
        ?SalableQtyProxy $salableQty = null,
        // Render descriptions the way the product page does (directives,
        // Page Builder). Wired in di.xml; without them the raw HTML is sent.
        private ?OutputHelper $outputHelper = null,
        private ?State $appState = null,
        private ?StorefrontUrl $storefrontUrl = null,
    ) {
        $this->salableQtyService = $salableQty;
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

        // A configurable variation must never be emitted as a standalone
        // product-{id} record: it is "Not Visible Individually" and orderable
        // only through its parent. Re-sync the parent instead, so the child
        // surfaces only as variation-{id} under product-{parentId}. Without
        // this, a direct save of a variation (e.g. editing its stock) leaks a
        // phantom top-level product into Emporiqa, flagged not-orderable.
        $parentEvents = $this->redirectConfigurableChild($product);
        if ($parentEvents !== null) {
            return $parentEvents;
        }

        return $this->formatStandalone($product, $channelGroups, $eventType);
    }

    /**
     * How many store-view formatting errors this instance has swallowed so
     * far. format() logs and skips a store view that throws, and returns []
     * when every store view failed; comparing this count before and after a
     * call tells that apart from a product that is legitimately left out.
     */
    public function getFormatErrorCount(): int
    {
        return $this->formatErrorCount;
    }

    /**
     * If $product is a configurable variation (a child of one or more
     * configurable parents), return the parent product events instead of a
     * standalone product-{id} event — the variation belongs under its parent
     * as variation-{id}. Returns null when the product is not a configurable
     * child (the caller should format it normally), or an array (possibly
     * empty, e.g. every parent is disabled) when it is.
     *
     * format() on a configurable parent takes the formatConfigurable() branch,
     * so there is no recursion back into this method.
     *
     * @return array<int, array{type: string, data: array<string, mixed>}>|null
     */
    private function redirectConfigurableChild(Product $product): ?array
    {
        $childId = (int) $product->getId();
        if ($childId <= 0) {
            return null;
        }

        $parentIds = $this->configurableType->getParentIdsByChild($childId);
        if (empty($parentIds)) {
            return null;
        }

        $events = [];
        $seen = [];
        foreach ($parentIds as $parentId) {
            $parentId = (int) $parentId;
            if ($parentId <= 0 || isset($seen[$parentId])) {
                continue;
            }
            $seen[$parentId] = true;
            try {
                /** @var Product $parent */
                $parent = $this->productRepository->getById($parentId);
                if ($parent->getTypeId() === Configurable::TYPE_CODE
                    && (int) $parent->getStatus() === Status::STATUS_ENABLED) {
                    array_push($events, ...$this->format($parent, false));
                }
            } catch (\Throwable $e) {
                $this->logger->error('Emporiqa: Failed to re-sync configurable parent for variation', [
                    'child_id' => $childId,
                    'parent_id' => $parentId,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        return $events;
    }

    /**
     * Format a stock/availability-only change as lightweight
     * `product.availability` events.
     *
     * Unlike format(), this does NOT rebuild names, descriptions, prices,
     * categories, images or attributes — it emits only the per-channel
     * availability status and stock quantity. The payload shape matches the
     * shared cross-platform contract:
     *
     *   {
     *     type: "product.availability",
     *     data: {
     *       identification_number: "product-{id}" | "variation-{id}",
     *       sku: "<sku>",
     *       availability_statuses: { "<channel>": "<status>" },
     *       stock_quantities:      { "<channel>": <int|null> }
     *     }
     *   }
     *
     * The channel keys and status mapping are identical to the full product
     * event (both go through getStoreViewMap() + getStockInfo()), so a
     * lightweight update overwrites the same fields the full event would set.
     *
     * For configurable products this emits one event per enabled child
     * (variation-{id}) plus a parent event (product-{id}) whose availability
     * is aggregated from the children (available if any child is available),
     * mirroring formatConfigurable(). Parent stock_quantities are always null
     * because parent stock is derived, not stored.
     *
     * @return array<int, array{type: string, data: array<string, mixed>}>
     */
    public function formatAvailability(Product $product): array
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

        $channels = array_map('strval', array_keys($channelGroups));

        if ($product->getTypeId() === Configurable::TYPE_CODE) {
            return $this->formatAvailabilityConfigurable($product, $channels);
        }

        $stock = $this->collectAvailabilityForChannels($product, $channelGroups);

        // A configurable variation is identified as variation-{id} (it lives
        // under its parent), never product-{id} — matching the full event and
        // avoiding a phantom standalone availability record.
        $isVariation = !empty($this->configurableType->getParentIdsByChild((int) $product->getId()));
        $prefix = $isVariation ? 'variation-' : 'product-';

        return [[
            'type' => 'product.availability',
            'data' => [
                'identification_number' => $prefix . $product->getId(),
                'sku' => $product->getSku(),
                'availability_statuses' => $stock['statuses'],
                'stock_quantities' => $stock['quantities'],
            ],
        ]];
    }

    /**
     * Lightweight availability for a configurable: per-child variation events
     * plus an aggregated parent event.
     *
     * @param string[] $channels
     * @return array<int, array{type: string, data: array<string, mixed>}>
     */
    private function formatAvailabilityConfigurable(Product $product, array $channels): array
    {
        $events = [];
        $childStatusesByChannel = array_fill_keys($channels, self::AVAILABILITY_OUT_OF_STOCK);
        $anyChild = false;

        try {
            $children = $product->getTypeInstance()->getUsedProducts($product);
        } catch (\Throwable $e) {
            $children = [];
        }

        foreach ($children as $child) {
            if ((int) $child->getStatus() !== Status::STATUS_ENABLED) {
                continue;
            }

            // Stock is not channel-scoped (MSI salable qty / legacy stock item
            // are global), so read once and fan out across channels.
            $info = $this->getStockInfo($child);
            $statuses = array_fill_keys($channels, $info['status']);
            $quantities = array_fill_keys($channels, $info['quantity']);

            // Three-state ladder per channel (matches formatConfigurable()
            // and the PrestaShop / WooCommerce reference): a plainly
            // available child sets the parent 'available' and can't be
            // overridden; a backorder-able child surfaces 'backorder' only
            // while no available child has been seen for that channel.
            foreach ($channels as $channel) {
                if ($info['status'] === self::AVAILABILITY_AVAILABLE) {
                    $childStatusesByChannel[$channel] = self::AVAILABILITY_AVAILABLE;
                } elseif ($info['status'] === self::AVAILABILITY_BACKORDER
                    && $childStatusesByChannel[$channel] !== self::AVAILABILITY_AVAILABLE
                ) {
                    $childStatusesByChannel[$channel] = self::AVAILABILITY_BACKORDER;
                }
            }
            $anyChild = true;

            $events[] = [
                'type' => 'product.availability',
                'data' => [
                    'identification_number' => 'variation-' . $child->getId(),
                    'sku' => $child->getSku(),
                    'availability_statuses' => $statuses,
                    'stock_quantities' => $quantities,
                ],
            ];
        }

        // Parent: availability aggregated from children, stock always null
        // (parent has no stored quantity — matches formatConfigurable()).
        $parentEvent = [
            'type' => 'product.availability',
            'data' => [
                'identification_number' => 'product-' . $product->getId(),
                'sku' => $product->getSku(),
                'availability_statuses' => $anyChild
                    ? $childStatusesByChannel
                    : array_fill_keys($channels, self::AVAILABILITY_OUT_OF_STOCK),
                'stock_quantities' => array_fill_keys($channels, null),
            ],
        ];

        array_unshift($events, $parentEvent);

        return $events;
    }

    /**
     * Resolve per-channel availability status + quantity for a standalone
     * (non-configurable) product.
     *
     * Stock is not language-scoped, so we read it once per channel from the
     * first store view of that channel — no full store emulation needed.
     *
     * @param array<string, int[]> $channelGroups Channel → store view IDs
     * @return array{statuses: array<string, string>, quantities: array<string, int|null>}
     */
    private function collectAvailabilityForChannels(Product $product, array $channelGroups): array
    {
        $channels = array_map('strval', array_keys($channelGroups));

        // Stock is global (not channel/language-scoped) — read once, fan out.
        $info = $this->getStockInfo($product);

        return [
            'statuses' => array_fill_keys($channels, $info['status']),
            'quantities' => array_fill_keys($channels, $info['quantity']),
        ];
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
                    'website_id' => (string) $store->getWebsiteId(),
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
     *
     * A product that is or was a configurable's variation is stored as
     * variation-{id}, and its parent link can be gone by now (deleted before
     * it in the same grid action), so both IDs are sent; an unknown one is a
     * no-op in Emporiqa.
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
        } else {
            $events[] = [
                'type' => 'product.deleted',
                'data' => ['identification_number' => 'variation-' . $product->getId()],
            ];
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
        $allNames = [];
        $allDescriptions = [];
        $allLinks = [];
        $allAttributes = [];
        $allPrices = [];
        $allCategories = [];
        $allBrands = [];
        $allAvailability = [];
        $allStock = [];
        $allMinQty = [];
        $allMaxQty = [];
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
            $minOrderQty = null;
            $maxOrderQty = null;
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
                    if (!$this->isShown($storeProduct)) {
                        // Status is website-scoped and visibility is per store
                        // view: its visitors don't see the product here.
                        continue;
                    }

                    $names[$language] = $storeProduct->getName();
                    $descriptions[$language] = $this->renderDescription($storeProduct);
                    $link = $this->getStorefrontUrl()->productUrl($storeProduct);
                    if ($link !== null) {
                        $links[$language] = $link;
                    }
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
                        $minOrderQty = $this->getMinOrderQty($storeProduct);
                        $maxOrderQty = $this->getMaxOrderQty($storeProduct);
                        $isFirstStoreView = false;
                    }
                } catch (\Throwable $e) {
                    $this->formatErrorCount++;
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
            $allLinks[$channel] = $links ?: (object) [];
            $allAttributes[$channel] = $attributes;
            $allPrices[$channel] = $prices;
            $allCategories[$channel] = $categories;
            if ($brand !== null) {
                $allBrands[$channel] = $brand;
            }
            $allAvailability[$channel] = $availabilityStatus ?? self::AVAILABILITY_OUT_OF_STOCK;
            $allStock[$channel] = $stockQuantity;
            $allMinQty[$channel] = $minOrderQty ?? 1;
            $allMaxQty[$channel] = $maxOrderQty;
            $allImages[$channel] = $images ?? [];
        }

        if (empty($allNames)) {
            return [];
        }

        $data = [
            'identification_number' => 'product-' . $product->getId(),
            'sku' => $product->getSku(),
            'channels' => array_map('strval', array_keys($allNames)),
            'names' => $allNames,
            'descriptions' => $allDescriptions,
            'links' => $allLinks,
            'attributes' => $allAttributes,
            'categories' => $allCategories,
            'prices' => $allPrices,
            'availability_statuses' => $allAvailability,
            'stock_quantities' => $allStock,
            'min_order_quantities' => $allMinQty,
            'max_order_quantities' => $allMaxQty,
            'available_for_order' => $this->isAvailableForOrder($product),
            'condition' => $this->getCondition($product),
            'is_virtual' => $this->isVirtual($product),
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

        $allNames = [];
        $allDescriptions = [];
        $allLinks = [];
        $allAttributes = [];
        $allPrices = [];
        $allCategories = [];
        $allBrands = [];
        $allImages = [];
        $allMinQty = [];
        $allMaxQty = [];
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
            $minOrderQty = null;
            $maxOrderQty = null;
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
                    if (!$this->isShown($storeProduct)) {
                        // Status is website-scoped and visibility is per store
                        // view: its visitors don't see the product here.
                        continue;
                    }

                    $names[$language] = $storeProduct->getName();
                    $descriptions[$language] = $this->renderDescription($storeProduct);
                    $link = $this->getStorefrontUrl()->productUrl($storeProduct);
                    if ($link !== null) {
                        $links[$language] = $link;
                    }
                    $attrs = $this->getProductAttributes($storeProduct);
                    $attributes[$language] = $attrs ?: (object) [];
                    $categories[$language] = $this->getCategories($storeProduct);

                    $configurableAttributes = $typeInstance->getConfigurableAttributesAsArray($storeProduct);
                    $langVariationNames = [];
                    foreach ($configurableAttributes as $attr) {
                        $langVariationNames[] = $this->getOptionName($attr);
                    }
                    $variationAttrs[$language] = $langVariationNames;

                    $newPrices = $this->buildPriceEntries($storeProduct, $storeId, $seenCurrencies);
                    array_push($prices, ...$newPrices);

                    if ($isFirstStoreView) {
                        $brand = $this->getBrand($storeProduct);
                        $images = $this->getProductImages($storeProduct);
                        $minOrderQty = $this->getMinOrderQty($storeProduct);
                        $maxOrderQty = $this->getMaxOrderQty($storeProduct);
                        $isFirstStoreView = false;
                    }
                } catch (\Throwable $e) {
                    $this->formatErrorCount++;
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
            $allLinks[$channel] = $links ?: (object) [];
            $allAttributes[$channel] = $attributes;
            $allPrices[$channel] = $prices;
            $allCategories[$channel] = $categories;
            if ($brand !== null) {
                $allBrands[$channel] = $brand;
            }
            $allImages[$channel] = $images ?? [];
            $allMinQty[$channel] = $minOrderQty ?? 1;
            $allMaxQty[$channel] = $maxOrderQty;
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

        // Aggregate parent availability from children using a three-state
        // ladder so a child on backorder is preserved as 'backorder' on the
        // parent rather than collapsed to 'available'. A plainly available
        // child wins outright; otherwise a backorder-able child surfaces the
        // parent as 'backorder' (still sellable); only when every child is
        // out of stock does the parent fall to 'out_of_stock'. Matches the
        // PrestaShop / WooCommerce reference aggregation so all integrations
        // label a backorder-only configurable product identically.
        $parentAvailability = [];
        foreach (array_keys($allNames) as $ch) {
            $ch = (string) $ch;
            $status = self::AVAILABILITY_OUT_OF_STOCK;
            foreach ($childEvents as $childEvent) {
                $childStatus = $childEvent['data']['availability_statuses'][$ch] ?? null;
                if ($childStatus === self::AVAILABILITY_AVAILABLE) {
                    $status = self::AVAILABILITY_AVAILABLE;
                    break;
                }
                if ($childStatus === self::AVAILABILITY_BACKORDER) {
                    $status = self::AVAILABILITY_BACKORDER;
                }
            }
            $parentAvailability[$ch] = $status;
        }

        $data = [
            'identification_number' => 'product-' . $product->getId(),
            'sku' => $product->getSku(),
            'channels' => array_map('strval', array_keys($allNames)),
            'names' => $allNames,
            'descriptions' => $allDescriptions,
            'links' => $allLinks,
            'attributes' => $allAttributes,
            'categories' => $allCategories,
            'prices' => $allPrices,
            'availability_statuses' => $parentAvailability,
            'stock_quantities' => array_fill_keys(array_map('strval', array_keys($allNames)), null),
            'min_order_quantities' => $allMinQty,
            'max_order_quantities' => $allMaxQty,
            'available_for_order' => $this->isAvailableForOrder($product),
            'condition' => $this->getCondition($product),
            'is_virtual' => $this->isVirtual($product),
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
        $allNames = [];
        $allLinks = [];
        $allAttributes = [];
        $allPrices = [];
        $allImages = [];
        $allAvailability = [];
        $allStock = [];
        $allMinQty = [];
        $allMaxQty = [];

        foreach ($channelGroups as $channel => $storeViewIds) {
            $channel = (string) $channel;
            $names = [];
            $links = [];
            $attributes = [];
            $prices = [];
            $seenCurrencies = [];
            $images = null;
            $stockInfo = null;
            $minOrderQty = null;
            $maxOrderQty = null;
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
                    // A variation is Not Visible Individually by design; only its parent must be shown.
                    if (!$this->isShown($storeParent) || !$this->isEnabled($storeChild)) {
                        continue;
                    }

                    // Before the options: it also resets their attributes' names to this store view.
                    $parentSpecs = $this->getProductAttributes($storeParent);
                    $configurableAttributes = $typeInstance->getConfigurableAttributesAsArray($storeParent);
                    $variantAttributes = [];
                    foreach ($configurableAttributes as $attr) {
                        $attrCode = $attr['attribute_code'];
                        $label = $this->getOptionName($attr);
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
                    $link = $this->getStorefrontUrl()->productUrl($storeParent);
                    if ($link !== null) {
                        $links[$language] = $link;
                    }
                    $merged = array_replace($parentSpecs, $variantAttributes);
                    $attributes[$language] = $merged ?: (object) [];

                    $newPrices = $this->buildPriceEntries($storeChild, $storeId, $seenCurrencies);
                    array_push($prices, ...$newPrices);

                    if ($isFirstStoreView) {
                        $childImages = $this->getProductImages($storeChild);
                        $images = !empty($childImages) ? $childImages : $this->getProductImages($storeParent);
                        $stockInfo = $this->getStockInfo($storeChild);
                        $minOrderQty = $this->getMinOrderQty($storeChild);
                        $maxOrderQty = $this->getMaxOrderQty($storeChild);
                        $isFirstStoreView = false;
                    }
                } catch (\Throwable $e) {
                    $this->formatErrorCount++;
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
            $allLinks[$channel] = $links ?: (object) [];
            $allAttributes[$channel] = $attributes;
            $allPrices[$channel] = $prices;
            $allImages[$channel] = $images ?? [];
            $allAvailability[$channel] = $stockInfo ? $stockInfo['status'] : self::AVAILABILITY_OUT_OF_STOCK;
            $allStock[$channel] = $stockInfo ? $stockInfo['quantity'] : null;
            $allMinQty[$channel] = $minOrderQty ?? 1;
            $allMaxQty[$channel] = $maxOrderQty;
        }

        if (empty($allNames)) {
            return null;
        }

        // Descriptions, categories, brands, variation_attributes and is_parent
        // are not sent: Emporiqa takes them from the parent or resets them.
        $data = [
            'identification_number' => 'variation-' . $child->getId(),
            'sku' => $child->getSku(),
            'channels' => array_map('strval', array_keys($allNames)),
            'names' => $allNames,
            'links' => $allLinks,
            'attributes' => $allAttributes,
            'prices' => $allPrices,
            'availability_statuses' => $allAvailability,
            'stock_quantities' => $allStock,
            'min_order_quantities' => $allMinQty,
            'max_order_quantities' => $allMaxQty,
            // A variation is always "Not Visible Individually" in Magento (you
            // buy it through the parent), so the visibility-based check used for
            // standalone products would wrongly flag every variation
            // not-orderable. A variation is orderable as long as it's enabled;
            // disabled children are already skipped before reaching here.
            // Matches the WooCommerce/Sylius reference integrations.
            'available_for_order' => (int) $child->getStatus() === Status::STATUS_ENABLED,
            'condition' => $this->getCondition($child),
            'is_virtual' => $this->isVirtual($child),
            'images' => $allImages,
            'parent_sku' => $parent->getSku(),
        ];

        return ['type' => $eventType, 'data' => $data];
    }

    /**
     * Build price entries for all available currencies of a store view, as a
     * guest sees them.
     *
     * @param array<string, bool> $seenCurrencies Tracks already-collected currencies to avoid duplicates
     * @return array<int, array<string, mixed>>
     */
    private function buildPriceEntries(Product $product, int $storeId, array &$seenCurrencies): array
    {
        $store = $this->storeManager->getStore($storeId);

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
            $entry = $this->buildPriceEntry($product, $store, $currency, new PriceAudience());
            if ($entry !== null) {
                $entries[] = $entry;
                $seenCurrencies[$currency] = true;
            }
        }

        return $entries;
    }

    /**
     * One price entry as a given customer sees it in a store view: their
     * group's tiers, group prices and catalog rules, taxed for their tax
     * class and address. Call inside a frontend emulation of the store view.
     * The group is set on the product for the computation and removed after.
     */
    public function buildCustomerPriceEntry(Product $product, int $storeId, string $currency, PriceAudience $audience): ?array
    {
        try {
            return $this->buildPriceEntry($product, $this->storeManager->getStore($storeId), $currency, $audience);
        } finally {
            $product->unsetData('customer_group_id');
        }
    }

    /**
     * Whether the store view shows catalog prices with tax ("Including" or
     * "Both", which shows the price with tax first).
     *
     * @param object $store Concrete Store model
     */
    public function displaysPricesInclTax(object $store): bool
    {
        return in_array(
            (int) $store->getConfig(self::XML_PATH_PRICE_DISPLAY_TYPE),
            [self::DISPLAY_TYPE_INCLUDING_TAX, self::DISPLAY_TYPE_BOTH],
            true
        );
    }

    /**
     * Build a price entry for a product in a given currency: what the
     * storefront shows the audience for one unit, and the tiers the cart
     * charges.
     *
     * @param object $store Concrete Store model for currency conversion
     */
    private function buildPriceEntry(Product $product, object $store, string $currency, PriceAudience $audience): ?array
    {
        $storeId = (int) $store->getId();
        $baseCurrencyCode = (string) $store->getBaseCurrencyCode();
        // Catalog rules in the admin and cron areas apply only when the
        // product names its group, and quantity 1 is what applies a group
        // price (a tier at quantity 1); getFinalPrice() without a quantity
        // skips it, though the product page and the cart charge it.
        $product->setData('customer_group_id', $audience->groupId);
        $currentPrice = (float) $product->getFinalPrice(1);
        $regularPrice = (float) $product->getPrice();
        $fromPricingFramework = false;

        // Configurable parents and dynamic bundles have no price of their own.
        // A configurable's comes from the pricing framework: its base amounts
        // carry no tax adjustment (the values do, for a store showing prices
        // with tax) and are in the store's display currency. A dynamic
        // bundle's framework amount came converted in a storefront request
        // and unconverted from the CLI (Magento 2.4.7), so it comes from the
        // bundle price model instead, which works in base currency, on the
        // catalog's own tax basis.
        if ($product->getTypeId() === Configurable::TYPE_CODE) {
            try {
                $priceInfo = $product->getPriceInfo();
                $frameworkPrice = (float) $priceInfo->getPrice('final_price')->getAmount()->getBaseAmount();
                if ($frameworkPrice > 0) {
                    $currentPrice = $frameworkPrice;
                    $regularPrice = (float) $priceInfo->getPrice('regular_price')->getAmount()->getBaseAmount();
                    $fromPricingFramework = true;
                }
            } catch (\Throwable $e) {
                // Keep getFinalPrice().
            }
        } elseif ($product->getTypeId() === 'bundle' && $currentPrice <= 0) {
            try {
                /** @var \Magento\Bundle\Model\Product\Price $bundlePrice */
                $bundlePrice = $product->getPriceModel();
                $currentPrice = (float) $bundlePrice->getTotalPrices(
                    $product,
                    'min',
                    (bool) $store->getConfig(self::XML_PATH_PRICE_INCLUDES_TAX),
                    true
                );
                // The product page shows a dynamic bundle as From/To, never as reduced.
                $regularPrice = $currentPrice;
            } catch (\Throwable $e) {
                // Fall through to the zero-price check below.
            }
        }

        // Pull display-currency values back to base currency so the rate
        // logic below stays uniform across product types.
        if ($fromPricingFramework && $store->getCurrentCurrencyCode() !== $baseCurrencyCode) {
            try {
                $displayRate = (float) $store->getBaseCurrency()->getRate($store->getCurrentCurrencyCode());
                if ($displayRate > 0) {
                    $currentPrice /= $displayRate;
                    $regularPrice /= $displayRate;
                }
            } catch (\Throwable $e) {
                // Best-effort: fall back to raw value.
            }
        }

        // Grouped products don't have their own price or tax class: the
        // cheapest child's price, taxed as that child.
        $taxProduct = $product;
        if ($product->getTypeId() === 'grouped' && $currentPrice <= 0 && $regularPrice <= 0) {
            /** @var \Magento\GroupedProduct\Model\Product\Type\Grouped $groupedType */
            $groupedType = $product->getTypeInstance();
            $children = $groupedType->getAssociatedProducts($product);
            foreach ($children as $child) {
                $child->setData('customer_group_id', $audience->groupId);
                $childPrice = (float) $child->getFinalPrice(1);
                if ($childPrice > 0 && ($currentPrice <= 0 || $childPrice < $currentPrice)) {
                    $currentPrice = $childPrice;
                    $taxProduct = $child;
                }
                $childRegular = (float) $child->getPrice();
                if ($childRegular > 0 && ($regularPrice <= 0 || $childRegular < $regularPrice)) {
                    $regularPrice = $childRegular;
                }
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

        // current_price, regular_price and the tiers are what the storefront
        // shows: with tax when tax/display/type is "Including" or "Both",
        // without when "Excluding". Like the storefront, an amount is
        // converted to the currency first and taxed after, for the audience's
        // tax class and address (none: the store's default destination).
        $displayInclTax = $this->displaysPricesInclTax($store);
        $tax = function (float $price, bool $inclTax) use ($taxProduct, $storeId, $audience): float {
            if ($price <= 0) {
                return $price;
            }
            try {
                return (float) $this->taxHelper->getTaxPrice(
                    $taxProduct,
                    $price,
                    $inclTax,
                    $audience->shippingAddress,
                    $audience->billingAddress,
                    $audience->customerTaxClassId,
                    $storeId
                );
            } catch (\Throwable $e) {
                return $price;
            }
        };
        $toDisplay = fn (float $price): float => round($tax(round($price * $rate, 2), $displayInclTax), 2);

        $convertedCurrent = $toDisplay($currentPrice);
        $convertedRegular = $toDisplay($regularPrice);

        $entry = [
            'currency' => $currency,
            'current_price' => $convertedCurrent,
        ];

        if ($convertedRegular > $convertedCurrent) {
            $entry['regular_price'] = $convertedRegular;
        }

        $priceInclTax = round($tax(round($currentPrice * $rate, 2), true), 2);
        $priceExclTax = round($tax(round($currentPrice * $rate, 2), false), 2);
        if (abs($priceInclTax - $priceExclTax) > 0.001) {
            $entry['price_incl_tax'] = $priceInclTax;
            $entry['price_excl_tax'] = $priceExclTax;
        }

        // Tier prices — also converted.
        // Two filters apply: (1) customer group, (2) website scope.
        //
        // (1) Customer group: only tiers for ALL customer groups and for the
        //     audience's own group (NOT LOGGED IN in the public sync). Tiers
        //     bound to any other group (Wholesale, Retailer, Adobe Commerce B2B
        //     groups) must NOT leak to the chat assistant, which talks to
        //     public shoppers.
        //
        // (2) Website scope: tier prices on Magento can be scoped per website
        //     (when `catalog/price/scope = Website`). $product->getTierPrices()
        //     returns the raw EAV rows including tiers for other websites — we
        //     must exclude those so the chat for Website A never sees a tier
        //     configured for Website B. website_id=0 means "All Websites".
        $tierPrices = $product->getTierPrices();
        if (!empty($tierPrices)) {
            $currentWebsiteId = (int) $store->getWebsiteId();
            $byQty = [];
            foreach ($tierPrices as $tier) {
                $groupId = (int) $tier->getCustomerGroupId();
                if ($groupId !== CustomerGroup::CUST_GROUP_ALL && $groupId !== $audience->groupId) {
                    continue;
                }
                $tierWebsiteId = $this->getTierWebsiteId($tier);
                if ($tierWebsiteId !== 0 && $tierWebsiteId !== $currentWebsiteId) {
                    continue;
                }
                // Magento allows a fractional break (2.5); whole units first
                // reach it at the next integer.
                $qty = (int) ceil((float) $tier->getQty() - 0.0001);
                $price = (float) $tier->getValue();
                if ($qty > 0 && $price > 0) {
                    $price = $toDisplay($price);
                    // An all-groups and a group tier at one quantity: Magento
                    // charges the lower.
                    $byQty[$qty] = isset($byQty[$qty]) ? min($byQty[$qty], $price) : $price;
                }
            }
            // The cart charges min(final price, every tier reached), so a tier
            // at or above the final price (a special price or catalog rule
            // undercutting it, or a group price at quantity 1), or above a
            // smaller-quantity tier, never applies. Sending it would quote a
            // bulk price higher than the single-unit one.
            ksort($byQty);
            $tiers = [];
            $best = $convertedCurrent;
            foreach ($byQty as $qty => $price) {
                if ($price < $best) {
                    $tiers[] = ['min_quantity' => $qty, 'price' => $price];
                    $best = $price;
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

    /**
     * The description as the product page shows it: Magento's catalog output
     * helper resolves {{widget}} / {{block}} / {{media}} directives and Page
     * Builder content (or escapes the text when HTML isn't allowed on the
     * storefront). Widget templates only exist in the frontend area, so this
     * runs in that area; from the admin, CLI or a queue consumer a widget
     * would otherwise fail and replace the whole description with an error.
     *
     * @throws \RuntimeException When the description could not be rendered
     */
    private function renderDescription(Product $product): string
    {
        return $this->getStorefrontUrl()->typedLinks(
            $this->stripHtmlForText(
                $this->renderAttribute($product, (string) $product->getDescription(), 'description')
            ),
            (int) $this->storeManager->getStore()->getId(),
            ['product_id' => $product->getId(), 'attribute' => 'description']
        );
    }

    private function renderAttribute(Product $product, string $html, string $code): string
    {
        if ($html === '' || $this->outputHelper === null || $this->appState === null) {
            return $html;
        }

        $render = fn (): string => (string) $this->outputHelper->productAttribute($product, $html, $code);
        try {
            $area = $this->appState->getAreaCode();
        } catch (LocalizedException $e) {
            $area = null;
        }
        $rendered = $area === Area::AREA_FRONTEND
            ? $render()
            : $this->appState->emulateAreaCode(Area::AREA_FRONTEND, $render);

        if (str_starts_with($rendered, 'Error filtering template')
            || $rendered === (string) __("We're sorry, an error has occurred while generating this content.")
        ) {
            throw new \RuntimeException("Rendering the $code failed: " . mb_substr($rendered, 0, 300));
        }

        return $rendered;
    }

    /**
     * Strip Magento-specific noise from a raw HTML description, leaving the
     * structural HTML intact for Emporiqa's downstream BeautifulSoup parser
     * to handle (it extracts text with paragraph boundaries via
     * `get_text(separator="\n", strip=True)`).
     *
     * What we strip:
     *   - `<style>` block content. Magento Page Builder serializes its CSS
     *     rules inline (e.g. `<style>#html-body [data-pb-style=…]{…}</style>`),
     *     and BeautifulSoup's `get_text` includes `<style>` content by
     *     default — without this step, the CSS leaks into shopper-facing
     *     recommendations.
     *   - `<script>` and `<noscript>` content (same reason).
     *   - HTML comments (TinyMCE / WYSIWYG artifacts, IE conditional blocks).
     *
     * What we keep: paragraph / heading / list / table tags. Emporiqa's
     * chunker uses those to segment content semantically.
     *
     * This mirrors PrestaShop and WooCommerce product handling, which send
     * raw HTML. Only the Magento-specific Page Builder CSS injection
     * requires our intervention.
     */
    private function stripHtmlForText(string $html): string
    {
        if ($html === '') {
            return '';
        }
        $cleaned = preg_replace('#<(style|script|noscript)\b[^>]*>.*?</\1>#is', '', $html);
        $cleaned = preg_replace('#<!--.*?-->#s', '', (string) $cleaned);
        return trim((string) $cleaned);
    }

    /**
     * Per-product minimum order quantity. Read from the legacy
     * `cataloginventory_stock_item.min_sale_qty` column via StockRegistry —
     * MSI doesn't expose a per-product minimum (only per-source stock counts).
     * Clamped to >=1 so a misconfigured 0 never breaks the cart math; the
     * column default is 1 anyway. Same shape as PrestaShop:
     * `min_order_quantities: {channel_key: int}` lives next to
     * `stock_quantities` in the payload.
     */
    private function getMinOrderQty(Product $product): int
    {
        try {
            $stockItem = $this->stockRegistry->getStockItem($product->getId());
            $min = (int) $stockItem->getMinSaleQty();
            return max(1, $min);
        } catch (\Throwable $e) {
            return 1;
        }
    }

    /**
     * Per-product maximum order quantity. Read from the legacy
     * `cataloginventory_stock_item.max_sale_qty` column via StockRegistry —
     * MSI doesn't expose a per-product maximum. A value of <= 0 means "no
     * limit" and is returned as null. Same shape as `getMinOrderQty()`:
     * `max_order_quantities: {channel_key: int|null}` lives next to
     * `min_order_quantities` in the payload.
     */
    private function getMaxOrderQty(Product $product): ?int
    {
        try {
            $stockItem = $this->stockRegistry->getStockItem($product->getId());
            $max = (int) $stockItem->getMaxSaleQty();
            return $max > 0 ? $max : null;
        } catch (\Throwable $e) {
            return null;
        }
    }

    /**
     * Whether the product can be ordered via the chat assistant. True when the
     * product is enabled AND visible (visibility != "not visible individually")
     * — a product hidden from catalog and search has no public buy path.
     * Product-level scalar (same across channels); defaults to true on error.
     */
    private function isAvailableForOrder(Product $product): bool
    {
        try {
            if ((int) $product->getStatus() !== Status::STATUS_ENABLED) {
                return false;
            }
            return (int) $product->getVisibility() !== Visibility::VISIBILITY_NOT_VISIBLE;
        } catch (\Throwable $e) {
            return true;
        }
    }

    /**
     * Optional product condition (e.g. "new", "used", "refurbished").
     *
     * Magento core has no condition concept, so we read an optional EAV /
     * custom attribute named `condition` if the merchant has added one,
     * preferring its option label via getAttributeText(). Returns null when
     * the attribute is absent or empty — defensive by design.
     */
    private function getCondition(Product $product): ?string
    {
        try {
            $text = $product->getAttributeText('condition');
            if ($text) {
                return is_array($text) ? implode(', ', $text) : (string) $text;
            }
        } catch (\Throwable $e) {
            // No `condition` attribute on this attribute set — fall through.
        }

        $raw = $product->getData('condition');
        if ($raw !== null && $raw !== '' && !is_array($raw)) {
            return (string) $raw;
        }

        return null;
    }

    private function isEnabled(Product $product): bool
    {
        return (int) $product->getStatus() === Status::STATUS_ENABLED;
    }

    /**
     * Enabled and visible in the catalog or search, as the full sync lists
     * products. A "Not Visible Individually" product is only a variation or a
     * component of another product, so it is not sent on its own.
     *
     * @param Product $product
     * @return bool
     */
    private function isShown(Product $product): bool
    {
        return $this->isEnabled($product)
            && (int) $product->getVisibility() !== Visibility::VISIBILITY_NOT_VISIBLE;
    }

    /**
     * Whether the product is non-shippable (virtual or downloadable).
     */
    private function isVirtual(Product $product): bool
    {
        return in_array($product->getTypeId(), ['virtual', 'downloadable'], true);
    }

    private function getStockInfo(Product $product): array
    {
        if (in_array($product->getTypeId(), self::COMPOSITE_TYPES, true)) {
            return $this->getCompositeStockInfo($product);
        }

        // Try MSI first
        if ($this->salableQtyService !== null) {
            try {
                $salableData = $this->salableQtyService->execute($product->getSku());
                if (!empty($salableData)) {
                    $totalQty = 0;
                    foreach ($salableData as $stockData) {
                        $totalQty += (float) ($stockData['qty'] ?? 0);
                    }
                    if ($totalQty > 0) {
                        return [
                            'status' => self::AVAILABILITY_AVAILABLE,
                            'quantity' => (int) $totalQty,
                        ];
                    }

                    // Salable qty is 0, but that does not by itself mean the item
                    // is unsellable: an unmanaged (manage_stock=No) item is sold
                    // as unlimited, and a managed item with backorders enabled is
                    // still orderable. Consult the same sellability signals as the
                    // legacy branch so the chat is not told an in-fact-sellable
                    // item is plain out_of_stock.
                    try {
                        $stockItem = $this->stockRegistry->getStockItem($product->getId());
                        if (!(bool) $stockItem->getManageStock()) {
                            return [
                                'status' => self::AVAILABILITY_AVAILABLE,
                                'quantity' => null,
                            ];
                        }
                        if ($stockItem->getBackorders() > 0) {
                            return [
                                'status' => self::AVAILABILITY_BACKORDER,
                                'quantity' => (int) $totalQty,
                            ];
                        }
                    } catch (\Throwable $e) {
                        // Stock-item read failed; fall through to the
                        // out_of_stock default below (the legacy branch would
                        // hit the same failing getStockItem() call anyway).
                    }

                    return [
                        'status' => self::AVAILABILITY_OUT_OF_STOCK,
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
            $manageStock = (bool) $stockItem->getManageStock();
            $qty = $manageStock ? (int) $stockItem->getQty() : null;

            // When stock is managed, derive availability from the live quantity
            // + backorders rather than the denormalized is_in_stock flag.
            // Magento can update is_in_stock separately from (and a beat after)
            // the quantity, so at the moment our stock-change observer fires it
            // may still hold the pre-save value — leaking a stale "available"
            // for a just-sold-out item, or "out_of_stock" for a just-restocked
            // one (with quantity > 0). The quantity is already correct at that
            // point. Unmanaged stock has no quantity, so it falls back to the
            // is_in_stock flag. Mirrors the WooCommerce formatter fix.
            if ($manageStock) {
                if ($qty > 0) {
                    $status = self::AVAILABILITY_AVAILABLE;
                } elseif ($stockItem->getBackorders() > 0) {
                    $status = self::AVAILABILITY_BACKORDER;
                } else {
                    $status = self::AVAILABILITY_OUT_OF_STOCK;
                }
            } else {
                $status = $isInStock
                    ? self::AVAILABILITY_AVAILABLE
                    : self::AVAILABILITY_OUT_OF_STOCK;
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
     * A bundle or grouped product has no quantity of its own: MSI keeps no
     * salable quantity for it, and its legacy stock item holds qty 0 with
     * managed stock, which read as plain out of stock while the storefront
     * sells it. Availability is what the storefront uses, isSalable(): the
     * product's stock status (Magento's stock indexer derives it from the
     * children, with or without MSI) and, for a bundle, its required options.
     * The quantity is unknown, so null.
     *
     * @return array{status: string, quantity: null}
     */
    private function getCompositeStockInfo(Product $product): array
    {
        try {
            $salable = $product->hasData('is_salable')
                ? $product->isSalable()
                // Loaded without its stock status (not through the repository):
                // read the indexed status rather than assume it is in stock.
                : (bool) $this->stockRegistry->getProductStockStatus((int) $product->getId()) && $product->isSalable();
        } catch (\Throwable $e) {
            $salable = false;
        }

        return [
            'status' => $salable ? self::AVAILABILITY_AVAILABLE : self::AVAILABILITY_OUT_OF_STOCK,
            'quantity' => null,
        ];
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
            /** @var \Magento\Catalog\Model\ResourceModel\Product $resource */
            $resource = $product->getResource();
            $attribute = $resource->getAttribute($attrCode);
            // A text attribute has no option label: its value is the brand.
            $value = $attribute && $attribute->usesSource()
                ? $product->getAttributeText($attrCode)
                : $product->getData($attrCode);
        } catch (\Throwable $e) {
            return null;
        }

        if ($value) {
            return is_array($value) ? implode(', ', $value) : (string) $value;
        }

        return null;
    }

    /**
     * A variation option's name as the product page shows it. `label` is a copy
     * of the attribute's admin label, the same in every store view.
     *
     * @param array<string, mixed> $attribute From getConfigurableAttributesAsArray()
     */
    private function getOptionName(array $attribute): string
    {
        $name = ($attribute['store_label'] ?? '') ?: $attribute['label'] ?? $attribute['attribute_code'] ?? '';

        return (string) $name;
    }

    private function getProductAttributes(Product $product): array
    {
        $attributes = [];
        $typedSpecs = [];
        $skipCodes = ['name', 'description', 'short_description', 'sku', 'price', 'special_price',
            'image', 'small_image', 'thumbnail', 'url_key', 'status', 'visibility',
            'tax_class_id', 'weight', 'category_ids'];

        $brandAttribute = $this->config->getBrandAttribute();
        if ($brandAttribute !== '') {
            $skipCodes[] = $brandAttribute;
        }

        foreach ($product->getAttributes() as $attribute) {
            // Magento shares one attribute object across the store views of a
            // process, with the label of the one that loaded it first. Without
            // it, getStoreLabel() looks the label up for the current store view.
            $attribute->unsetData('store_label');

            $code = $attribute->getAttributeCode();
            if (in_array($code, $skipCodes, true)) {
                continue;
            }
            if (!$attribute->getIsVisibleOnFront()) {
                continue;
            }

            if (!$attribute->usesSource() && in_array($attribute->getFrontendInput(), self::TYPED_INPUTS, true)) {
                $spec = $this->getTypedSpec($product, $attribute);
                if ($spec !== '') {
                    $typedSpecs[$attribute->getStoreLabel() ?: $code] ??= $spec;
                }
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

        return $attributes + $typedSpecs;
    }

    /**
     * What the storefront's "More Information" table shows for a text, text
     * area, date or decimal attribute, as plain text. Empty when it has no value.
     */
    private function getTypedSpec(Product $product, object $attribute): string
    {
        $code = $attribute->getAttributeCode();
        try {
            $value = $attribute->getFrontend()->getValue($product);
            if (!is_scalar($value) && !$value instanceof \Stringable) {
                return '';
            }
            $value = trim((string) $value);

            // The database pads decimals with zeros ("12.500000") and dates with a midnight time.
            if ($attribute->getBackendType() === 'decimal' && is_numeric($value)) {
                return str_contains($value, '.') ? rtrim(rtrim($value, '0'), '.') : $value;
            }
            if ($attribute->getBackendType() === 'datetime') {
                return (string) preg_replace('/^(\d{4}-\d{2}-\d{2}) 00:00:00$/', '$1', $value);
            }

            // Page Builder keeps the HTML of its "HTML Code" element escaped.
            if ((str_contains($value, '{{') || str_contains($value, 'data-content-type="html"'))
                && $attribute->getData('is_wysiwyg_enabled')
                && $attribute->getData('is_html_allowed_on_front')
            ) {
                $value = $this->renderAttribute($product, $value, $code);
            }

            return $this->specToText($value, ['product_id' => $product->getId(), 'attribute' => $code]);
        } catch (\Throwable $e) {
            $this->logger->warning('Emporiqa: a product attribute could not be read and was not sent', [
                'product_id' => $product->getId(),
                'attribute' => $code,
                'error' => $e->getMessage(),
            ]);
            return '';
        }
    }

    /**
     * Plain text of a spec: a link becomes "text (address)", rows and
     * paragraphs become lines. "<40 dB" is text, so strip_tags() is only the last resort.
     *
     * @param array<string, mixed> $context For the log
     */
    private function specToText(string $html, array $context): string
    {
        $storeId = (int) $this->storeManager->getStore()->getId();
        // One invalid byte would make the /u patterns below drop the whole text.
        $html = $this->stripHtmlForText(mb_scrub($html, 'UTF-8'));
        $text = preg_replace_callback(
            // A link that is never closed ends at the next one, so it is only a tag.
            '#(<a\s' . StorefrontUrl::TAG_REST . ')((?:[^<]++|<(?!/?a[\s>]))*+)</a\s*+>#i',
            function (array $link) use ($storeId, $context): string {
                $href = $this->getStorefrontUrl()->hrefOf($link[1]);
                $url = $this->getStorefrontUrl()->typedUrl($href, $storeId, $context);
                $label = trim((string) preg_replace('#</?[a-z]' . StorefrontUrl::TAG_REST . '#i', '', $link[2]));
                $isLabelled = $label !== '' && $this->decodeEntities($label) !== $href;
                if ($url === null) {
                    return $isLabelled ? $link[2] : '';
                }
                // The whole text is decoded and cleared of tags below.
                $url = str_replace(['&', '<'], ['&amp;', '&lt;'], $url);

                return $isLabelled ? "$label ($url)" : $url;
            },
            $html
        );
        if ($text === null) {
            $this->logUnreadLinks($context);
            $text = $html;
        }
        $text = preg_replace(
            [
                '#</?(?:br|hr|p|div|h[1-6]|ul|ol|li|dl|dt|dd|table|tr|blockquote|pre|section)\b'
                    . StorefrontUrl::TAG_REST . '#i',
                '#</?t[dh]\b' . StorefrontUrl::TAG_REST . '#i',
                '#</?[a-z]' . StorefrontUrl::TAG_REST . '#i',
            ],
            ["\n", ' ', ''],
            $text
        ) ?? strip_tags($text);
        $text = $this->decodeEntities($text);
        $text = trim((string) preg_replace(['/[^\S\n]+/u', '/ ?\n\s*/u'], [' ', "\n"], $text));

        if (mb_strlen($text) <= self::MAX_SPEC_LENGTH) {
            return $text;
        }

        // Drop the last word, which may be half an address. Languages written
        // without spaces have no such word, hence the bound.
        $text = mb_substr($text, 0, self::MAX_SPEC_LENGTH);
        return preg_replace('/\s+\S{0,300}$/u', '', $text) . '…';
    }

    /**
     * Once per text: a product's specs are read again for each variation and store view.
     *
     * @param array<string, mixed> $context
     * @return void
     */
    private function logUnreadLinks(array $context): void
    {
        $text = implode('|', $context);
        if (!isset($this->loggedTexts[$text])) {
            $this->loggedTexts[$text] = true;
            $this->logger->warning(
                'Emporiqa: the links in a spec could not be read; it was sent without their addresses',
                $context + ['error' => preg_last_error_msg()]
            );
        }
    }

    private function decodeEntities(string $text): string
    {
        return html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }

    private function getStorefrontUrl(): StorefrontUrl
    {
        return $this->storefrontUrl ??= ObjectManager::getInstance()->get(StorefrontUrl::class);
    }

    private function getProductImages(Product $product): array
    {
        $images = [];
        $gallery = $product->getMediaGalleryImages();

        if ($gallery) {
            foreach ($gallery as $image) {
                $url = $this->getStorefrontUrl()->guard(
                    (string) $image->getUrl(),
                    ['product_id' => $product->getId(), 'field' => 'image'],
                );
                if ($url !== null) {
                    $images[] = $url;
                }
            }
        }

        return $images;
    }
}
