<?php

declare(strict_types=1);

namespace Emporiqa\ChatAssistant\Block\Adminhtml;

use Emporiqa\ChatAssistant\Model\Config;
use Magento\Backend\Block\Template;
use Magento\Backend\Block\Template\Context;
use Magento\Catalog\Model\Product\Attribute\Source\Status as ProductStatus;
use Magento\Catalog\Model\Product\Visibility;
use Magento\Catalog\Model\ResourceModel\Product\CollectionFactory as ProductCollectionFactory;
use Magento\Cms\Model\ResourceModel\Page\CollectionFactory as PageCollectionFactory;

class SyncDashboard extends Template
{
    public function __construct(
        Context $context,
        private Config $config,
        private ProductCollectionFactory $productCollectionFactory,
        private PageCollectionFactory $pageCollectionFactory,
        array $data = [],
    ) {
        parent::__construct($context, $data);
    }

    public function getEnabledStoreViewsJson(): string
    {
        $storeViews = [];
        foreach ($this->config->getEnabledStoreViewIds() as $storeId) {
            $storeViews[] = [
                'id' => $storeId,
                'language' => $this->config->getLanguageCode($storeId),
            ];
        }

        return json_encode($storeViews, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP | JSON_THROW_ON_ERROR);
    }

    public function getProductCount(): int
    {
        $collection = $this->productCollectionFactory->create();
        $collection->addAttributeToFilter('status', ProductStatus::STATUS_ENABLED);
        $collection->addAttributeToFilter('visibility', [
            'in' => [
                Visibility::VISIBILITY_IN_CATALOG,
                Visibility::VISIBILITY_IN_SEARCH,
                Visibility::VISIBILITY_BOTH,
            ],
        ]);
        return $collection->getSize();
    }

    public function getPageCount(): int
    {
        $collection = $this->pageCollectionFactory->create();
        $collection->addFieldToFilter('is_active', 1);
        return $collection->getSize();
    }

    public function isConfigured(): bool
    {
        return $this->config->getStoreId() !== '' && $this->config->getWebhookSecret() !== '';
    }

    public function getConfigUrl(): string
    {
        return $this->getUrl('adminhtml/system_config/edit', ['section' => 'emporiqa']);
    }

    public function getStoreViewSummary(): string
    {
        $storeViewIds = $this->config->getEnabledStoreViewIds();
        $count = count($storeViewIds);

        if ($count === 0) {
            return 'No store views enabled';
        }

        $languages = [];
        foreach ($storeViewIds as $storeId) {
            $languages[] = strtoupper($this->config->getLanguageCode($storeId));
        }

        return $count . ' store view(s) (' . implode(', ', $languages) . ')';
    }

    public function isSyncProductsEnabled(): bool
    {
        return $this->config->isSyncProductsEnabled();
    }

    public function isSyncPagesEnabled(): bool
    {
        return $this->config->isSyncPagesEnabled();
    }
}
