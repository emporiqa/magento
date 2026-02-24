<?php

declare(strict_types=1);

namespace Emporiqa\ChatAssistant\Observer;

use Emporiqa\ChatAssistant\Model\Config;
use Emporiqa\ChatAssistant\Model\ProductFormatter;
use Emporiqa\ChatAssistant\Model\Queue\WebhookPublisher;
use Magento\Catalog\Model\Product;
use Magento\Catalog\Model\Product\Attribute\Source\Status;
use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;
use Psr\Log\LoggerInterface;

class ProductSaveObserver implements ObserverInterface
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
            // Disabled products are treated as deletes
            if ((int) $product->getStatus() === Status::STATUS_DISABLED) {
                $events = $this->productFormatter->formatDisabledAsDelete($product);
            } else {
                $isNew = (bool) $product->isObjectNew();
                $events = $this->productFormatter->format($product, $isNew);
            }

            if (!empty($events)) {
                $this->webhookPublisher->publish($events);
            }
        } catch (\Throwable $e) {
            $this->logger->error('Emporiqa: Failed to process product save', [
                'product_id' => $product->getId(),
                'error' => $e->getMessage(),
            ]);
        }
    }
}
