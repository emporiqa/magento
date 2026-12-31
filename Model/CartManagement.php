<?php

declare(strict_types=1);

namespace Emporiqa\ChatAssistant\Model;

use Emporiqa\ChatAssistant\Api\CartManagementInterface;
use Magento\Catalog\Model\Product;
use Magento\Checkout\Model\Session as CheckoutSession;
use Magento\ConfigurableProduct\Model\Product\Type\Configurable;
use Magento\ConfigurableProduct\Model\ResourceModel\Product\Type\Configurable as ConfigurableTypeResource;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\UrlInterface;
use Magento\Framework\Webapi\Rest\Response;
use Magento\Quote\Api\CartRepositoryInterface;
use Magento\Quote\Model\Quote;
use Magento\Quote\Model\Quote\Item as QuoteItem;
use Magento\Store\Model\StoreManagerInterface;
use Magento\Tax\Model\Config as TaxConfig;
use Psr\Log\LoggerInterface;

class CartManagement implements CartManagementInterface
{
    private const MAX_ITEMS_PER_REQUEST = 50;

    public function __construct(
        private CheckoutSession $checkoutSession,
        private CartRepositoryInterface $cartRepository,
        private StoreManagerInterface $storeManager,
        private RequestInterface $request,
        private UrlInterface $urlBuilder,
        private LoggerInterface $logger,
        private ConfigurableTypeResource $configurableTypeResource,
        private StorefrontProducts $storefrontProducts,
        private StorefrontUrl $storefrontUrl,
        private TaxConfig $taxConfig,
        // Wired in di.xml; without it a fixed product tax is left out of the price per piece.
        private ?FixedProductTax $fixedProductTax = null,
        // Wired in di.xml; without it the cart answers carry no Cache-Control of their own.
        private ?Response $response = null,
    ) {}

    public function getCart(): array
    {
        $this->forbidCaching();

        try {
            $quote = $this->checkoutSession->getQuote();
        } catch (\Exception $e) {
            return [
                'success' => true,
                'checkoutUrl' => null,
                'cart' => $this->emptyCart(),
            ];
        }

        return [
            'success' => true,
            'checkoutUrl' => $this->buildCheckoutUrl($quote),
            'cart' => $this->formatCart($quote),
        ];
    }

    public function addItems(): array
    {
        if ($error = $this->validateMutationRequest()) {
            return $error;
        }

        $body = $this->getJsonBody();
        $items = $body['items'] ?? [];

        if (empty($items) || !is_array($items)) {
            return ['success' => false, 'error' => 'No items provided'];
        }
        if (count($items) > self::MAX_ITEMS_PER_REQUEST) {
            return ['success' => false, 'error' => 'Too many items in one request'];
        }

        try {
            $quote = $this->checkoutSession->getQuote();

            foreach ($items as $item) {
                $rawId = $item['variation_id'] ?? $item['product_id'] ?? null;
                $entityId = $this->extractEntityId($rawId);
                if ($entityId === null) {
                    continue;
                }

                // Preserve fractional quantities (items sold by weight);
                // Magento's qty column is decimal(12,4).
                $quantity = (float) ($item['quantity'] ?? 1);
                if ($quantity <= 0) {
                    $quantity = 1.0;
                }
                $this->addProductToQuote($quote, $entityId, $quantity);
            }

            $this->saveQuote($quote);

            return [
                'success' => true,
                'checkoutUrl' => $this->buildCheckoutUrl($quote),
                'cart' => $this->formatCart($quote),
            ];
        } catch (\Magento\Framework\Exception\LocalizedException $e) {
            // Magento's answer to the shopper ("not enough in stock"), not a fault.
            $this->logger->info('Emporiqa cart add refused: ' . $e->getMessage());
            return ['success' => false, 'error' => $e->getMessage()];
        } catch (\Exception $e) {
            $this->logger->error('Emporiqa cart add failed: ' . $e->getMessage(), [
                'exception' => $e,
            ]);
            return ['success' => false, 'error' => 'Failed to add item to cart'];
        }
    }

