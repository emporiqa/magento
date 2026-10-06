<?php

declare(strict_types=1);

namespace Emporiqa\ChatAssistant\Test\Unit\Setup;

use Emporiqa\ChatAssistant\Setup\Patch\Data\RemoveLegacyOrderTracking;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\Setup\ModuleDataSetupInterface;
use PHPUnit\Framework\TestCase;

class RemoveLegacyOrderTrackingTest extends TestCase
{
    /**
     * Every setting of the removed endpoint goes, in every scope (no scope
     * condition), and nothing else: the current Emporiqa settings stay.
     */
    public function testDeletesOnlyTheOldOrderTrackingSettings(): void
    {
        $connection = $this->createMock(AdapterInterface::class);
        $setup = $this->createMock(ModuleDataSetupInterface::class);
        $setup->method('getConnection')->willReturn($connection);
        $setup->method('getTable')->with('core_config_data')->willReturn('core_config_data');

        $connection->expects($this->once())->method('delete')->with(
            'core_config_data',
            ['path IN (?)' => [
                'emporiqa/general/order_tracking_url',
                'emporiqa/order_tracking/enabled',
                'emporiqa/order_tracking/require_email',
                'emporiqa/order_tracking/order_tracking_url',
            ]]
        );

        (new RemoveLegacyOrderTracking($setup))->apply();
    }
}
