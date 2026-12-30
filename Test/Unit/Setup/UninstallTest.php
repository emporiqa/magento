<?php

declare(strict_types=1);

namespace Emporiqa\ChatAssistant\Test\Unit\Setup;

use Emporiqa\ChatAssistant\Setup\Patch\Data\AddOrderAttributes;
use Emporiqa\ChatAssistant\Setup\Patch\Data\DefaultEnabledStoreViews;
use Emporiqa\ChatAssistant\Setup\Patch\Data\RemoveLegacyOrderTracking;
use Emporiqa\ChatAssistant\Setup\Uninstall;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use Magento\Framework\Setup\ModuleContextInterface;
use Magento\Framework\Setup\SchemaSetupInterface;
use PHPUnit\Framework\TestCase;

class UninstallTest extends TestCase
{
    /**
     * Magento never runs a data patch it finds in patch_list again: with the
     * module's rows left there, a later install would get no order columns, and
     * orders from the chat would not be reported.
     */
    public function testForgetsItsDataPatchesSoALaterInstallRunsThemAgain(): void
    {
        $select = $this->createMock(Select::class);
        $select->method('from')->willReturnSelf();
        $select->method('where')->willReturnSelf();
        $connection = $this->createMock(AdapterInterface::class);
        $connection->method('select')->willReturn($select);
        $deleted = [];
        $connection->method('delete')->willReturnCallback(function ($table, $where) use (&$deleted): int {
            $deleted[$table] = $where;
            return 1;
        });
        $setup = $this->createMock(SchemaSetupInterface::class);
        $setup->method('getConnection')->willReturn($connection);
        $setup->method('getTable')->willReturnCallback(fn (string $table) => 'mage_' . $table);

        (new Uninstall())->uninstall($setup, $this->createMock(ModuleContextInterface::class));

        $this->assertArrayHasKey('mage_patch_list', $deleted);
        $this->assertSame(['patch_name LIKE ?'], array_keys($deleted['mage_patch_list']));
        $like = '/^' . str_replace('%', '.*', $deleted['mage_patch_list']['patch_name LIKE ?']) . '$/';
        foreach ([AddOrderAttributes::class, DefaultEnabledStoreViews::class, RemoveLegacyOrderTracking::class] as $patch) {
            $this->assertMatchesRegularExpression($like, $patch);
        }
        $this->assertDoesNotMatchRegularExpression($like, 'Magento\Sales\Setup\Patch\Data\InstallOrderStatusesAndInitialSalesConfig');
    }
}
