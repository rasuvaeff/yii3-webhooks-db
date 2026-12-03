<?php

declare(strict_types=1);

namespace Rasuvaeff\Yii3WebhooksDb\Tests\Integration;

use DateTimeImmutable;
use Psr\Clock\ClockInterface;
use Rasuvaeff\Yii3Webhooks\WebhookDelivery;
use Rasuvaeff\Yii3Webhooks\WebhookDeliveryStatus;
use Rasuvaeff\Yii3WebhooksDb\DbNonceStorage;
use Rasuvaeff\Yii3WebhooksDb\DbWebhookDeliveryStorage;
use Rasuvaeff\Yii3WebhooksDb\Migration\M260612000000CreateWebhookTables;
use Rasuvaeff\Yii3WebhooksDb\Migration\M260822120000AddDeliveryClaimColumns;
use Testo\Assert;
use Testo\Codecov\CoversNothing;
use Testo\Test;
use Yiisoft\Db\Cache\SchemaCache;
use Yiisoft\Db\Connection\ConnectionInterface;
use Yiisoft\Db\Migration\Informer\NullMigrationInformer;
use Yiisoft\Db\Migration\MigrationBuilder;
use Yiisoft\Db\Mysql\Connection as MysqlConnection;
use Yiisoft\Db\Mysql\Driver as MysqlDriver;
use Yiisoft\Db\Pgsql\Connection as PgsqlConnection;
use Yiisoft\Db\Pgsql\Driver as PgsqlDriver;
use Yiisoft\Test\Support\SimpleCache\MemorySimpleCache;

/**
 * The bundled migrations and the storages are otherwise only ever run on
 * SQLite, which accepts DDL the other engines reject. This applies both
 * migrations, up and down, and drives the writes that differ most between
 * engines: the `upsert()` behind `save()`, the token claim and the claim fence
 * (rasuvaeff/yii3-webhooks#38), and the nonce insert that relies on a primary
 * key violation surfacing as `IntegrityException`. It runs on MySQL, MariaDB
 * and PostgreSQL, and only when `WEBHOOKS_TEST_DB` names a live server; CI
 * supplies all three.
 */
#[Test]
#[CoversNothing]
final class CrossDatabaseMigrationTest
{
    private const string NOW = '2026-06-12 12:00:00';

    public function migrationsAndStoragesWorkOnTheConfiguredDatabase(): void
    {
        $database = getenv('WEBHOOKS_TEST_DB');

        if (!\in_array($database, ['mysql', 'mariadb', 'pgsql'], strict: true)) {
            Assert::true($database === false || $database === '');

            return;
        }

        $db = $this->connection($database);
        $db->open();

        try {
            $this->dropTables($db);

            $builder = new MigrationBuilder(db: $db, informer: new NullMigrationInformer());
            $create = new M260612000000CreateWebhookTables();
            $addClaimColumns = new M260822120000AddDeliveryClaimColumns();

            $create->up($builder);
            $addClaimColumns->up($builder);

            $schema = $db->getTableSchema('webhook_deliveries', true);
            Assert::notNull($schema);
            Assert::notNull($schema->getColumn('claimed_at'));
            Assert::notNull($schema->getColumn('claimed_by'));
            Assert::notNull($db->getTableSchema('webhook_nonces', true));

            $this->deliveries($db);
            $this->claimFencing($db);
            $this->nonces($db);

            $addClaimColumns->down($builder);
            Assert::null($db->getTableSchema('webhook_deliveries', true)?->getColumn('claimed_by'));
            Assert::null($db->getTableSchema('webhook_deliveries', true)?->getColumn('claimed_at'));

            $create->down($builder);
            Assert::null($db->getTableSchema('webhook_deliveries', true));
            Assert::null($db->getTableSchema('webhook_nonces', true));
        } finally {
            $this->dropTables($db);
            $db->close();
        }
    }

    private function deliveries(ConnectionInterface $db): void
    {
        $storage = new DbWebhookDeliveryStorage(db: $db);
        $now = new DateTimeImmutable(self::NOW);

        // upsert: insert, then the same id again with new attempt state
        $storage->save(delivery: $this->delivery('d1', '2026-06-12 08:00:00'));
        $storage->save(delivery: $this->delivery('d1', '2026-06-12 08:00:00')->withAttempt(at: $now, error: 'HTTP 503'));
        $storage->save(delivery: $this->delivery('d2', '2026-06-12 09:00:00'));

        $loaded = $storage->getById(id: 'd1');
        Assert::notNull($loaded);
        Assert::same($loaded->getAttempts(), 1);
        Assert::same($loaded->getLastError(), 'HTTP 503');
        Assert::same($loaded->getLastAttemptAt()?->format('Y-m-d H:i:s'), self::NOW);
        Assert::same(array_map(static fn(WebhookDelivery $d): string => $d->getId(), $storage->findPending()), ['d1', 'd2']);

        // the compare-and-set on pending, and save() never resurrecting
        $storage->markDelivered(delivery: $loaded);
        $storage->markFailed(delivery: $loaded);
        $storage->save(delivery: $loaded->withAttempt(at: $now));
        Assert::same($storage->getById(id: 'd1')?->getStatus(), WebhookDeliveryStatus::Delivered);

        Assert::same($storage->deleteOlderThan(new DateTimeImmutable('2026-06-12 08:30:00')), 1);
        Assert::null($storage->getById(id: 'd1'));
        Assert::same($storage->deleteOlderThan(new DateTimeImmutable('2026-06-13 00:00:00'), WebhookDeliveryStatus::Pending), 1);
    }

