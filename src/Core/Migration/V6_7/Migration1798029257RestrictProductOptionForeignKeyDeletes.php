<?php declare(strict_types=1);

namespace Shopware\Core\Migration\V6_7;

use Doctrine\DBAL\Connection;
use Shopware\Core\Content\Product\DataAbstractionLayer\ProductIndexer;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Migration\MigrationStep;
use Shopware\Core\Framework\Util\Database\TableHelper;

/**
 * Aligns the property option foreign key of `product_option` with the RestrictDelete flag defined on
 * PropertyGroupOptionDefinition::productOptions.
 *
 * @internal
 */
#[Package('inventory')]
class Migration1798029257RestrictProductOptionForeignKeyDeletes extends MigrationStep
{
    public function getCreationTimestamp(): int
    {
        return 1798029257;
    }

    public function update(Connection $connection): void
    {
        if (!$this->isDeleteRestricted($connection)) {
            // Two statements: MariaDB keeps a stale foreign key entry when one statement drops and re-adds the same name.
            $this->dropForeignKeyIfExists($connection, 'product_option', 'fk.product_option.property_group_option_id');
            $this->addForeignKey($connection);
        }

        // Runs after the foreign key exists, so no new orphan can appear anymore, and also when an interrupted run already added it.
        $this->deleteRowsWithMissingOption($connection);
    }

    private function isDeleteRestricted(Connection $connection): bool
    {
        return TableHelper::foreignKeyExists($connection, 'product_option', 'fk.product_option.property_group_option_id')
            && \in_array(TableHelper::getForeignKeyOfTable($connection, 'product_option', 'fk.product_option.property_group_option_id')->onDeleteAction, ['RESTRICT', 'NO ACTION'], true);
    }

    /**
     * With foreign key checks on, the database copies and locks the table, which can hold millions of rows, to validate it.
     */
    private function addForeignKey(Connection $connection): void
    {
        $foreignKeyChecks = $connection->fetchOne('SELECT @@FOREIGN_KEY_CHECKS');
        $connection->executeStatement('SET FOREIGN_KEY_CHECKS = 0');

        try {
            $this->executeDdlStatement($connection, <<<'SQL'
                ALTER TABLE `product_option`
                    ADD CONSTRAINT `fk.product_option.property_group_option_id` FOREIGN KEY (`property_group_option_id`)
                        REFERENCES `property_group_option` (`id`) ON DELETE RESTRICT ON UPDATE CASCADE,
                    ALGORITHM=INPLACE,
                    LOCK=NONE
                SQL);
        } finally {
            $connection->executeStatement('SET FOREIGN_KEY_CHECKS = ' . $foreignKeyChecks);
        }
    }

    /**
     * The previous ON DELETE CASCADE would have deleted these rows with their option.
     * Finds the missing options with a plain read first, because a DELETE with a join locks every row it reads.
     */
    private function deleteRowsWithMissingOption(Connection $connection): void
    {
        $missingOptionIds = $connection->fetchFirstColumn(
            'SELECT `used_option`.`id`
             FROM (SELECT DISTINCT `property_group_option_id` AS `id` FROM `product_option`) AS `used_option`
             LEFT JOIN `property_group_option` ON `property_group_option`.`id` = `used_option`.`id`
             WHERE `property_group_option`.`id` IS NULL'
        );

        if ($missingOptionIds === []) {
            return;
        }

        $this->registerIndexer($connection, 'product.indexer', [
            ProductIndexer::MANY_TO_MANY_ID_FIELD_UPDATER,
            ProductIndexer::VARIANT_LISTING_UPDATER,
        ]);

        foreach ($missingOptionIds as $optionId) {
            $connection->delete('product_option', ['property_group_option_id' => $optionId]);
        }
    }
}
