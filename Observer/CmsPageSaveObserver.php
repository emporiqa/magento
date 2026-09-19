<?php

declare(strict_types=1);

namespace Emporiqa\ChatAssistant\Observer;

use Emporiqa\ChatAssistant\Model\Config;
use Emporiqa\ChatAssistant\Model\Queue\SyncPublisher;
use Emporiqa\ChatAssistant\Model\Sync\SyncMessage;
use Magento\Cms\Api\Data\PageInterface;
use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;
use Psr\Log\LoggerInterface;

/**
 * Queues a saved CMS page's ID for a live update. The consumer formats it,
 * or sends a delete when the page is inactive.
 */
class CmsPageSaveObserver implements ObserverInterface
{
    public function __construct(
        private Config $config,
        private SyncPublisher $syncPublisher,
        private LoggerInterface $logger,
    ) {}

    public function execute(Observer $observer): void
    {
        if (!$this->config->isEnabled() || !$this->config->isSyncPagesEnabled()) {
            return;
        }

        $page = $observer->getEvent()->getObject();
        if (!$page instanceof PageInterface || !$page->getId()) {
            return;
        }

        try {
            $isNew = $page->isObjectNew() || !$page->getOrigData('page_id');
            $this->syncPublisher->publishLive(SyncMessage::ENTITY_PAGES, [(int) $page->getId()], (bool) $isNew);
        } catch (\Throwable $e) {
            $this->logger->error('Emporiqa: Failed to process CMS page save', [
                'page_id' => $page->getId(),
                'error' => $e->getMessage(),
            ]);
        }
    }
}