    /**
     * A worker whose lease overran and was taken over writes nothing: not its
     * release, not its older attempt count, not its outcome.
     */
    private function claimFencing(ConnectionInterface $db): void
    {
        $storage = new DbWebhookDeliveryStorage(db: $db);
        $storage->save(delivery: $this->delivery('d3', '2026-06-12 10:00:00'));
        $storage->save(delivery: $this->delivery('d4', '2026-06-12 10:00:01'));

        [$a3, $a4] = $this->claim($storage, afterSeconds: 0);
        Assert::same(\strlen((string) $a3->getClaimToken()), 32);
        Assert::same($a4->getClaimToken(), $a3->getClaimToken());
        Assert::same($this->claim($storage, afterSeconds: 299), []);
        Assert::null($storage->getById(id: 'd3')?->getClaimToken());

        [$b3, $b4] = $this->claim($storage, afterSeconds: 300);
        Assert::false($b3->getClaimToken() === $a3->getClaimToken());

        $later = (new DateTimeImmutable(self::NOW))->modify('+300 seconds');
        $storage->save(delivery: $b3->withAttempt(at: $later, error: 'HTTP 502')->withAttempt(at: $later, error: 'HTTP 504'));

        // the stale copies
        Assert::false($storage->releaseClaim(delivery: $a3));
        $storage->save(delivery: $a3->withAttempt(at: new DateTimeImmutable(self::NOW), error: 'timeout'));
        $storage->markDelivered(delivery: $a4->withAttempt(at: new DateTimeImmutable(self::NOW)));
        $storage->markFailed(delivery: $a3->withAttempt(at: new DateTimeImmutable(self::NOW), error: 'HTTP 410'));
        $storage->save(delivery: $this->delivery('gone', '2026-06-12 10:00:02')->withClaimToken('stale'));

        $d3 = $storage->getById(id: 'd3');
        Assert::notNull($d3);
        Assert::same($d3->getStatus(), WebhookDeliveryStatus::Pending);
        Assert::same($d3->getAttempts(), 2);
        Assert::same($d3->getLastError(), 'HTTP 504');
        Assert::same($storage->getById(id: 'd4')?->getStatus(), WebhookDeliveryStatus::Pending);
        Assert::null($storage->getById(id: 'gone'));
        Assert::same($this->claim($storage, afterSeconds: 311), []);

        // the current holder
        Assert::true($storage->releaseClaim(delivery: $b3));
        $storage->markDelivered(delivery: $b4->withAttempt(at: $later));
        Assert::same($storage->getById(id: 'd4')?->getStatus(), WebhookDeliveryStatus::Delivered);
        Assert::same(array_map(static fn(WebhookDelivery $d): string => $d->getId(), $this->claim($storage, afterSeconds: 700)), ['d3']);
    }

    private function nonces(ConnectionInterface $db): void
    {
        $clock = new class implements ClockInterface {
            #[\Override]
            public function now(): DateTimeImmutable
            {
                return new DateTimeImmutable('2026-06-12 12:00:00');
            }
        };
        $nonces = new DbNonceStorage(db: $db, clock: $clock);

        Assert::true($nonces->add('n1'));
        // the primary key violation must surface as IntegrityException on every engine
        Assert::false($nonces->add('n1'));
        Assert::true($nonces->has('n1'));
        Assert::false($nonces->has('n2'));
        Assert::same($nonces->deleteOlderThan(new DateTimeImmutable('2026-06-12 12:00:01')), 1);
        Assert::false($nonces->has('n1'));
    }

    /**
     * @return list<WebhookDelivery>
     */
    private function claim(DbWebhookDeliveryStorage $storage, int $afterSeconds): array
    {
        $at = (new DateTimeImmutable(self::NOW))->modify('+' . $afterSeconds . ' seconds');

        return $storage->claimReady(now: $at, readyThresholds: [1 => $at->modify('-30 seconds')], maxAttempts: 5);
    }

    private function delivery(string $id, string $createdAt): WebhookDelivery
    {
        return new WebhookDelivery(
            id: $id,
            eventId: 'event-' . $id,
            eventType: 'order.created',
            endpointUrl: 'https://partner.example/webhook',
            status: WebhookDeliveryStatus::Pending,
            createdAt: new DateTimeImmutable($createdAt),
        );
    }

    private function dropTables(ConnectionInterface $db): void
    {
        $db->createCommand('DROP TABLE IF EXISTS webhook_deliveries')->execute();
        $db->createCommand('DROP TABLE IF EXISTS webhook_nonces')->execute();
    }

    private function connection(string $database): ConnectionInterface
    {
        $cache = new SchemaCache(psrCache: new MemorySimpleCache());
        $mysqlPort = $database === 'mariadb'
            ? (getenv('WEBHOOKS_TEST_MARIADB_PORT') ?: '3307')
            : (getenv('WEBHOOKS_TEST_MYSQL_PORT') ?: '3306');
        $pgsqlPort = getenv('WEBHOOKS_TEST_PGSQL_PORT') ?: '5432';

        return $database !== 'pgsql'
            ? new MysqlConnection(
                driver: new MysqlDriver(
                    dsn: \sprintf('mysql:host=127.0.0.1;port=%s;dbname=webhooks;charset=utf8mb4', $mysqlPort),
                    username: 'root',
                    password: 'webhooks',
                ),
                schemaCache: $cache,
            )
            : new PgsqlConnection(
                driver: new PgsqlDriver(
                    dsn: \sprintf('pgsql:host=127.0.0.1;port=%s;dbname=webhooks', $pgsqlPort),
                    username: 'postgres',
                    password: 'webhooks',
                ),
                schemaCache: $cache,
            );
    }
}
