<?php

declare(strict_types=1);

namespace Emporiqa\ChatAssistant\Setup;

use Magento\Framework\Setup\ModuleContextInterface;
use Magento\Framework\Setup\SchemaSetupInterface;
use Magento\Framework\Setup\UninstallInterface;

class Uninstall implements UninstallInterface
{
    public function uninstall(SchemaSetupInterface $setup, ModuleContextInterface $context): void
    {
        $setup->startSetup();
        $connection = $setup->getConnection();

        // Remove order attributes added by AddOrderAttributes patch
        $salesOrderTable = $setup->getTable('sales_order');
        foreach (['emporiqa_session_id', 'emporiqa_order_tracked'] as $column) {
            if ($connection->tableColumnExists($salesOrderTable, $column)) {
                $connection->dropColumn($salesOrderTable, $column);
            }
        }

        // Remove EAV attribute entries scoped to the order entity type
        $eavTable = $setup->getTable('eav_attribute');
        $entityTypeTable = $setup->getTable('eav_entity_type');

        $entityTypeId = $connection->fetchOne(
            $connection->select()
                ->from($entityTypeTable, ['entity_type_id'])
                ->where('entity_type_code = ?', 'order')
        );

        if ($entityTypeId) {
            $connection->delete($eavTable, [
                'attribute_code IN (?)' => ['emporiqa_session_id', 'emporiqa_order_tracked'],
                'entity_type_id = ?' => (int) $entityTypeId,
            ]);
        }

        // Remove module config
        $connection->delete(
            $setup->getTable('core_config_data'),
            ['path LIKE ?' => 'emporiqa/%']
        );

        // Otherwise a later install skips the patches and adds no order columns
        $connection->delete(
            $setup->getTable('patch_list'),
            ['patch_name LIKE ?' => 'Emporiqa%ChatAssistant%']
        );

        // Module flags: rules status, delta-sync checkpoint, special price day
        $connection->delete($setup->getTable('flag'), ['flag_code LIKE ?' => 'emporiqa\\_%']);

        // The module's own tables (etc/db_schema.xml): connect nonces,
        // remembered action answers and rate counters.
        foreach (['emporiqa_connect_nonce', 'emporiqa_action_request', 'emporiqa_action_rate'] as $table) {
            if ($connection->isTableExists($setup->getTable($table))) {
                $connection->dropTable($setup->getTable($table));
            }
        }

        $setup->endSetup();
    }
}
