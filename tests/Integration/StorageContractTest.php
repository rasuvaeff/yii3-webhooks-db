<?php

declare(strict_types=1);

namespace Rasuvaeff\Yii3WebhooksDb\Tests\Integration;

use DateTimeImmutable;
use Rasuvaeff\WebhooksTesting\DeliveryStorageScenario;
use Rasuvaeff\WebhooksTesting\NonceStorageScenario;
use Rasuvaeff\WebhooksTesting\StorageContract;
use Rasuvaeff\Yii3WebhooksDb\DbNonceStorage;
use Rasuvaeff\Yii3WebhooksDb\DbWebhookDeliveryStorage;
use Rasuvaeff\Yii3WebhooksDb\Migration\M260612000000CreateWebhookTables;
use Rasuvaeff\Yii3WebhooksDb\Migration\M260822120000AddDeliveryClaimColumns;
use Rasuvaeff\Yii3WebhooksDb\Migration\M261225000000CompareWebhookKeysByBytes;
use Testo\Assert\ExpectNoAssertions;
use Testo\Codecov\Covers;
use Testo\Data\DataProvider;
use Testo\Test;
use Yiisoft\Db\Cache\SchemaCache;
use Yiisoft\Db\Connection\ConnectionInterface;
use Yiisoft\Db\Migration\Informer\NullMigrationInformer;
use Yiisoft\Db\Migration\MigrationBuilder;
use Yiisoft\Db\Sqlite\Connection as SqliteConnection;
use Yiisoft\Db\Sqlite\Driver as SqliteDriver;
use Yiisoft\Test\Support\Clock\StaticClock;
use Yiisoft\Test\Support\SimpleCache\MemorySimpleCache;

/**
 * The contract of `rasuvaeff/webhooks` storages, as
 * `rasuvaeff/webhooks-testing` states it, against the tables the bundled
 * migrations create.
 */
#[Test]
#[Covers(DbWebhookDeliveryStorage::class)]
#[Covers(DbNonceStorage::class)]
final class StorageContractTest
{
    #[ExpectNoAssertions]
    #[DataProvider('deliveryScenarioProvider')]
    public function theDeliveryStorageMeetsTheContract(DeliveryStorageScenario $scenario): void
    {
        $scenario->run(fn(): DbWebhookDeliveryStorage => new DbWebhookDeliveryStorage(db: $this->migratedDatabase()));
    }

    #[ExpectNoAssertions]
    #[DataProvider('nonceScenarioProvider')]
    public function theNonceStorageMeetsTheContract(NonceStorageScenario $scenario): void
    {
        $scenario->run(fn(): DbNonceStorage => new DbNonceStorage(
            db: $this->migratedDatabase(),
            clock: new StaticClock(new DateTimeImmutable('2026-06-12 10:00:00')),
        ));
    }

    /**
     * @return iterable<string, array{DeliveryStorageScenario}>
     */
    public static function deliveryScenarioProvider(): iterable
    {
        foreach (StorageContract::deliveryScenarios() as $name => $scenario) {
            yield $name => [$scenario];
        }
    }

    /**
     * @return iterable<string, array{NonceStorageScenario}>
     */
    public static function nonceScenarioProvider(): iterable
    {
        foreach (StorageContract::nonceScenarios() as $name => $scenario) {
            yield $name => [$scenario];
        }
    }

    private function migratedDatabase(): ConnectionInterface
    {
        $db = new SqliteConnection(
            driver: new SqliteDriver(dsn: 'sqlite::memory:'),
            schemaCache: new SchemaCache(psrCache: new MemorySimpleCache()),
        );
        $builder = new MigrationBuilder($db, new NullMigrationInformer());

        (new M260612000000CreateWebhookTables())->up($builder);
        (new M260822120000AddDeliveryClaimColumns())->up($builder);
        (new M261225000000CompareWebhookKeysByBytes())->up($builder);

        return $db;
    }
}
