<?php

declare(strict_types=1);

namespace Rasuvaeff\Yii3WebhooksDb\Tests;

use Rasuvaeff\Understudy\Arg;
use Rasuvaeff\Understudy\Understudy;
use Rasuvaeff\Yii3WebhooksDb\Migration\M261225000000CompareWebhookKeysByBytes;
use Rasuvaeff\Yii3WebhooksDb\WebhookDeliveryTableName;
use Rasuvaeff\Yii3WebhooksDb\WebhookNonceTableName;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Data\DataProvider;
use Testo\Test;
use Yiisoft\Db\Command\CommandInterface;
use Yiisoft\Db\Connection\ConnectionInterface;
use Yiisoft\Db\Migration\Informer\NullMigrationInformer;
use Yiisoft\Db\Migration\MigrationBuilder;
use Yiisoft\Db\Schema\Column\StringColumn;
use Yiisoft\Db\Schema\TableSchema;

use function Rasuvaeff\Understudy\when;

/**
 * Which statements the migration issues, without a server. What the type
 * change does to comparisons is checked by `CrossDatabaseMigrationTest`.
 */
#[Test]
#[Covers(M261225000000CompareWebhookKeysByBytes::class)]
final class CompareKeysByBytesMigrationTest
{
    private const string DELIVERY_ALTER = 'ALTER TABLE `deliveries_tbl` MODIFY `id` varbinary(32) NOT NULL';
    private const string NONCE_ALTER = 'ALTER TABLE `nonces_tbl` MODIFY `nonce` varbinary(255) NOT NULL';

    public function changesBothKeysOnMysqlOneStatementPerTable(): void
    {
        Assert::same($this->migrate('mysql', self::schema('id', 'varchar'), self::schema('nonce', 'varchar')), [self::DELIVERY_ALTER, self::NONCE_ALTER]);
    }

    public function aSchemaQualifiedTableIsQuotedPartByPart(): void
    {
        $executed = $this->migrate(
            'mysql',
            self::schema('id', 'varchar'),
            self::schema('nonce', 'varchar'),
            deliveryTable: 'app.deliveries_tbl',
            nonceTable: 'app.nonces_tbl',
        );

        Assert::same($executed, [
            'ALTER TABLE `app`.`deliveries_tbl` MODIFY `id` varbinary(32) NOT NULL',
            'ALTER TABLE `app`.`nonces_tbl` MODIFY `nonce` varbinary(255) NOT NULL',
        ]);
    }

    /**
     * @param list<string> $expected
     */
    #[DataProvider('partlyChangedProvider')]
    public function aKeyAlreadyChangedOrMissingIsLeftAlone(?TableSchema $deliveries, ?TableSchema $nonces, array $expected): void
    {
        Assert::same($this->migrate('mysql', $deliveries, $nonces), $expected);
    }

    public static function partlyChangedProvider(): iterable
    {
        yield 'delivery id done by hand' => [self::schema('id', 'varbinary'), self::schema('nonce', 'varchar'), [self::NONCE_ALTER]];
        yield 'nonce done by hand' => [self::schema('id', 'varchar'), self::schema('nonce', 'varbinary'), [self::DELIVERY_ALTER]];
        yield 'both done' => [self::schema('id', 'varbinary'), self::schema('nonce', 'varbinary'), []];
        yield 'a key of another type is not ours to change' => [self::schema('id', 'char'), self::schema('nonce', 'varchar'), [self::NONCE_ALTER]];
        yield 'no delivery table' => [null, self::schema('nonce', 'varchar'), [self::NONCE_ALTER]];
        yield 'no nonce table' => [self::schema('id', 'varchar'), null, [self::DELIVERY_ALTER]];
        yield 'no such columns' => [new TableSchema(name: 'deliveries_tbl'), new TableSchema(name: 'nonces_tbl'), []];
    }

    #[DataProvider('otherDriverProvider')]
    public function otherDriversAreLeftAlone(string $driver): void
    {
        Assert::same($this->migrate($driver, self::schema('id', 'varchar'), self::schema('nonce', 'varchar')), []);
    }

    public static function otherDriverProvider(): iterable
    {
        yield 'pgsql' => ['pgsql'];
        yield 'sqlite' => ['sqlite'];
    }

    public function downKeepsTheColumns(): void
    {
        $db = Understudy::for(ConnectionInterface::class);

        (new M261225000000CompareWebhookKeysByBytes())->down(new MigrationBuilder(db: $db, informer: new NullMigrationInformer()));

        Assert::same(Understudy::calls(static fn() => $db->createCommand(Arg::any())), []);
    }

    /**
     * @return list<string> the statements executed
     */
    private function migrate(
        string $driver,
        ?TableSchema $deliveries,
        ?TableSchema $nonces,
        string $deliveryTable = 'deliveries_tbl',
        string $nonceTable = 'nonces_tbl',
    ): array {
        $executed = [];
        $command = Understudy::for(CommandInterface::class);
        when(static fn() => $command->bindValues(Arg::any()))->returns($command);
        when(static fn() => $command->getRawSql())->returns('');

        $db = Understudy::for(ConnectionInterface::class);
        when(static fn() => $db->getDriverName())->returns($driver);
        // refresh: true — a cached schema could still describe the old columns
        when(static fn() => $db->getTableSchema($deliveryTable, true))->returns($deliveries);
        when(static fn() => $db->getTableSchema($nonceTable, true))->returns($nonces);
        when(static fn() => $db->createCommand(Arg::any()))->returns($command);

        (new M261225000000CompareWebhookKeysByBytes(
            deliveryTable: new WebhookDeliveryTableName($deliveryTable),
            nonceTable: new WebhookNonceTableName($nonceTable),
        ))->up(new MigrationBuilder(db: $db, informer: new NullMigrationInformer()));

        foreach (Understudy::calls(static fn() => $db->createCommand(Arg::any())) as $call) {
            $executed[] = (string) $call->arg(0);
        }

        Assert::same(\count(Understudy::calls(static fn() => $command->execute())), \count($executed));

        return $executed;
    }

    private static function schema(string $column, string $type): TableSchema
    {
        $schema = new TableSchema(name: 'tbl');
        $schema->column($column, new StringColumn(dbType: $type));

        return $schema;
    }
}
