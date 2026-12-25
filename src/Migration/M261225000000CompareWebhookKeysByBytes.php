<?php

declare(strict_types=1);

namespace Rasuvaeff\Yii3WebhooksDb\Migration;

use Rasuvaeff\Yii3WebhooksDb\WebhookDeliveryTableName;
use Rasuvaeff\Yii3WebhooksDb\WebhookNonceTableName;
use Yiisoft\Db\Migration\MigrationBuilder;
use Yiisoft\Db\Migration\RevertibleMigrationInterface;
use Yiisoft\Db\Migration\TransactionalMigrationInterface;

/**
 * Makes the delivery `id` and the `nonce` compare byte for byte on MySQL and
 * MariaDB, by turning them from `VARCHAR` into `VARBINARY`.
 *
 * A `VARCHAR` there compares by the collation of the server, which ignores
 * case and accents — on MariaDB trailing spaces too. Saving the delivery `d-a`
 * overwrote `d-A`, and a nonce that differed from a known one only in case was
 * refused as a replay (#33). PostgreSQL and SQLite always compared bytes.
 *
 * `VARBINARY` rather than a binary collation: no such collation has one name
 * on both servers, and `utf8mb4_bin` still ignores trailing spaces.
 *
 * Each table is rebuilt once. A column that is not a `varchar` — already
 * changed by hand — is left alone. Values that were distinct stay distinct, so
 * the change cannot fail on existing rows.
 *
 * `down()` keeps the columns: back under a collation, values that differ only
 * in case would collide on the primary key.
 *
 * @api
 */
final readonly class M261225000000CompareWebhookKeysByBytes implements RevertibleMigrationInterface, TransactionalMigrationInterface
{
    public function __construct(
        private WebhookDeliveryTableName $deliveryTable = new WebhookDeliveryTableName(),
        private WebhookNonceTableName $nonceTable = new WebhookNonceTableName(),
    ) {}

    #[\Override]
    public function up(MigrationBuilder $b): void
    {
        if ($b->getDb()->getDriverName() !== 'mysql') {
            return;
        }

        $this->change($b, $this->deliveryTable->value, 'id', 'varbinary(32) NOT NULL');
        $this->change($b, $this->nonceTable->value, 'nonce', 'varbinary(255) NOT NULL');
    }

    #[\Override]
    public function down(MigrationBuilder $b): void {}

    private function change(MigrationBuilder $b, string $table, string $column, string $definition): void
    {
        // refresh: true — a cached schema could still describe the old column
        if ($b->getDb()->getTableSchema($table, true)?->getColumn($column)?->getDbType() !== 'varchar') {
            return;
        }

        $b->execute(sprintf('ALTER TABLE `%s` MODIFY `%s` %s', str_replace('.', '`.`', $table), $column, $definition));
    }
}
