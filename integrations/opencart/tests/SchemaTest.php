<?php

declare(strict_types=1);

namespace Suawave\Tests;

use Suawave\Schema;
use PHPUnit\Framework\TestCase;

final class SchemaTest extends TestCase
{
    public function testUpgradeAddsTheExpiryColumnsAndIndexToAnExistingTable(): void
    {
        $db = new FakeDb();

        (new Schema($db, 'oc_'))->upgrade();

        $alters = array_values(array_filter($db->queries, static fn (string $sql): bool => str_starts_with($sql, 'ALTER TABLE')));
        $this->assertSame([
            'ALTER TABLE `oc_suawave_payment` ADD COLUMN `deposit_states` MEDIUMTEXT NULL',
            'ALTER TABLE `oc_suawave_payment` ADD COLUMN `expires_at` INT UNSIGNED NULL DEFAULT NULL',
            'ALTER TABLE `oc_suawave_payment` ADD COLUMN `expiry_noted_at` INT UNSIGNED NULL DEFAULT NULL',
            'ALTER TABLE `oc_suawave_payment` ADD COLUMN `quote` VARCHAR(64) NOT NULL DEFAULT ""',
            'ALTER TABLE `oc_suawave_payment` ADD COLUMN `callback_origin` VARCHAR(255) NOT NULL DEFAULT ""',
            'ALTER TABLE `oc_suawave_payment` ADD KEY `expires_at` (`expires_at`)',
        ], $alters);
        $this->assertStringStartsWith('CREATE TABLE IF NOT EXISTS `oc_suawave_key`', $db->queries[0]);
        $updates = array_values(array_filter($db->queries, static fn (string $sql): bool => str_starts_with($sql, 'UPDATE')));
        $this->assertSame(['UPDATE `oc_suawave_payment` SET `callback_origin` = TRIM(TRAILING "/" FROM IFNULL((SELECT `value` FROM `oc_setting` WHERE `store_id` = 0 AND `code` = "payment_suawave" AND `key` = "payment_suawave_external_origin" LIMIT 1), "")) WHERE `callback_origin` = ""'], $updates);
        foreach (array_diff(array_slice($db->queries, 1), $alters, $updates) as $check) {
            $this->assertStringContainsString('`information_schema`', $check);
            $this->assertStringContainsString('`TABLE_SCHEMA` = DATABASE()', $check);
            $this->assertStringContainsString('`TABLE_NAME` = "oc_suawave_payment"', $check);
        }
    }

    public function testUpgradeIsANoOpWhenEverythingExists(): void
    {
        $db = new FakeDb();
        $db->found = ['deposit_states', 'expires_at', 'expiry_noted_at', 'quote', 'callback_origin'];

        (new Schema($db, 'oc_'))->upgrade();

        $this->assertCount(7, $db->queries);
        $this->assertSame([], array_filter($db->queries, static fn (string $sql): bool => str_starts_with($sql, 'ALTER TABLE')));
    }

    public function testUpgradeAddsOnlyWhatIsMissing(): void
    {
        $db = new FakeDb();
        $db->found = ['deposit_states', 'expires_at', 'quote', 'callback_origin'];

        (new Schema($db, 'oc_'))->upgrade();

        $alters = array_values(array_filter($db->queries, static fn (string $sql): bool => str_starts_with($sql, 'ALTER TABLE')));
        $this->assertSame(['ALTER TABLE `oc_suawave_payment` ADD COLUMN `expiry_noted_at` INT UNSIGNED NULL DEFAULT NULL'], $alters);
    }

