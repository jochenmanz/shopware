<?php declare(strict_types=1);

namespace Shopware\Core\Migration\V6_7;

use Doctrine\DBAL\Connection;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Migration\MigrationStep;
use Shopware\Core\Framework\Util\Database\TableHelper;

/**
 * Aligns the rule foreign keys of the promotion mapping tables with the RestrictDelete flags defined on RuleDefinition.
 *
 * @internal
 */
#[Package('checkout')]
class Migration1798029246RestrictPromotionRuleForeignKeyDeletes extends MigrationStep
{
    private const TABLES = [
        'promotion_persona_rule',
        'promotion_order_rule',
        'promotion_cart_rule',
        'promotion_discount_rule',
        'promotion_setgroup_rule',
    ];

    public function getCreationTimestamp(): int
    {
        return 1798029246;
    }

    public function update(Connection $connection): void
    {
        foreach (self::TABLES as $table) {
            $foreignKey = 'fk.' . $table . '.rule_id';

            if ($this->isDeleteRestricted($connection, $table, $foreignKey)) {
                continue;
            }

            // Two statements: MariaDB keeps a stale foreign key entry when one statement drops and re-adds the same name.
            $this->dropForeignKeyIfExists($connection, $table, $foreignKey);

            // Such rows would block adding the foreign key. The previous ON DELETE CASCADE would have deleted them with their rule.
            $connection->executeStatement(\sprintf(
                'DELETE `%1$s` FROM `%1$s`
                 LEFT JOIN `rule` ON `rule`.`id` = `%1$s`.`rule_id`
                 WHERE `rule`.`id` IS NULL',
                $table
            ));

            $connection->executeStatement(\sprintf(
                'ALTER TABLE `%s`
                    ADD CONSTRAINT `%s` FOREIGN KEY (`rule_id`)
                        REFERENCES `rule` (`id`) ON DELETE RESTRICT',
                $table,
                $foreignKey
            ));
        }
    }

    /**
     * @param non-empty-string $table
     */
    private function isDeleteRestricted(Connection $connection, string $table, string $foreignKey): bool
    {
        return TableHelper::foreignKeyExists($connection, $table, $foreignKey)
            && \in_array(TableHelper::getForeignKeyOfTable($connection, $table, $foreignKey)->onDeleteAction, ['RESTRICT', 'NO ACTION'], true);
    }
}
