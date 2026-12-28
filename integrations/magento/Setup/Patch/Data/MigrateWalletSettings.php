<?php

declare(strict_types=1);

namespace Suawave\Payment\Setup\Patch\Data;

use Suawave\Payment\Core\WalletMigration;
use Magento\Framework\Setup\ModuleDataSetupInterface;
use Magento\Framework\Setup\Patch\DataPatchInterface;

class MigrateWalletSettings implements DataPatchInterface
{
    public function __construct(
        private readonly ModuleDataSetupInterface $setup
    ) {
    }

    public function apply()
    {
        $connection = $this->setup->getConnection();
        $table = $this->setup->getTable('core_config_data');
        $rows = $connection->fetchAll(
            $connection->select()
                ->from($table, ['scope', 'scope_id', 'path', 'value'])
                ->where('path IN (?)', WalletMigration::paths())
        );
        $storeWebsites = $connection->fetchPairs(
            $connection->select()->from($this->setup->getTable('store'), ['store_id', 'website_id'])
        );
        foreach (WalletMigration::plan($rows, $storeWebsites) as $row) {
            $connection->insert($table, $row);
        }
        return $this;
    }

    public static function getDependencies()
    {
        return [];
    }

    public function getAliases()
    {
        return [];
    }
}
