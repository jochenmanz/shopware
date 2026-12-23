<?php declare(strict_types=1);

namespace Shopware\Tests\Migration\Core\V6_7;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\KernelLifecycleManager;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\Migration\V6_7\Migration1798029246RestrictPromotionRuleForeignKeyDeletes;

/**
 * @internal
 */
#[Package('checkout')]
#[CoversClass(Migration1798029246RestrictPromotionRuleForeignKeyDeletes::class)]
class Migration1798029246RestrictPromotionRuleForeignKeyDeletesTest extends TestCase
{
    /**
     * mapping table => column that references the promotion side
     */
    private const TABLES = [
        'promotion_persona_rule' => 'promotion_id',
        'promotion_order_rule' => 'promotion_id',
        'promotion_cart_rule' => 'promotion_id',
        'promotion_discount_rule' => 'discount_id',
        'promotion_setgroup_rule' => 'setgroup_id',
    ];

    private Connection $connection;

    private string $ruleId;

    /**
     * Used for the promotion, its discount and its set group
     */
    private string $promotionId;

    protected function setUp(): void
    {
        $this->connection = KernelLifecycleManager::getConnection();
        $this->ruleId = Uuid::randomBytes();
        $this->promotionId = Uuid::randomBytes();

        foreach (array_keys(self::TABLES) as $table) {
            $this->dropRuleForeignKey($table);
            $this->connection->executeStatement(\sprintf(
                'ALTER TABLE `%1$s` ADD CONSTRAINT `fk.%1$s.rule_id` FOREIGN KEY (`rule_id`) REFERENCES `rule` (`id`) ON DELETE CASCADE',
                $table
            ));
        }

        $createdAt = (new \DateTime())->format(Defaults::STORAGE_DATE_TIME_FORMAT);
        $this->connection->insert('rule', ['id' => $this->ruleId, 'name' => 'existing rule', 'priority' => 1, 'created_at' => $createdAt]);
        $this->connection->insert('promotion', ['id' => $this->promotionId, 'created_at' => $createdAt]);
        $this->connection->insert('promotion_discount', [
            'id' => $this->promotionId,
            'promotion_id' => $this->promotionId,
            'scope' => 'cart',
            'type' => 'absolute',
            'value' => 10,
            'created_at' => $createdAt,
        ]);
        $this->connection->insert('promotion_setgroup', [
            'id' => $this->promotionId,
            'promotion_id' => $this->promotionId,
            'packager_key' => 'COUNT',
            'sorter_key' => 'PRICE_ASC',
            'value' => 1,
            'created_at' => $createdAt,
        ]);
    }

    protected function tearDown(): void
    {
        $this->connection->delete('promotion', ['id' => $this->promotionId]);
        $this->connection->delete('rule', ['id' => $this->ruleId]);

        (new Migration1798029246RestrictPromotionRuleForeignKeyDeletes())->update($this->connection);
    }

    public function testGetCreationTimestamp(): void
    {
        static::assertSame(1798029246, (new Migration1798029246RestrictPromotionRuleForeignKeyDeletes())->getCreationTimestamp());
    }

    public function testRestrictsDeletesOfRulesAndIsIdempotent(): void
    {
        $this->assertDeleteRules(['CASCADE']);

        $migration = new Migration1798029246RestrictPromotionRuleForeignKeyDeletes();
        $migration->update($this->connection);
        $migration->update($this->connection);

        $this->assertDeleteRules(['RESTRICT', 'NO ACTION']);
    }

    public function testAddsTheForeignKeyWhenAnInterruptedRunDroppedIt(): void
    {
        $this->dropRuleForeignKey('promotion_cart_rule');

        (new Migration1798029246RestrictPromotionRuleForeignKeyDeletes())->update($this->connection);

        $this->assertDeleteRules(['RESTRICT', 'NO ACTION']);
    }

    public function testDeletesOnlyMappingsWhoseRuleNoLongerExists(): void
    {
        foreach (self::TABLES as $table => $promotionColumn) {
            $this->dropRuleForeignKey($table);
            $this->connection->insert($table, [$promotionColumn => $this->promotionId, 'rule_id' => $this->ruleId]);
            $this->connection->insert($table, [$promotionColumn => $this->promotionId, 'rule_id' => Uuid::randomBytes()]);
        }

        (new Migration1798029246RestrictPromotionRuleForeignKeyDeletes())->update($this->connection);

        foreach (self::TABLES as $table => $promotionColumn) {
            static::assertSame(
                [$this->ruleId],
                $this->connection->fetchFirstColumn(
                    \sprintf('SELECT `rule_id` FROM `%s` WHERE `%s` = :id', $table, $promotionColumn),
                    ['id' => $this->promotionId]
                ),
                $table
            );
        }
        $this->assertDeleteRules(['RESTRICT', 'NO ACTION']);
    }

    private function dropRuleForeignKey(string $table): void
    {
        $this->connection->executeStatement(\sprintf('ALTER TABLE `%1$s` DROP FOREIGN KEY `fk.%1$s.rule_id`', $table));
    }

    /**
     * @param list<string> $expected the server reports either RESTRICT or NO ACTION, InnoDB treats them the same
     */
    private function assertDeleteRules(array $expected): void
    {
        foreach (array_keys(self::TABLES) as $table) {
            static::assertContains(
                $this->connection->fetchOne(
                    'SELECT DELETE_RULE
                     FROM information_schema.REFERENTIAL_CONSTRAINTS
                     WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = :table AND CONSTRAINT_NAME = :foreignKey',
                    ['table' => $table, 'foreignKey' => 'fk.' . $table . '.rule_id']
                ),
                $expected,
                $table
            );
        }
    }
}
