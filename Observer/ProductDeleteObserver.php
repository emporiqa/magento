<?php

declare(strict_types=1);

namespace Emporiqa\ChatAssistant\Observer;

use Emporiqa\ChatAssistant\Model\Config;
use Emporiqa\ChatAssistant\Model\ProductFormatter;
use Emporiqa\ChatAssistant\Model\Queue\WebhookPublisher;
use Magento\Catalog\Model\Product;
use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;
use Psr\Log\LoggerInterface;

class ProductDeleteObserver implements ObserverInterface
{
    public function __construct(
        private Config $config,
        private ProductFormatter $productFormatter,
        private WebhookPublisher $webhookPublisher,
        private LoggerInterface $logger,
    ) {}

    public function execute(Observer $observer): void
    {
        if (!$this->config->isEnabled() || !$this->config->isSyncProductsEnabled()) {
            return;
        }

        /** @var Product $product */
        $product = $observer->getEvent()->getProduct();
        if (!$product || !$product->getId()) {
            return;
        }

        try {
            $events = $this->productFormatter->formatForDeletion($product);
            if (!empty($events)) {
                $this->webhookPublisher->publish($events);
            }
        } catch (\Throwable $e) {
            $this->logger->error('Emporiqa: Failed to process product delete', [
                'product_id' => $product->getId(),
                'error' => $e->getMessage(),
            ]);
        }
    }
}
