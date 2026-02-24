<?php

declare(strict_types=1);

namespace Emporiqa\ChatAssistant\Model;

use Emporiqa\ChatAssistant\Api\CartManagementInterface;
use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Catalog\Model\Product;
use Magento\Checkout\Model\Session as CheckoutSession;
use Magento\ConfigurableProduct\Model\ResourceModel\Product\Type\Configurable as ConfigurableTypeResource;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\UrlInterface;
use Magento\Quote\Api\CartRepositoryInterface;
use Magento\Quote\Model\Quote;
use Magento\Store\Model\StoreManagerInterface;
use Psr\Log\LoggerInterface;

class CartManagement implements CartManagementInterface
{
    public function __construct(
        private CheckoutSession $checkoutSession,
        private CartRepositoryInterface $cartRepository,
        private ProductRepositoryInterface $productRepository,
        private StoreManagerInterface $storeManager,
        private RequestInterface $request,
        private UrlInterface $urlBuilder,
        private LoggerInterface $logger,
        private ConfigurableTypeResource $configurableTypeResource,
    ) {}

    public function getCart(): array
    {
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
        $body = $this->getJsonBody();
        $items = $body['items'] ?? [];

        if (empty($items)) {
            return ['success' => false, 'error' => 'No items provided'];
        }

        try {
            $quote = $this->checkoutSession->getQuote();

            foreach ($items as $item) {
                $rawId = $item['variation_id'] ?? $item['product_id'] ?? null;
                $entityId = $this->extractEntityId($rawId);
                if ($entityId === null) {
                    continue;
                }

                $quantity = max(1, (int) ($item['quantity'] ?? 1));
                $this->addProductToQuote($quote, $entityId, $quantity);
            }

            $quote->collectTotals();
            $this->cartRepository->save($quote);

            return [
                'success' => true,
                'checkoutUrl' => $this->buildCheckoutUrl($quote),
                'cart' => $this->formatCart($quote),
            ];
        } catch (\Magento\Framework\Exception\LocalizedException $e) {
            $this->logger->error('Emporiqa cart add failed: ' . $e->getMessage(), [
                'exception' => $e,
            ]);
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
        $body = $this->getJsonBody();
        $variationId = $this->extractEntityId($body['variation_id'] ?? null);
        $quantity = $body['quantity'] ?? null;

        if ($variationId === null || $quantity === null) {
            return ['success' => false, 'error' => 'Missing or invalid variation_id or quantity'];
        }

        try {
            $quote = $this->checkoutSession->getQuote();
            $quoteItem = $this->findQuoteItemByProductId($quote, $variationId);

            if (!$quoteItem) {
                return ['success' => false, 'error' => 'Item not found in cart'];
            }

            $newQty = max(1, (int) $quantity);
            $quoteItem->setQty($newQty);
            $quote->collectTotals();
            $this->cartRepository->save($quote);

            return [
                'success' => true,
                'checkoutUrl' => $this->buildCheckoutUrl($quote),
                'cart' => $this->formatCart($quote),
            ];
        } catch (\Magento\Framework\Exception\LocalizedException $e) {
            $this->logger->error('Emporiqa cart update failed: ' . $e->getMessage(), [
                'exception' => $e,
            ]);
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
        $body = $this->getJsonBody();
        $variationId = $this->extractEntityId($body['variation_id'] ?? null);

        if ($variationId === null) {
            return ['success' => false, 'error' => 'Missing or invalid variation_id'];
        }

        try {
            $quote = $this->checkoutSession->getQuote();
            $quoteItem = $this->findQuoteItemByProductId($quote, $variationId);

            if (!$quoteItem) {
                return ['success' => false, 'error' => 'Item not found in cart'];
            }

            $quote->removeItem($quoteItem->getId());
            $quote->collectTotals();
            $this->cartRepository->save($quote);

            return [
                'success' => true,
                'checkoutUrl' => $this->buildCheckoutUrl($quote),
                'cart' => $this->formatCart($quote),
            ];
        } catch (\Magento\Framework\Exception\LocalizedException $e) {
            $this->logger->error('Emporiqa cart remove failed: ' . $e->getMessage(), [
                'exception' => $e,
            ]);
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
        try {
            $quote = $this->checkoutSession->getQuote();

            foreach ($quote->getAllVisibleItems() as $item) {
                $quote->removeItem($item->getId());
            }

            $quote->collectTotals();
            $this->cartRepository->save($quote);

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
     */
    private function addProductToQuote(Quote $quote, int $productId, int $quantity): void
    {
        $storeId = (int) $this->storeManager->getStore()->getId();
        $product = $this->productRepository->getById($productId, false, $storeId);

        $parentIds = $this->getConfigurableParentIds($productId);

        if (!empty($parentIds)) {
            $parentProduct = $this->productRepository->getById((int) $parentIds[0], false, $storeId);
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

    private function getConfigurableParentIds(int $childId): array
    {
        return $this->configurableTypeResource->getParentIdsByChild($childId);
    }

    private function findQuoteItemByProductId(Quote $quote, int $productId): ?\Magento\Quote\Model\Quote\Item
    {
        foreach ($quote->getAllVisibleItems() as $item) {
            // Check the simple product (for configurable children, check the child)
            if ((int) $item->getProductId() === $productId) {
                return $item;
            }

            // For configurable items, check child simple products
            $children = $item->getChildren();
            if ($children) {
                foreach ($children as $child) {
                    if ((int) $child->getProductId() === $productId) {
                        return $item;
                    }
                }
            }
        }

        return null;
    }

    private function formatCart(Quote $quote): array
    {
        $items = [];
        $itemCount = 0;

        foreach ($quote->getAllVisibleItems() as $quoteItem) {
            $product = $quoteItem->getProduct();
            $qty = (int) $quoteItem->getQty();

            $imageUrl = null;
            if ($product) {
                $imageUrl = $this->getProductImageUrl($product);
            }

            $childProductId = $quoteItem->getProductId();
            $children = $quoteItem->getChildren();
            if ($children) {
                foreach ($children as $child) {
                    $childProductId = $child->getProductId();
                    break;
                }
            }

            $items[] = [
                'product_id' => 'product-' . $quoteItem->getProductId(),
                'variation_id' => 'variation-' . $childProductId,
                'name' => $quoteItem->getName(),
                'quantity' => $qty,
                'unit_price' => (float) $quoteItem->getPrice(),
                'image_url' => $imageUrl,
                'product_url' => $product ? $product->getProductUrl() : null,
            ];

            $itemCount += $qty;
        }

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

    private function getProductImageUrl(Product $product): ?string
    {
        $image = $product->getImage();
        if ($image && $image !== 'no_selection') {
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

    private function emptyCart(): array
    {
        return ['items' => [], 'item_count' => 0, 'total' => 0.0, 'currency' => ''];
    }
}
