<?php

declare(strict_types=1);

namespace Rasuvaeff\Yii3WebhooksDb\Tests;

use DateTimeImmutable;
use InvalidArgumentException;
use Rasuvaeff\Understudy\Arg;
use Rasuvaeff\Understudy\Understudy;
use Rasuvaeff\Yii3WebhooksDb\DbNonceStorage;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Data\DataProvider;
use Testo\Test;
use Yiisoft\Db\Command\CommandInterface;
use Yiisoft\Db\Connection\ConnectionInterface;
use Yiisoft\Db\Exception\IntegrityException;
use Yiisoft\Test\Support\Clock\StaticClock;

use function Rasuvaeff\Understudy\verify;
use function Rasuvaeff\Understudy\when;

#[Test]
#[Covers(DbNonceStorage::class)]
final class DbNonceStorageTest
{
    public function addReturnsFalseWhenExecuteReturnsZero(): void
    {
        $command = Understudy::for(CommandInterface::class);
        when(fn() => $command->execute())->returns(0);

        $db = Understudy::for(ConnectionInterface::class);
        when(fn() => $db->createCommand())->returns($command);

        $storage = new DbNonceStorage(
            db: $db,
            clock: new StaticClock(new DateTimeImmutable('2026-06-12 10:00:00')),
        );

        Assert::false($storage->add(nonce: 'test-nonce'));
        verify(fn() => $command->insert(Arg::any(), Arg::any()), times: 1);
        verify(fn() => $command->execute(), times: 1);
    }

    /**
     * @param array<int, int|string>|null $errorInfo
     */
    #[DataProvider('failureProvider')]
    public function onlyADuplicateKeyIsAReplay(string $driver, ?array $errorInfo, bool $replay): void
    {
        $failure = new IntegrityException('UNIQUE constraint failed: the message quotes the SQL', $errorInfo);
        $command = Understudy::for(CommandInterface::class);
        when(static fn() => $command->execute())->throws($failure);
        $db = Understudy::for(ConnectionInterface::class);
        when(static fn() => $db->createCommand())->returns($command);
        when(static fn() => $db->getDriverName())->returns($driver);
        $storage = new DbNonceStorage(db: $db, clock: new StaticClock(new DateTimeImmutable('2026-06-12 10:00:00')));
        $thrown = null;
        $added = null;

        try {
            $added = $storage->add(nonce: 'test-nonce');
        } catch (IntegrityException $e) {
            $thrown = $e;
        }

        Assert::same($added, $replay ? false : null);
        Assert::same($thrown, $replay ? null : $failure);
    }

    public static function failureProvider(): iterable
    {
        yield 'mysql: duplicate entry' => ['mysql', ['23000', 1062, "Duplicate entry 'n' for key 'PRIMARY'"], true];
        yield 'mysql: lock wait timeout' => ['mysql', ['HY000', 1205, 'Lock wait timeout exceeded'], false];
        yield 'mysql: server has gone away' => ['mysql', ['HY000', 2006, 'MySQL server has gone away'], false];
        yield 'mysql: no details' => ['mysql', null, false];
        yield 'pgsql: unique violation' => ['pgsql', ['23505', 7, 'ERROR:  duplicate key value'], true];
        yield 'pgsql: no connection' => ['pgsql', ['HY000', 7, 'no connection to the server'], false];
        yield 'pgsql: no details' => ['pgsql', null, false];
        yield 'sqlite: the primary key' => ['sqlite', ['23000', 19, 'UNIQUE constraint failed: webhook_nonces.nonce'], true];
        yield 'sqlite: locked' => ['sqlite', ['HY000', 5, 'database is locked'], false];
        yield 'sqlite: no details' => ['sqlite', null, false];
    }

    public function rejectsInvalidTableName(): void
    {
        $db = Understudy::for(ConnectionInterface::class);

        try {
            new DbNonceStorage(
                db: $db,
                clock: new StaticClock(new DateTimeImmutable('2026-06-12 10:00:00')),
                table: 'webhook_nonces; DROP TABLE users',
            );
            Assert::fail('Expected InvalidArgumentException');
        } catch (InvalidArgumentException $e) {
            Assert::string($e->getMessage())->contains('Invalid table name "webhook_nonces; DROP TABLE users"');
        }

        Understudy::unused($db);
    }
}
