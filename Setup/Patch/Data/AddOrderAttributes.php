<?php

declare(strict_types=1);

namespace Emporiqa\ChatAssistant\Setup\Patch\Data;

use Magento\Framework\Setup\ModuleDataSetupInterface;
use Magento\Framework\Setup\Patch\DataPatchInterface;
use Magento\Framework\Setup\Patch\NonTransactionableInterface;
use Magento\Sales\Setup\SalesSetupFactory;

class AddOrderAttributes implements DataPatchInterface, NonTransactionableInterface
{
    public function __construct(
        private ModuleDataSetupInterface $moduleDataSetup,
        private SalesSetupFactory $salesSetupFactory,
    ) {}

    public function apply(): self
    {
        $this->moduleDataSetup->getConnection()->startSetup();

        $salesSetup = $this->salesSetupFactory->create(['setup' => $this->moduleDataSetup]);

        $salesSetup->addAttribute(
            'order',
            'emporiqa_session_id',
            [
                'type' => 'varchar',
                'length' => 128,
                'visible' => false,
                'required' => false,
                'grid' => false,
            ]
        );

        $salesSetup->addAttribute(
            'order',
            'emporiqa_order_tracked',
            [
                'type' => 'smallint',
                'visible' => false,
                'required' => false,
                'default' => 0,
                'grid' => false,
            ]
        );

        $this->moduleDataSetup->getConnection()->endSetup();

        return $this;
    }

    public static function getDependencies(): array
    {
        return [];
    }

    public function getAliases(): array
    {
        return [];
    }
}
