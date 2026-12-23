<?php declare(strict_types=1);

namespace Shopware\Tests\Migration\Core\V6_7;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Product\DataAbstractionLayer\ProductIndexer;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Migration\IndexerQueuer;
use Shopware\Core\Framework\Test\TestCaseBase\KernelLifecycleManager;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\Migration\V6_7\Migration1798029257RestrictProductOptionForeignKeyDeletes;

/**
 * @internal
 */
#[Package('inventory')]
#[CoversClass(Migration1798029257RestrictProductOptionForeignKeyDeletes::class)]
class Migration1798029257RestrictProductOptionForeignKeyDeletesTest extends TestCase
{
    private Connection $connection;

    private string $productId;

    private string $groupId;

    private string $optionId;

    protected function setUp(): void
    {
        $this->connection = KernelLifecycleManager::getConnection();
        $this->productId = Uuid::randomBytes();
        $this->groupId = Uuid::randomBytes();
        $this->optionId = Uuid::randomBytes();

        (new IndexerQueuer($this->connection))->finishIndexer(['product.indexer']);

        $this->dropOptionForeignKey();
        $this->connection->executeStatement(
            'ALTER TABLE `product_option`
                ADD CONSTRAINT `fk.product_option.property_group_option_id` FOREIGN KEY (`property_group_option_id`)
                    REFERENCES `property_group_option` (`id`) ON DELETE CASCADE ON UPDATE CASCADE'
        );

        $createdAt = (new \DateTime())->format(Defaults::STORAGE_DATE_TIME_FORMAT);
        $this->connection->insert('property_group', ['id' => $this->groupId, 'created_at' => $createdAt]);
        $this->connection->insert('property_group_option', [
            'id' => $this->optionId,
            'property_group_id' => $this->groupId,
            'created_at' => $createdAt,
        ]);
        $this->connection->insert('product', [
            'id' => $this->productId,
            'version_id' => Uuid::fromHexToBytes(Defaults::LIVE_VERSION),
            'product_number' => Uuid::randomHex(),
            'stock' => 1,
            'created_at' => $createdAt,
        ]);
    }

    protected function tearDown(): void
    {
        $this->connection->delete('product', ['id' => $this->productId]);
        $this->connection->delete('property_group', ['id' => $this->groupId]);

        (new Migration1798029257RestrictProductOptionForeignKeyDeletes())->update($this->connection);
        (new IndexerQueuer($this->connection))->finishIndexer(['product.indexer']);
    }

    public function testGetCreationTimestamp(): void
    {
        static::assertSame(1798029257, (new Migration1798029257RestrictProductOptionForeignKeyDeletes())->getCreationTimestamp());
    }

    public function testRestrictsDeletesOfOptionsAndIsIdempotent(): void
    {
        static::assertSame(['DELETE_RULE' => 'CASCADE', 'UPDATE_RULE' => 'CASCADE'], $this->fetchOptionForeignKeyRules());

        $migration = new Migration1798029257RestrictProductOptionForeignKeyDeletes();
        $migration->update($this->connection);
        $migration->update($this->connection);

        $this->assertOptionDeletesAreRestricted();
        static::assertSame(1, (int) $this->connection->fetchOne('SELECT @@FOREIGN_KEY_CHECKS'));
        static::assertArrayNotHasKey('product.indexer', (new IndexerQueuer($this->connection))->getIndexers());
    }

    public function testAddsTheForeignKeyWhenAnInterruptedRunDroppedIt(): void
    {
        $this->dropOptionForeignKey();

        (new Migration1798029257RestrictProductOptionForeignKeyDeletes())->update($this->connection);

        $this->assertOptionDeletesAreRestricted();
    }

    public function testDeletesOnlyRowsWhoseOptionNoLongerExists(): void
    {
        $this->dropOptionForeignKey();
        $this->insertProductOption($this->optionId);
        $this->insertProductOption(Uuid::randomBytes());
        $this->insertProductOption(Uuid::randomBytes());

        (new Migration1798029257RestrictProductOptionForeignKeyDeletes())->update($this->connection);

        static::assertSame([$this->optionId], $this->fetchProductOptionIds());
        static::assertSame(
            [ProductIndexer::MANY_TO_MANY_ID_FIELD_UPDATER, ProductIndexer::VARIANT_LISTING_UPDATER],
            (new IndexerQueuer($this->connection))->getIndexers()['product.indexer'] ?? null
        );
        $this->assertOptionDeletesAreRestricted();
    }

    public function testDeletesRowsWithMissingOptionWhenAnInterruptedRunAlreadyRestrictedTheForeignKey(): void
    {
        $migration = new Migration1798029257RestrictProductOptionForeignKeyDeletes();
        $migration->update($this->connection);

        $this->insertProductOption($this->optionId);
        $this->connection->executeStatement('SET FOREIGN_KEY_CHECKS = 0');
        $this->insertProductOption(Uuid::randomBytes());
        $this->connection->executeStatement('SET FOREIGN_KEY_CHECKS = 1');

        $migration->update($this->connection);

        static::assertSame([$this->optionId], $this->fetchProductOptionIds());
    }

    private function dropOptionForeignKey(): void
    {
        $this->connection->executeStatement('ALTER TABLE `product_option` DROP FOREIGN KEY `fk.product_option.property_group_option_id`');
    }

    private function insertProductOption(string $optionId): void
    {
        $this->connection->insert('product_option', [
            'product_id' => $this->productId,
            'product_version_id' => Uuid::fromHexToBytes(Defaults::LIVE_VERSION),
            'property_group_option_id' => $optionId,
        ]);
    }

    /**
     * @return list<string>
     */
    private function fetchProductOptionIds(): array
    {
        return $this->connection->fetchFirstColumn(
            'SELECT `property_group_option_id` FROM `product_option` WHERE `product_id` = :id',
            ['id' => $this->productId]
        );
    }

    /**
     * The server reports either RESTRICT or NO ACTION, InnoDB treats them the same.
     */
    private function assertOptionDeletesAreRestricted(): void
    {
        $rules = $this->fetchOptionForeignKeyRules();

        static::assertContains($rules['DELETE_RULE'], ['RESTRICT', 'NO ACTION']);
        static::assertSame('CASCADE', $rules['UPDATE_RULE']);
    }

    /**
     * @return array{DELETE_RULE: string, UPDATE_RULE: string}
     */
    private function fetchOptionForeignKeyRules(): array
    {
        /** @var array{DELETE_RULE: string, UPDATE_RULE: string}|false $rules */
        $rules = $this->connection->fetchAssociative(
            'SELECT DELETE_RULE, UPDATE_RULE
             FROM information_schema.REFERENTIAL_CONSTRAINTS
             WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = \'product_option\' AND CONSTRAINT_NAME = \'fk.product_option.property_group_option_id\''
        );
        static::assertIsArray($rules);

        return $rules;
    }
}
