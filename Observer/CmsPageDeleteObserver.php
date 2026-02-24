<?php

declare(strict_types=1);

namespace Emporiqa\ChatAssistant\Observer;

use Emporiqa\ChatAssistant\Model\Config;
use Emporiqa\ChatAssistant\Model\PageFormatter;
use Emporiqa\ChatAssistant\Model\Queue\WebhookPublisher;
use Magento\Cms\Api\Data\PageInterface;
use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;
use Psr\Log\LoggerInterface;

class CmsPageDeleteObserver implements ObserverInterface
{
    public function __construct(
        private Config $config,
        private PageFormatter $pageFormatter,
        private WebhookPublisher $webhookPublisher,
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
            $events = $this->pageFormatter->formatForDeletion($page);
            if (!empty($events)) {
                $this->webhookPublisher->publish($events);
            }
        } catch (\Throwable $e) {
            $this->logger->error('Emporiqa: Failed to process CMS page delete', [
                'page_id' => $page->getId(),
                'error' => $e->getMessage(),
            ]);
        }
    }
}
