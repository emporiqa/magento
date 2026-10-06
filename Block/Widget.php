<?php

declare(strict_types=1);

namespace Emporiqa\ChatAssistant\Block;

use Emporiqa\ChatAssistant\Model\Config;
use Magento\Framework\DataObject\IdentityInterface;
use Magento\Framework\View\Element\Template;
use Magento\Framework\View\Element\Template\Context;

class Widget extends Template implements IdentityInterface
{
    private const CACHE_TAG = 'emporiqa_widget';

    public function __construct(
        Context $context,
        private Config $config,
        array $data = [],
    ) {
        parent::__construct($context, $data);
    }

    protected function _construct(): void
    {
        parent::_construct();
        $this->setData('cache_lifetime', 3600);
        $this->addData([
            'cache_tags' => [self::CACHE_TAG],
        ]);
    }

    /**
     * @return string[]
     */
    public function getIdentities(): array
    {
        return [self::CACHE_TAG . '_' . $this->_storeManager->getStore()->getId()];
    }

    /**
     * @return string[]
     */
    public function getCacheKeyInfo(): array
    {
        return [
            self::CACHE_TAG,
            (string) $this->_storeManager->getStore()->getId(),
            $this->_storeManager->getStore()->getCurrentCurrencyCode(),
        ];
    }

    public function isEnabled(): bool
    {
        if (!$this->config->isEnabled()) {
            return false;
        }

        $currentStoreId = (int) $this->_storeManager->getStore()->getId();
        return in_array($currentStoreId, $this->config->getEnabledStoreViewIds(), true);
    }

    public function getStoreId(): string
    {
        return $this->config->getStoreId();
    }

    public function getWidgetBaseUrl(): string
    {
        return $this->config->getWidgetBaseUrl();
    }

    public function getCartApiBaseUrl(): string
    {
        return $this->getStoreRestBaseUrl() . '/V1/emporiqa/cart';
    }

    /**
     * Build store-scoped REST base URL: {web_base}/rest/{store_code}
     */
    private function getStoreRestBaseUrl(): string
    {
        $store = $this->_storeManager->getStore();
        $webUrl = rtrim($store->getBaseUrl(\Magento\Framework\UrlInterface::URL_TYPE_WEB), '/');
        return $webUrl . '/rest/' . $store->getCode();
    }

    public function getLanguage(): string
    {
        return $this->config->getLanguageCode(
            (int) $this->_storeManager->getStore()->getId()
        );
    }

    public function getCurrency(): string
    {
        return $this->_storeManager->getStore()->getCurrentCurrencyCode();
    }

    public function getChannel(): string
    {
        return $this->config->getChannel(
            (int) $this->_storeManager->getStore()->getId()
        );
    }

    public function getWidgetConfigJson(): string
    {
        $config = [
            'storeId' => $this->getStoreId(),
            'widgetBaseUrl' => $this->getWidgetBaseUrl(),
            'cartApiBaseUrl' => $this->getCartApiBaseUrl(),
            'language' => $this->getLanguage(),
            'currency' => $this->getCurrency(),
            'channel' => $this->getChannel(),
            // Fetched only when a signed-in shopper opens the chat.
            'tokenUrl' => $this->getUrl('emporiqa/token', ['_secure' => true, '_nosid' => true]),
        ];

        return json_encode(
            $config,
            JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP | JSON_THROW_ON_ERROR
        );
    }
}