    public function updateItem(): array
    {
        if ($error = $this->validateMutationRequest()) {
            return $error;
        }

        $body = $this->getJsonBody();
        $variationId = $this->extractEntityId($body['variation_id'] ?? null);
        $quantity = $body['quantity'] ?? null;

        if ($variationId === null || $quantity === null) {
            return ['success' => false, 'error' => 'Missing or invalid variation_id or quantity'];
        }

        try {
            $quote = $this->checkoutSession->getQuote();
            $quoteItem = $this->findQuoteItem(
                $quote,
                $variationId,
                $this->extractEntityId($body['product_id'] ?? null)
            );

            if (!$quoteItem) {
                return ['success' => false, 'error' => 'Item not found in cart'];
            }

            // Preserve fractional quantities; only guard against zero/negative.
            $newQty = (float) $quantity;
            if ($newQty <= 0) {
                $newQty = 1.0;
            }
            $oldQty = (float) $quoteItem->getQty();
            $this->setLineQty($quoteItem, $newQty);
            if ($quoteItem->getHasError()) {
                $error = (string) $quoteItem->getMessage();
                $this->setLineQty($quoteItem, $oldQty);
                return ['success' => false, 'error' => $error];
            }
            $this->saveQuote($quote);

            return [
                'success' => true,
                'checkoutUrl' => $this->buildCheckoutUrl($quote),
                'cart' => $this->formatCart($quote),
            ];
        } catch (\Magento\Framework\Exception\LocalizedException $e) {
            $this->logger->info('Emporiqa cart update refused: ' . $e->getMessage());
            return ['success' => false, 'error' => $e->getMessage()];
        } catch (\Exception $e) {
            $this->logger->error('Emporiqa cart update failed: ' . $e->getMessage(), [
                'exception' => $e,
            ]);
            return ['success' => false, 'error' => 'Failed to update cart item'];
        }
    }

    public function removeItem(): array
    {
        if ($error = $this->validateMutationRequest()) {
            return $error;
        }

        $body = $this->getJsonBody();
        $variationId = $this->extractEntityId($body['variation_id'] ?? null);

        if ($variationId === null) {
            return ['success' => false, 'error' => 'Missing or invalid variation_id'];
        }

        try {
            $quote = $this->checkoutSession->getQuote();
            $quoteItem = $this->findQuoteItem(
                $quote,
                $variationId,
                $this->extractEntityId($body['product_id'] ?? null)
            );

            if (!$quoteItem) {
                return ['success' => false, 'error' => 'Item not found in cart'];
            }

            $quote->removeItem($quoteItem->getId());
            $this->saveQuote($quote);

            return [
                'success' => true,
                'checkoutUrl' => $this->buildCheckoutUrl($quote),
                'cart' => $this->formatCart($quote),
            ];
        } catch (\Magento\Framework\Exception\LocalizedException $e) {
            $this->logger->info('Emporiqa cart remove refused: ' . $e->getMessage());
            return ['success' => false, 'error' => $e->getMessage()];
        } catch (\Exception $e) {
            $this->logger->error('Emporiqa cart remove failed: ' . $e->getMessage(), [
                'exception' => $e,
            ]);
            return ['success' => false, 'error' => 'Failed to remove cart item'];
        }
    }

    public function clearCart(): array
    {
        if ($error = $this->validateMutationRequest()) {
            return $error;
        }

        try {
            $quote = $this->checkoutSession->getQuote();

            foreach ($quote->getAllVisibleItems() as $item) {
                $quote->removeItem($item->getId());
            }

            $this->saveQuote($quote);

            return [
                'success' => true,
                'checkoutUrl' => null,
                'cart' => $this->emptyCart(),
            ];
        } catch (\Exception $e) {
            $this->logger->error('Emporiqa cart clear failed: ' . $e->getMessage(), [
                'exception' => $e,
            ]);
            return ['success' => false, 'error' => 'Failed to clear cart'];
        }
    }

    public function getCheckoutUrl(): array
    {
        $this->forbidCaching();

        try {
            $quote = $this->checkoutSession->getQuote();

            if (!$quote->hasItems()) {
                return ['success' => false, 'error' => 'Cart is empty'];
            }

            return [
                'success' => true,
                'checkoutUrl' => $this->buildCheckoutUrl($quote),
            ];
        } catch (\Exception $e) {
            return ['success' => false, 'error' => 'Cart is empty'];
        }
    }

