<?php

declare(strict_types=1);

namespace Rasuvaeff\Yii3WebhooksDb\Tests;

use Rasuvaeff\Understudy\Arg;
use Rasuvaeff\Understudy\Understudy;
use Rasuvaeff\Webhooks\WebhookDelivery;
use Rasuvaeff\Webhooks\WebhookDeliveryStatus;
use Rasuvaeff\Yii3WebhooksDb\DbNonceStorage;
use Rasuvaeff\Yii3WebhooksDb\DbWebhookDeliveryStorage;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Data\DataProvider;
use Testo\Test;
use Yiisoft\Db\Command\CommandInterface;
use Yiisoft\Db\Connection\ConnectionInterface;
use Yiisoft\Test\Support\Clock\StaticClock;

use function Rasuvaeff\Understudy\when;

/**
 * What PostgreSQL does with a text it cannot hold, scripted here;
 * `CrossDatabaseMigrationTest` meets the real server.
 */
#[Test]
#[Covers(DbWebhookDeliveryStorage::class)]
#[Covers(DbNonceStorage::class)]
final class PostgresqlTextTest
{
    /**
     * @param \Closure(ConnectionInterface): mixed $call
     */
    #[DataProvider('callProvider')]
    public function aNulByteIsRefused(\Closure $call): void
    {
        $db = $this->database(rows: 1, driver: 'pgsql');
        $thrown = null;

        try {
            $call($db);
        } catch (\InvalidArgumentException $e) {
            $thrown = $e;
        }

        Assert::same($thrown?->getMessage(), 'PostgreSQL cannot hold a NUL byte in a text value');
    }

    /**
     * @return iterable<string, array{\Closure(ConnectionInterface): mixed}>
     */
    public static function callProvider(): iterable
    {
        $bad = self::delivery(id: "d\0");

        yield 'save: id' => [static fn(ConnectionInterface $db): mixed => (new DbWebhookDeliveryStorage($db))->save($bad)];
        yield 'save: event id' => [static fn(ConnectionInterface $db): mixed => (new DbWebhookDeliveryStorage($db))->save(self::delivery(eventId: "e\0"))];
        yield 'save: event type' => [static fn(ConnectionInterface $db): mixed => (new DbWebhookDeliveryStorage($db))->save(self::delivery(eventType: "t\0"))];
        yield 'getById' => [static fn(ConnectionInterface $db): mixed => (new DbWebhookDeliveryStorage($db))->getById("d\0")];
        yield 'releaseClaim' => [static fn(ConnectionInterface $db): mixed => (new DbWebhookDeliveryStorage($db))->releaseClaim($bad)];
        yield 'markDelivered' => [static fn(ConnectionInterface $db): mixed => (new DbWebhookDeliveryStorage($db))->markDelivered($bad)];
        yield 'markFailed' => [static fn(ConnectionInterface $db): mixed => (new DbWebhookDeliveryStorage($db))->markFailed($bad)];
        yield 'nonce: has' => [static fn(ConnectionInterface $db): mixed => self::nonces($db)->has("n\0a")];
        yield 'nonce: add' => [static fn(ConnectionInterface $db): mixed => self::nonces($db)->add("n\0a")];
    }

    /**
     * yiisoft/db reports a statement the driver refused without an error as
     * one that touched no row.
     */
    public function whatPostgresqlDidNotStoreIsAnError(): void
    {
        $db = $this->database(rows: 0, driver: 'pgsql');
        $messages = [];

        foreach ([static fn(): bool => (new DbWebhookDeliveryStorage($db))->save(self::delivery()), static fn(): bool => self::nonces($db)->add("\xFF")] as $call) {
            try {
                $call();
            } catch (\RuntimeException $e) {
                $messages[] = $e->getMessage();
            }
        }

        Assert::same($messages, ['PostgreSQL did not store the webhook delivery', 'PostgreSQL did not store the nonce']);
    }

    public function aStoredRowIsNoError(): void
    {
        $db = $this->database(rows: 1, driver: 'pgsql');

        Assert::true((new DbWebhookDeliveryStorage($db))->save(self::delivery()));
        Assert::true(self::nonces($db)->add('n-1'));
    }

    /**
     * MySQL counts no row for an upsert that leaves the row as it was.
     */
    public function anUnchangedRowOnMysqlIsNoError(): void
    {
        Assert::true((new DbWebhookDeliveryStorage($this->database(rows: 0, driver: 'mysql')))->save(self::delivery()));
    }

    /**
     * Every write of the error text goes through the repair.
     */
    public function theErrorTextIsRepairedInEveryWrite(): void
    {
        $command = Understudy::for(CommandInterface::class);
        when(static fn() => $command->execute())->returns(1);
        $db = Understudy::for(ConnectionInterface::class);
        when(static fn() => $db->getDriverName())->returns('pgsql');
        when(static fn() => $db->createCommand())->returns($command);
        when(static fn() => $command->upsert(Arg::any(), Arg::any(), Arg::any()))->returns($command);
        when(static fn() => $command->update(Arg::any(), Arg::any(), Arg::any()))->returns($command);
        $delivery = self::delivery()->withAttempt(new \DateTimeImmutable('2026-06-12 10:00:00'), "a\0b");
        $storage = new DbWebhookDeliveryStorage($db);

        $storage->save($delivery);
        $storage->markFailed($delivery);

        $upsert = Understudy::calls(static fn() => $command->upsert(Arg::any(), Arg::any(), Arg::any()));
        $update = Understudy::calls(static fn() => $command->update(Arg::any(), Arg::any(), Arg::any()));

        Assert::same($upsert[0]->args[1]['last_error'], "a\u{FFFD}b");
        Assert::same($update[0]->args[1]['last_error'], "a\u{FFFD}b");
    }

    private function database(int $rows, string $driver): ConnectionInterface
    {
        $command = Understudy::for(CommandInterface::class);
        when(static fn() => $command->upsert(Arg::any(), Arg::any(), Arg::any()))->returns($command);
        when(static fn() => $command->update(Arg::any(), Arg::any(), Arg::any()))->returns($command);
        when(static fn() => $command->insert(Arg::any(), Arg::any()))->returns($command);
        when(static fn() => $command->execute())->returns($rows);
        $db = Understudy::for(ConnectionInterface::class);
        when(static fn() => $db->getDriverName())->returns($driver);
        when(static fn() => $db->createCommand())->returns($command);

        return $db;
    }

    private static function nonces(ConnectionInterface $db): DbNonceStorage
    {
        return new DbNonceStorage(db: $db, clock: new StaticClock(new \DateTimeImmutable('2026-06-12 10:00:00')));
    }

    private static function delivery(string $id = 'd-1', string $eventId = 'evt-1', string $eventType = 'order.created'): WebhookDelivery
    {
        return new WebhookDelivery(
            id: $id,
            eventId: $eventId,
            eventType: $eventType,
            endpointUrl: 'https://example.com/hook',
            status: WebhookDeliveryStatus::Pending,
            createdAt: new \DateTimeImmutable('2026-06-12 09:00:00'),
        );
    }
}
