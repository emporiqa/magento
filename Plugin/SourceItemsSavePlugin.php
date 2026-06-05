<?php

declare(strict_types=1);

namespace Emporiqa\ChatAssistant\Plugin;

use Emporiqa\ChatAssistant\Model\StockSyncService;

/**
 * After-plugin for MSI SourceItemsSaveInterface.
 *
 * Emits a lightweight `product.availability` event when MSI source item
 * quantities change — covers admin Source management, REST API, CSV import,
 * and shipment source deductions. Only availability + qty is sent, not the
 * full product.
 *
 * Magento_InventoryApi is an optional dependency (declared in composer.json
 * "suggest"). The plugin is only active when the interface exists — stores
 * without MSI fall back to the cataloginventory_stock_item_save_after observer.
 */
class SourceItemsSavePlugin
{
    public function __construct(
        private StockSyncService $stockSyncService,
    ) {}

    /**
     * @param object $subject SourceItemsSaveInterface
     * @param void $result
     * @param array $sourceItems SourceItemInterface[]
     */
    public function afterExecute(object $subject, $result, array $sourceItems): void
    {
        $skus = [];
        foreach ($sourceItems as $sourceItem) {
            $sku = $sourceItem->getSku();
            if ($sku !== null && $sku !== '') {
                $skus[] = $sku;
            }
        }

        $this->stockSyncService->syncAvailabilityBySkus($skus);
    }
}
