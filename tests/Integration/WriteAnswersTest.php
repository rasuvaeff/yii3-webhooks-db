<?php

declare(strict_types=1);

namespace Rasuvaeff\Yii3WebhooksDb\Tests\Integration;

use DateTimeImmutable;
use Rasuvaeff\Understudy\Arg;
use Rasuvaeff\Understudy\Invocation;
use Rasuvaeff\Understudy\Understudy;
use Rasuvaeff\Webhooks\WebhookDelivery;
use Rasuvaeff\Webhooks\WebhookDeliveryStatus;
use Rasuvaeff\Yii3WebhooksDb\DbWebhookDeliveryStorage;
use Rasuvaeff\Yii3WebhooksDb\Migration\M260612000000CreateWebhookTables;
use Rasuvaeff\Yii3WebhooksDb\Migration\M260822120000AddDeliveryClaimColumns;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Lifecycle\BeforeTest;
use Testo\Test;
use Yiisoft\Db\Cache\SchemaCache;
use Yiisoft\Db\Command\CommandInterface;
use Yiisoft\Db\Connection\ConnectionInterface;
use Yiisoft\Db\Migration\Informer\NullMigrationInformer;
use Yiisoft\Db\Migration\MigrationBuilder;
use Yiisoft\Db\Sqlite\Connection as SqliteConnection;
use Yiisoft\Db\Sqlite\Driver as SqliteDriver;
use Yiisoft\Test\Support\SimpleCache\MemorySimpleCache;

use function Rasuvaeff\Understudy\when;

/**
 * `save()` of a claimed copy answers whether it landed. MySQL and MariaDB
 * count the rows an `UPDATE` changed, not the ones it matched, so the same
 * copy saved twice changes nothing and the count says zero — while the write
 * was accepted. The storage then looks the lease up.
 *
 * SQLite counts matched rows, so the zero is scripted: the connection is the
 * real one, except that an `UPDATE` reports no row. `CrossDatabaseMigrationTest`
 * meets the real servers.
 */
#[Test]
#[Covers(DbWebhookDeliveryStorage::class)]
final class WriteAnswersTest
{
    private SqliteConnection $real;

    #[BeforeTest]
    public function setUp(): void
    {
        $this->real = new SqliteConnection(
            driver: new SqliteDriver(dsn: 'sqlite::memory:'),
            schemaCache: new SchemaCache(psrCache: new MemorySimpleCache()),
        );
        $builder = new MigrationBuilder($this->real, new NullMigrationInformer());
        (new M260612000000CreateWebhookTables())->up($builder);
        (new M260822120000AddDeliveryClaimColumns())->up($builder);
    }

    public function aSaveThatChangesNoRowStillLandsWhileTheLeaseHolds(): void
    {
        [$first, $second] = $this->claimTwo();

        Assert::true($this->storageCountingNoChangedRows()->save($first));
        Assert::true($this->storageCountingNoChangedRows()->save($second));
    }

    public function aSaveThatChangesNoRowIsRefusedOnceTheLeaseIsGone(): void
    {
        [$first] = $this->claimTwo();
        $this->real->createCommand()->update('webhook_deliveries', ['claimed_by' => 'another'], ['id' => 'd-1'])->execute();

        Assert::false($this->storageCountingNoChangedRows()->save($first));
    }

    /**
     * The lease is looked up for this delivery, not for the token alone: the
     * token of one claim marks every delivery of that claim.
     */
    public function theLeaseIsLookedUpForTheDeliveryNotForTheTokenAlone(): void
    {
        [$first] = $this->claimTwo();
        $token = (string) $first->getClaimToken();

        // d-1 is finished and its lease cleared; d-2 still carries the token
        $this->real->createCommand()->update('webhook_deliveries', ['claimed_by' => null], ['id' => 'd-1'])->execute();

        Assert::false($this->storageCountingNoChangedRows()->save($first));
        Assert::false($this->storageCountingNoChangedRows()->save($this->delivery('d-ghost')->withClaimToken($token)));
    }

    /**
     * When the count says a row changed, nothing is looked up.
     */
    public function aSaveThatChangedARowAnswersFromTheCount(): void
    {
        [$first] = $this->claimTwo();
        $db = Understudy::delegate(ConnectionInterface::class, $this->real);

        Assert::true((new DbWebhookDeliveryStorage(db: $db))->save($first->withAttempt(new DateTimeImmutable('2026-06-12 10:05:00'), 'HTTP 503')));
        Assert::same(
            array_values(array_filter(
                Understudy::calls(static fn() => $db->createCommand(Arg::any(), Arg::any())),
                static fn(Invocation $call): bool => str_starts_with((string) ($call->args[0] ?? ''), 'SELECT'),
            )),
            [],
        );
    }

    /**
     * @return array{WebhookDelivery, WebhookDelivery} two deliveries claimed in one call
     */
    private function claimTwo(): array
    {
        $storage = new DbWebhookDeliveryStorage(db: $this->real);
        $storage->save($this->delivery('d-1'));
        $storage->save($this->delivery('d-2', '2026-06-12 10:00:01'));
        $claimed = $storage->claimReady(now: new DateTimeImmutable('2026-06-12 10:01:00'), readyThresholds: [], maxAttempts: 5);

        Assert::same(\count($claimed), 2);

        return [$claimed[0], $claimed[1]];
    }

    /**
     * The real connection, except that a command built for a write runs and
     * then reports that no row changed. Reads go through untouched.
     */
    private function storageCountingNoChangedRows(): DbWebhookDeliveryStorage
    {
        $command = Understudy::for(CommandInterface::class);
        when(static fn() => $command->update(Arg::any(), Arg::any(), Arg::any()))->answers(
            function (Invocation $call) use ($command): CommandInterface {
                $this->real->createCommand()->update(...$call->args)->execute();

                return $command;
            },
        );
        when(static fn() => $command->execute())->returns(0);

        $db = Understudy::delegate(ConnectionInterface::class, $this->real);
        // a command created empty is one of the storage's writes; the reads
        // of `Query` arrive with their SQL and stay real
        when(static fn() => $db->createCommand(Arg::any(), Arg::any()))->answers(
            fn(Invocation $call): CommandInterface => ($call->args[0] ?? $call->args['sql'] ?? null) === null
                ? $command
                : $this->real->createCommand(...$call->args),
        );

        return new DbWebhookDeliveryStorage(db: $db);
    }

    private function delivery(string $id, string $createdAt = '2026-06-12 10:00:00'): WebhookDelivery
    {
        return new WebhookDelivery(
            id: $id,
            eventId: 'event-1',
            eventType: 'order.created',
            endpointUrl: 'https://partner.example/webhook',
            status: WebhookDeliveryStatus::Pending,
            createdAt: new DateTimeImmutable($createdAt),
        );
    }
}
