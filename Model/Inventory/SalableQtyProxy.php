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

    private ?object $subject = null;
    private bool $resolved = false;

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
