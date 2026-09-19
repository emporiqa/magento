<?php

declare(strict_types=1);

namespace Emporiqa\ChatAssistant\Block\Adminhtml;

use Emporiqa\ChatAssistant\Model\Config;
use Emporiqa\ChatAssistant\Model\Source\ProductAttributes;
use Emporiqa\ChatAssistant\Model\Source\StoreViews;
use Emporiqa\ChatAssistant\Model\Sync\FullSyncService;
use Emporiqa\ChatAssistant\Model\Sync\RunTracker;
use Emporiqa\ChatAssistant\Model\Sync\SyncMessage;
use Magento\Backend\Block\Template;
use Magento\Backend\Block\Template\Context;
use Magento\Catalog\Model\Product\Attribute\Source\Status as ProductStatus;
use Magento\Catalog\Model\Product\Visibility;
use Magento\Catalog\Model\ResourceModel\Product\CollectionFactory as ProductCollectionFactory;
use Magento\Cms\Model\ResourceModel\Page\CollectionFactory as PageCollectionFactory;

class SyncDashboard extends Template
{
    /**
     * A queue with waiting messages and no consumer activity for this long
     * most likely has no consumer running (cron down or consumer crashed).
     */
    private const STUCK_AFTER_SECONDS = 300;

    public function __construct(
        Context $context,
        private Config $config,
        private ProductCollectionFactory $productCollectionFactory,
        private PageCollectionFactory $pageCollectionFactory,
        private RunTracker $runTracker,
        private FullSyncService $fullSyncService,
        private StoreViews $storeViewsSource,
        private ProductAttributes $productAttributesSource,
        array $data = [],
    ) {
        parent::__construct($context, $data);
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

    public function getConnectUrl(): string
    {
        return $this->getUrl('emporiqa/connect/initiate');
    }

    public function getWelcomeSaveUrl(): string
    {
        return $this->getUrl('emporiqa/welcome/save');
    }

    public function getLastConnectError(): string
    {
        return (string) $this->_scopeConfig->getValue('emporiqa/connect/last_error');
    }

    /**
     * @return array<int, array{value: int|string, label: string}>
     */
    public function getStoreViewOptions(): array
    {
        return $this->storeViewsSource->toOptionArray();
    }

    /**
     * @return array<int, array{value: string, label: string}>
     */
    public function getBrandAttributeOptions(): array
    {
        return $this->productAttributesSource->toOptionArray();
    }

    public function getSelectedBrandAttribute(): string
    {
        return $this->config->getBrandAttribute();
    }

    /**
     * @return int[]
     */
    public function getSelectedStoreViewIds(): array
    {
        return $this->config->getEnabledStoreViewIds();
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

    /**
     * Queue snapshot for the dashboard banners.
     *
     * A queue is `stuck` when its messages have been waiting for a while and
     * no consumer has touched that queue in that time; a large backlog that
     * is being worked through (e.g. a big full sync) is not stuck. Each queue
     * is judged on its own, so a dead live-update consumer can't hide behind
     * a busy full-sync one. `failed` counts messages that failed for good in
     * the last 24 hours.
     *
     * Returns zeros on any DB error so a transient outage never breaks the
     * dashboard.
     *
     * @return array{stuck: bool, stuck_consumers: string[], waiting: int, oldest_minutes: int|null, failed: int}
     */
    public function getQueueStatus(): array
    {
        $result = ['stuck' => false, 'stuck_consumers' => [], 'waiting' => 0, 'oldest_minutes' => null, 'failed' => 0];

        try {
            $health = $this->runTracker->getQueueHealth();
        } catch (\Throwable $e) {
            return $result;
        }

        $oldest = null;
        foreach ($health as $queue => $stats) {
            $result['failed'] += $stats['failed_recent'];
            $age = $stats['oldest_waiting_age'];
            $lastActivity = $stats['last_activity_age'];
            $stuck = $stats['waiting'] > 0
                && $age !== null
                && $age > self::STUCK_AFTER_SECONDS
                && ($lastActivity === null || $lastActivity > self::STUCK_AFTER_SECONDS);
            if (!$stuck) {
                continue;
            }
            $result['stuck'] = true;
            $result['stuck_consumers'][] = preg_replace('/\.queue$/', '.consumer', $queue);
            $result['waiting'] += $stats['waiting'];
            $oldest = max($oldest ?? 0, $age);
        }
        $result['oldest_minutes'] = $oldest !== null ? (int) floor($oldest / 60) : null;

        return $result;
    }

    /**
     * Current or last full sync of products and pages, so the dashboard can
     * pick up a sync that is still running after a reload.
     */
    public function getSyncStatusJson(): string
    {
        $statuses = [];
        foreach ([SyncMessage::ENTITY_PRODUCTS, SyncMessage::ENTITY_PAGES] as $entity) {
            try {
                $statuses[$entity] = $this->fullSyncService->getStatus($entity);
            } catch (\Throwable $e) {
                $statuses[$entity] = ['entity' => $entity, 'status' => 'idle'];
            }
        }

        return json_encode($statuses, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP | JSON_THROW_ON_ERROR);
    }
}
