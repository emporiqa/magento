<?php

declare(strict_types=1);

namespace Emporiqa\ChatAssistant\Model\Inventory;

use Magento\Framework\ObjectManagerInterface;

/**
 * Proxy for MSI's GetSalableQuantityDataBySku.
 *
 * MSI modules are optional — stores that removed Magento_InventorySalesAdminUi
 * would fail DI compilation if we injected the MSI class directly. This proxy
 * resolves the real service at runtime and gracefully returns an empty result
 * when MSI is not installed.
 */
class SalableQtyProxy
{
    private const MSI_CLASS = \Magento\InventorySalesAdminUi\Model\GetSalableQuantityDataBySku::class;
    private const STOCK_RESOLVER = \Magento\InventorySalesApi\Api\StockResolverInterface::class;

    private ?object $subject = null;
    private bool $resolved = false;

    /** @var array<string, int|null> Website code => stock ID */
    private array $stockIds = [];

    public function __construct(
        private ObjectManagerInterface $objectManager,
    ) {}

    public function execute(string $sku): array
    {
        $subject = $this->getSubject();
        if ($subject === null) {
            return [];
        }

        return $subject->execute($sku);
    }

    /**
     * The stock a website sells from, or null when Magento names none.
     */
    public function getWebsiteStockId(string $websiteCode): ?int
    {
        if (!array_key_exists($websiteCode, $this->stockIds)) {
            try {
                $stock = $this->objectManager->get(self::STOCK_RESOLVER)->execute('website', $websiteCode);
                $this->stockIds[$websiteCode] = (int) $stock->getStockId();
            } catch (\Throwable $e) {
                $this->stockIds[$websiteCode] = null;
            }
        }

        return $this->stockIds[$websiteCode];
    }

    private function getSubject(): ?object
    {
        if (!$this->resolved) {
            $this->resolved = true;
            if (class_exists(self::MSI_CLASS)) {
                $this->subject = $this->objectManager->get(self::MSI_CLASS);
            }
        }

        return $this->subject;
    }
}