    public function testInstallCreatesBothTablesWithTheNewColumnsAndThenChecksThem(): void
    {
        $db = new FakeDb();
        $db->found = ['deposit_states', 'expires_at', 'expiry_noted_at', 'quote', 'callback_origin'];

        (new Schema($db, 'oc_'))->install();

        $this->assertStringStartsWith('CREATE TABLE IF NOT EXISTS `oc_suawave_payment`', $db->queries[0]);
        $this->assertStringContainsString('`expires_at` INT UNSIGNED NULL DEFAULT NULL', $db->queries[0]);
        $this->assertStringContainsString('`expiry_noted_at` INT UNSIGNED NULL DEFAULT NULL', $db->queries[0]);
        $this->assertStringContainsString('`quote` VARCHAR(64) NOT NULL DEFAULT ""', $db->queries[0]);
        $this->assertStringContainsString('`deposit_states` MEDIUMTEXT NULL', $db->queries[0]);
        $this->assertStringContainsString('ENGINE=InnoDB', $db->queries[0]);
        $this->assertStringStartsWith('CREATE TABLE IF NOT EXISTS `oc_suawave_event`', $db->queries[1]);
        $this->assertStringStartsWith('CREATE TABLE IF NOT EXISTS `oc_suawave_key`', $db->queries[2]);
        $this->assertStringContainsString('`callback_origin` VARCHAR(255) NOT NULL DEFAULT ""', $db->queries[0]);
        $this->assertCount(9, $db->queries);
    }

    public function testEnsureCurrentUpgradesALegacyInstallOnceAndRecordsTheVersion(): void
    {
        $db = new FakeDb();

        $this->assertTrue((new Schema($db, 'oc_'))->ensureCurrent(null));

        $this->assertStringStartsWith('CREATE TABLE IF NOT EXISTS `oc_suawave_payment`', $db->queries[0]);
        $this->assertContains('CREATE TABLE IF NOT EXISTS `oc_suawave_key` (`name` VARCHAR(32) NOT NULL, `value` TEXT NOT NULL, PRIMARY KEY (`name`)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin', $db->queries);
        $this->assertContains('ALTER TABLE `oc_suawave_payment` ADD COLUMN `quote` VARCHAR(64) NOT NULL DEFAULT ""', $db->queries);
        $this->assertSame([
            'DELETE FROM `oc_setting` WHERE `store_id` = 0 AND `code` = "payment_suawave" AND `key` = "payment_suawave_schema"',
            'INSERT INTO `oc_setting` SET `store_id` = 0, `code` = "payment_suawave", `key` = "payment_suawave_schema", `value` = "3", `serialized` = 0',
        ], array_slice($db->queries, -2));
    }

    public function testEnsureCurrentDoesNothingOnceTheVersionIsRecorded(): void
    {
        $db = new FakeDb();

        $this->assertFalse((new Schema($db, 'oc_'))->ensureCurrent(Schema::VERSION));
        $this->assertSame([], $db->queries);
        $this->assertTrue((new Schema($db, 'oc_'))->ensureCurrent('1.0.1'));
        $this->assertNotSame([], $db->queries);
    }

    public function testCatalogEntryPointsAndTheAdminPagesRunTheSchemaCheck(): void
    {
        $base = dirname(__DIR__) . '/upload/extension/suawave/';
        $catalog = (string) file_get_contents($base . 'catalog/controller/payment/suawave.php');
        foreach (['index', 'confirm', 'status', 'callback'] as $method) {
            $body = substr($catalog, strpos($catalog, 'public function ' . $method . '()'));
            $body = substr($body, 0, strpos($body, "\n    }\n"));
            $this->assertStringContainsString('$this->ensureSchema()', $body, $method);
        }
        $admin = (string) file_get_contents($base . 'admin/controller/payment/suawave.php');
        foreach (['index', 'order'] as $method) {
            $body = substr($admin, strpos($admin, 'public function ' . $method . '()'));
            $body = substr($body, 0, strpos($body, "\n    }\n"));
            $this->assertStringContainsString('$this->ensureSchema();', $body, $method);
        }
    }

    public function testAdminInstallAndSettingsSaveRunTheSchemaRoutine(): void
    {
        $base = dirname(__DIR__) . '/upload/extension/suawave/admin/';
        $model = (string) file_get_contents($base . 'model/payment/suawave.php');
        $controller = (string) file_get_contents($base . 'controller/payment/suawave.php');

        $this->assertStringContainsString('(new Schema($this->db, DB_PREFIX))->install();', $model);
        $save = substr($controller, strpos($controller, 'public function save()'));
        $save = substr($save, 0, strpos($save, 'public function install()'));
        $this->assertStringContainsString('$this->model_extension_suawave_payment_suawave->install();', $save);
    }
}
