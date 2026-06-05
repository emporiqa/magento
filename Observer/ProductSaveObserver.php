<?php

declare(strict_types=1);

namespace Emporiqa\ChatAssistant\Observer;

use Emporiqa\ChatAssistant\Model\Config;
use Emporiqa\ChatAssistant\Model\ProductFormatter;
use Emporiqa\ChatAssistant\Model\ProductSyncRegistry;
use Emporiqa\ChatAssistant\Model\Queue\WebhookPublisher;
use Magento\Catalog\Model\Product;
use Magento\Catalog\Model\Product\Attribute\Source\Status;
use Magento\ConfigurableProduct\Model\Product\Type\Configurable;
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
        private ProductSyncRegistry $syncRegistry,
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
            // Mark this product (and configurable children) as fully synced
            // this request so the lightweight stock path
            // (StockChangeObserver / SourceItemsSavePlugin), which fires when
            // the product save re-saves the stock item, does NOT also emit a
            // redundant product.availability event. The full event below
            // already carries current availability + stock.
            $this->markFullySynced($product);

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

    /**
     * Record the saved product — and, for configurables, its child variation
     * IDs — in the per-request registry so the lightweight stock path skips
     * them this request.
     */
    private function markFullySynced(Product $product): void
    {
        $this->syncRegistry->markFullySynced((int) $product->getId());

        if ($product->getTypeId() !== Configurable::TYPE_CODE) {
            return;
        }

        try {
            $children = $product->getTypeInstance()->getUsedProducts($product);
            foreach ($children as $child) {
                $this->syncRegistry->markFullySynced((int) $child->getId());
            }
        } catch (\Throwable $e) {
            // Best-effort: if children can't be loaded, the parent is still
            // marked, which covers the common case.
        }
    }
}