    /**
     * Resolve product ID (could be "product-{id}" or "variation-{id}" from Emporiqa)
     * and add to quote. For configurable product children, resolves super_attribute.
     *
     * Only what a shopper of the quote's store view could add from the
     * storefront: a product on that website, enabled, and visible itself or,
     * for a variation, through a visible configurable parent on that website.
     */
    private function addProductToQuote(Quote $quote, int $productId, float $quantity): void
    {
        $storeId = (int) $quote->getStoreId() ?: (int) $this->storeManager->getStore()->getId();
        $product = $this->storefrontProducts->load($productId, $storeId);
        $parentProduct = $this->storefrontProducts->visibleParent(
            $this->getConfigurableParentIds($productId),
            $storeId
        );
        if ($product === null || ($parentProduct === null && !$this->storefrontProducts->isVisible($product))) {
            throw new \Magento\Framework\Exception\LocalizedException(
                __('This product is not available in this store.')
            );
        }

        if ($parentProduct !== null) {
            $typeInstance = $parentProduct->getTypeInstance();
            $configurableAttributes = $typeInstance->getConfigurableAttributesAsArray($parentProduct);

            $superAttribute = [];
            foreach ($configurableAttributes as $attr) {
                $attrId = $attr['attribute_id'];
                $attrCode = $attr['attribute_code'];
                $value = $product->getData($attrCode);
                if ($value !== null) {
                    $superAttribute[$attrId] = $value;
                }
            }

            $requestInfo = new \Magento\Framework\DataObject([
                'qty' => $quantity,
                'super_attribute' => $superAttribute,
            ]);

            $result = $quote->addProduct($parentProduct, $requestInfo);
        } else {
            $requestInfo = new \Magento\Framework\DataObject(['qty' => $quantity]);
            $result = $quote->addProduct($product, $requestInfo);
        }

        if (is_string($result)) {
            throw new \Magento\Framework\Exception\LocalizedException(__($result));
        }
    }

    /**
     * Magento marks a line whose amount it refuses instead of throwing. As on
     * the cart page, a mark from loading the cart is cleared first.
     */
    private function setLineQty(QuoteItem $item, float $qty): void
    {
        $item->clearMessage();
        $item->setHasError(false);
        $item->setQty($qty);
    }

    /**
     * Totals are collected per quote address, so a new guest quote without
     * addresses has a grand total of 0. Same steps as Magento's Cart::save().
     */
    private function saveQuote(Quote $quote): void
    {
        $quote->getBillingAddress();
        $quote->getShippingAddress()->setCollectShippingRates(true);
        $quote->collectTotals();
        $this->cartRepository->save($quote);
    }

    private function getConfigurableParentIds(int $childId): array
    {
        return $this->configurableTypeResource->getParentIdsByChild($childId);
    }

    /**
     * The one cart line a request means, or null when none or several fit.
     *
     * A line fits by its own product or, for a configurable product, by the
     * chosen variation: a bundle's parts never stand for the bundle. The
     * product ID tells a configurable product's line from the same variation
     * added on its own.
     */
    private function findQuoteItem(Quote $quote, int $variationId, ?int $productId): ?QuoteItem
    {
        $lines = array_filter(
            $quote->getAllVisibleItems(),
            fn (QuoteItem $item) => (int) $item->getProductId() === $variationId
                || $this->variationId($item) === $variationId
        );
        $ofProduct = array_filter($lines, fn (QuoteItem $item) => (int) $item->getProductId() === $productId);
        $lines = $ofProduct ?: $lines;

        return count($lines) === 1 ? reset($lines) : null;
    }

    /**
     * The chosen variation of a configurable product's line, else the line's own product.
     */
    private function variationId(QuoteItem $item): int
    {
        $children = $item->getProductType() === Configurable::TYPE_CODE ? $item->getChildren() : [];
        $child = reset($children);

        return (int) ($child ? $child->getProductId() : $item->getProductId());
    }

    /**
     * The price per piece as the cart page shows it, in the cart's currency.
     * Rounded as Magento does before it multiplies, so price times amount fits.
     */
    private function unitPrice(QuoteItem $item, Quote $quote): float
    {
        $storeId = (int) $quote->getStoreId();
        $withTax = $this->taxConfig->displayCartPricesInclTax($storeId)
            || $this->taxConfig->displayCartPricesBoth($storeId);

        $price = (float) ($withTax ? $item->getPriceInclTax() : $item->getCalculationPrice());

        return round($price + ($this->fixedProductTax?->perPiece($item, $storeId, $withTax) ?? 0.0), 2);
    }

    /**
     * The line's name with the options the shopper chose, as the cart page
     * lists them and as the variation is named in the sync: "Jacket - Red / M".
     */
    private function lineName(QuoteItem $item): string
    {
        $name = (string) $item->getName();
        $product = $item->getProduct();
        if (!$product || $item->getProductType() !== Configurable::TYPE_CODE) {
            return $name;
        }

        /** @var Configurable $type */
        $type = $product->getTypeInstance();
        $options = array_filter(
            array_map('strval', array_column($type->getSelectedAttributesInfo($product), 'value')),
            static fn (string $option): bool => $option !== ''
        );

        return $options ? $name . ' - ' . implode(' / ', $options) : $name;
    }

