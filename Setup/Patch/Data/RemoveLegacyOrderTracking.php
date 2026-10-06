<?php

declare(strict_types=1);

namespace Emporiqa\ChatAssistant\Setup\Patch\Data;

use Magento\Framework\Setup\ModuleDataSetupInterface;
use Magento\Framework\Setup\Patch\DataPatchInterface;

/**
 * Deletes the settings of the older order tracking endpoint
 * (/rest/V1/emporiqa/order/tracking), removed in 1.4.1: the Order Tracking
 * URL field of 1.0.2 to 1.4.0 and the order_tracking group of 1.0.0/1.0.1.
 * Every scope, since an old config save could leave a row anywhere.
 */
class RemoveLegacyOrderTracking implements DataPatchInterface
{
    public const PATHS = [
        'emporiqa/general/order_tracking_url',
        'emporiqa/order_tracking/enabled',
        'emporiqa/order_tracking/require_email',
        'emporiqa/order_tracking/order_tracking_url',
    ];

    public function __construct(
        private ModuleDataSetupInterface $moduleDataSetup,
    ) {}

    public function apply(): self
    {
        $connection = $this->moduleDataSetup->getConnection();
        $connection->delete(
            $this->moduleDataSetup->getTable('core_config_data'),
            ['path IN (?)' => self::PATHS]
        );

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
