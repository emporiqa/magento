<?php

declare(strict_types=1);

namespace Emporiqa\ChatAssistant\Controller\Adminhtml\Sync;

use Emporiqa\ChatAssistant\Model\ConnectService;
use Emporiqa\ChatAssistant\Model\ProductFormatter;
use Emporiqa\ChatAssistant\Model\StorefrontCheck;
use Emporiqa\ChatAssistant\Model\WebhookClient;
use Magento\Backend\App\Action;
use Magento\Backend\App\Action\Context;
use Magento\Catalog\Model\Product\Attribute\Source\Status;
use Magento\Catalog\Model\Product\Visibility;
use Magento\Catalog\Model\ResourceModel\Product\CollectionFactory as ProductCollectionFactory;
use Magento\ConfigurableProduct\Model\Product\Type\Configurable;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Controller\Result\JsonFactory;

class TestConnection extends Action implements HttpPostActionInterface
{
    public const ADMIN_RESOURCE = 'Emporiqa_ChatAssistant::sync';

    public function __construct(
        Context $context,
        private WebhookClient $webhookClient,
        private ProductFormatter $productFormatter,
        private ProductCollectionFactory $productCollectionFactory,
        private JsonFactory $jsonFactory,
        private ConnectService $connectService,
        private StorefrontCheck $storefrontCheck,
    ) {
        parent::__construct($context);
    }

    public function execute()
    {
        $product = $this->findTestProduct();

        // With no product yet the connection is still tested; only the
        // product data check waits for one.
        $events = $product === null
            ? WebhookClient::connectionProbeEvents()
            : $this->productFormatter->format($product);

        if ($product !== null && empty($events)) {
            return $this->jsonFactory->create()->setData([
                'success' => false,
                'error' => 'Product formatter returned no events for product ID ' . $product->getId() . '.',
            ]);
        }

        $result = $this->webhookClient->dryRun($events);
        if (!empty($result['success']) && is_array($result['dry_run'] ?? null)) {
            // A connected store learns here, without reconnecting, whether
            // Emporiqa offers ready-made rules and which are live.
            $this->connectService->storeRulesStatus($result['dry_run']);
        }
        $clockWarning = WebhookClient::clockWarning($result['clock_skew'] ?? null);
        if ($clockWarning !== null) {
            $result['clock_warning'] = $clockWarning;
        }
        try {
            $result['storefront_warnings'] = $this->storefrontCheck->warnings($this->storefrontCheck->run());
        } catch (\Throwable $e) {
            $result['storefront_warnings'] = [];
        }
        if ($product === null) {
            $result['notice'] = (string) __(
                // phpcs:ignore Generic.Files.LineLength.TooLong -- one literal, so the phrase collector finds it
                'There is no enabled, visible product yet, so only the connection was tested. Add a product, then run Test Connection again to check the product data.'
            );
        } else {
            $result['product_used'] = [
                'id' => (int) $product->getId(),
                'sku' => $product->getSku(),
                'name' => $product->getName(),
                'type' => $product->getTypeId(),
            ];
        }
        $result['events_sent'] = count($events);

        return $this->jsonFactory->create()->setData($result);
    }

    /**
     * Find a product to use for testing — prefer configurable, fall back to any visible product.
     */
    private function findTestProduct(): ?\Magento\Catalog\Model\Product
    {
        // Try configurable first
        $collection = $this->productCollectionFactory->create();
        $collection->addAttributeToSelect('*');
        $collection->addAttributeToFilter('status', Status::STATUS_ENABLED);
        $collection->addAttributeToFilter('visibility', ['neq' => Visibility::VISIBILITY_NOT_VISIBLE]);
        $collection->addAttributeToFilter('type_id', ['eq' => Configurable::TYPE_CODE]);
        $collection->setPageSize(1);
        $collection->setCurPage(1);

        /** @var \Magento\Catalog\Model\Product $product */
        $product = $collection->getFirstItem();
        if ($product->getId()) {
            return $product;
        }

        // Fall back to any visible product
        $collection = $this->productCollectionFactory->create();
        $collection->addAttributeToSelect('*');
        $collection->addAttributeToFilter('status', Status::STATUS_ENABLED);
        $collection->addAttributeToFilter('visibility', ['neq' => Visibility::VISIBILITY_NOT_VISIBLE]);
        $collection->setPageSize(1);
        $collection->setCurPage(1);

        /** @var \Magento\Catalog\Model\Product $product */
        $product = $collection->getFirstItem();
        return $product->getId() ? $product : null;
    }
}