    private function formatCart(Quote $quote): array
    {
        $items = [];
        $itemCount = 0;

        foreach ($quote->getAllVisibleItems() as $quoteItem) {
            $product = $quoteItem->getProduct();
            // Keep whole quantities as integers but preserve fractional
            // ones (decimal-qty products) instead of truncating 1.5 -> 1.
            $qty = (float) $quoteItem->getQty();
            $qty = fmod($qty, 1.0) === 0.0 ? (int) $qty : $qty;

            $imageUrl = null;
            if ($product) {
                $imageUrl = $this->getProductImageUrl($product);
            }

            $items[] = [
                'product_id' => 'product-' . $quoteItem->getProductId(),
                'variation_id' => 'variation-' . $this->variationId($quoteItem),
                'name' => $this->lineName($quoteItem),
                'quantity' => $qty,
                'unit_price' => $this->unitPrice($quoteItem, $quote),
                'image_url' => $imageUrl,
                'product_url' => $product ? $this->storefrontUrl->productUrl($product) : null,
            ];

            $itemCount += $qty;
        }

        $itemCount = fmod((float) $itemCount, 1.0) === 0.0 ? (int) $itemCount : $itemCount;

        return [
            'items' => $items,
            'item_count' => $itemCount,
            'total' => (float) $quote->getGrandTotal(),
            'currency' => $quote->getQuoteCurrencyCode() ?? '',
        ];
    }

    private function buildCheckoutUrl(Quote $quote): ?string
    {
        if (!$quote->hasItems()) {
            return null;
        }

        try {
            $store = $this->storeManager->getStore($quote->getStoreId());
            return rtrim($store->getBaseUrl(), '/') . '/checkout/';
        } catch (\Exception $e) {
            return $this->urlBuilder->getUrl('checkout');
        }
    }

    /**
     * The base image, then the small image, then the thumbnail.
     *
     * A quote loaded on a later request loads only the product attributes of
     * Magento's `quote_item` group, which has small_image and thumbnail but
     * not image; only an item added in this request has its base image.
     */
    private function getProductImageUrl(Product $product): ?string
    {
        foreach (['image', 'small_image', 'thumbnail'] as $attribute) {
            $image = $product->getData($attribute);
            if (!is_string($image) || $image === '' || $image === 'no_selection') {
                continue;
            }
            try {
                $store = $this->storeManager->getStore();
                $baseUrl = $store->getBaseUrl(\Magento\Framework\UrlInterface::URL_TYPE_MEDIA);
                return $baseUrl . 'catalog/product' . $image;
            } catch (\Exception $e) {
                return null;
            }
        }
        return null;
    }

    /**
     * CSRF guard for the cart mutation endpoints, which identify the
     * customer purely by session cookie on an anonymous webapi resource.
     *
     * Double-submit token: the widget JS echoes the same-origin `form_key`
     * cookie in the X-Emporiqa-Form-Key header. A cross-origin page can
     * neither read nor set that cookie, and the custom header (like the
     * application/json content type, rejected first as defense in depth —
     * HTML forms can't send either) forces a CORS preflight that Magento
     * does not approve for foreign origins.
     *
     * @return array{success: false, error: string}|null Error payload, or null when the request is legitimate.
     */
    private function validateMutationRequest(): ?array
    {
        $contentType = (string) $this->request->getHeader('Content-Type');
        if (stripos($contentType, 'application/json') === false) {
            return ['success' => false, 'error' => 'Unsupported content type'];
        }

        $headerKey = (string) $this->request->getHeader('X-Emporiqa-Form-Key');
        $cookieKey = (string) $this->request->getCookie('form_key', '');

        if ($headerKey === '' || $cookieKey === '' || !hash_equals($cookieKey, $headerKey)) {
            return ['success' => false, 'error' => 'Invalid or missing CSRF token'];
        }

        return null;
    }

    private function getJsonBody(): array
    {
        $content = $this->request->getContent();
        if (!$content) {
            return [];
        }

        try {
            $data = json_decode($content, true, 512, JSON_THROW_ON_ERROR);
            return is_array($data) ? $data : [];
        } catch (\JsonException $e) {
            return [];
        }
    }

    /**
     * Extract numeric Magento entity ID from prefixed string (e.g. "product-42", "variation-42") or plain int.
     */
    private function extractEntityId(mixed $value): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }

        $str = (string) $value;

        if (is_numeric($str)) {
            return (int) $str;
        }

        if (preg_match('/^(?:product|variation)-(\d+)$/', $str, $matches)) {
            return (int) $matches[1];
        }

        return null;
    }

    private function forbidCaching(): void
    {
        $this->response?->setHeader('Cache-Control', 'no-store, private', true);
    }

    private function emptyCart(): array
    {
        return ['items' => [], 'item_count' => 0, 'total' => 0.0, 'currency' => ''];
    }
}
