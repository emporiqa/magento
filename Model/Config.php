<?php

declare(strict_types=1);

namespace Emporiqa\ChatAssistant\Model;

use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Store\Model\StoreManagerInterface;

class Config
{
    private const XML_PATH_ENABLED = 'emporiqa/general/enabled';
    private const XML_PATH_STORE_ID = 'emporiqa/general/store_id';
    private const XML_PATH_WEBHOOK_URL = 'emporiqa/advanced/webhook_url';
    private const XML_PATH_WEBHOOK_SECRET = 'emporiqa/general/webhook_secret';
    private const XML_PATH_ENABLED_STORE_VIEWS = 'emporiqa/general/enabled_store_views';
    private const XML_PATH_SYNC_PRODUCTS = 'emporiqa/sync/sync_products';
    private const XML_PATH_SYNC_PAGES = 'emporiqa/sync/sync_pages';
    private const XML_PATH_BATCH_SIZE = 'emporiqa/advanced/batch_size';
    private const XML_PATH_CART_ENABLED = 'emporiqa/widget/cart_enabled';
    private const XML_PATH_ORDER_TRACKING_ENABLED = 'emporiqa/order_tracking/enabled';
    private const XML_PATH_ORDER_TRACKING_REQUIRE_EMAIL = 'emporiqa/order_tracking/require_email';
    private const XML_PATH_BRAND_ATTRIBUTE = 'emporiqa/sync/brand_attribute';

    public function __construct(
        private ScopeConfigInterface $scopeConfig,
        private StoreManagerInterface $storeManager,
    ) {}

    public function isEnabled(): bool
    {
        return $this->scopeConfig->isSetFlag(self::XML_PATH_ENABLED);
    }

    public function getStoreId(): string
    {
        return (string) $this->scopeConfig->getValue(self::XML_PATH_STORE_ID);
    }

    public function getWebhookUrl(): string
    {
        return (string) $this->scopeConfig->getValue(self::XML_PATH_WEBHOOK_URL);
    }

    public function getWebhookSecret(): string
    {
        return (string) $this->scopeConfig->getValue(self::XML_PATH_WEBHOOK_SECRET);
    }

    public function getEnabledStoreViewIds(): array
    {
        $value = (string) $this->scopeConfig->getValue(self::XML_PATH_ENABLED_STORE_VIEWS);
        if ($value === '') {
            return [];
        }
        return array_map('intval', explode(',', $value));
    }

    public function isSyncProductsEnabled(): bool
    {
        return $this->scopeConfig->isSetFlag(self::XML_PATH_SYNC_PRODUCTS);
    }

    public function isSyncPagesEnabled(): bool
    {
        return $this->scopeConfig->isSetFlag(self::XML_PATH_SYNC_PAGES);
    }

    public function getBatchSize(): int
    {
        $value = (int) $this->scopeConfig->getValue(self::XML_PATH_BATCH_SIZE);
        return max(1, min(500, $value ?: 50));
    }

    public function isCartEnabled(): bool
    {
        return $this->scopeConfig->isSetFlag(self::XML_PATH_CART_ENABLED);
    }

    public function isOrderTrackingEnabled(): bool
    {
        return $this->scopeConfig->isSetFlag(self::XML_PATH_ORDER_TRACKING_ENABLED);
    }

    public function isOrderTrackingEmailRequired(): bool
    {
        return $this->scopeConfig->isSetFlag(self::XML_PATH_ORDER_TRACKING_REQUIRE_EMAIL);
    }

    public function getBrandAttribute(): string
    {
        return (string) $this->scopeConfig->getValue(self::XML_PATH_BRAND_ATTRIBUTE);
    }

    public function getWebhookEndpoint(): string
    {
        return rtrim($this->getWebhookUrl(), '/') . '/' . $this->getStoreId() . '/';
    }

    /**
     * Get the locale code for a given store view ID.
     */
    public function getStoreLocale(int $storeId): string
    {
        return (string) $this->scopeConfig->getValue(
            'general/locale/code',
            \Magento\Store\Model\ScopeInterface::SCOPE_STORE,
            $storeId
        );
    }

    /**
     * Convert full locale (e.g. en_US) to hyphenated lowercase code (e.g. en-us).
     */
    public function getLanguageCode(int $storeId): string
    {
        $locale = $this->getStoreLocale($storeId);
        if (empty($locale)) {
            return 'en';
        }
        return strtolower(str_replace('_', '-', $locale));
    }

    /**
     * Derive channel from Magento website structure.
     * Always returns the Magento website code for the given store.
     */
    public function getChannel(int $storeId = 0): string
    {
        try {
            $store = $this->storeManager->getStore($storeId ?: null);
            return $store->getWebsite()->getCode();
        } catch (\Throwable $e) {
            return '';
        }
    }

    public function getWidgetBaseUrl(): string
    {
        $host = parse_url($this->getWebhookUrl(), PHP_URL_HOST) ?: 'emporiqa.com';
        return 'https://' . $host . '/chat/embed/';
    }
}
