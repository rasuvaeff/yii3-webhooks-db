<?php

declare(strict_types=1);

namespace Rasuvaeff\Yii3WebhooksDb\Tests;

use InvalidArgumentException;
use Rasuvaeff\Understudy\Understudy;
use Rasuvaeff\Yii3WebhooksDb\DbWebhookDeliveryStorage;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Test;
use Yiisoft\Db\Connection\ConnectionInterface;

#[Test]
#[Covers(DbWebhookDeliveryStorage::class)]
final class DbWebhookDeliveryStorageTest
{
    public function rejectsInvalidTableName(): void
    {
        $db = Understudy::for(ConnectionInterface::class);

        try {
            new DbWebhookDeliveryStorage(
                db: $db,
                table: 'webhook_deliveries; DROP TABLE users',
            );
            Assert::fail('Expected InvalidArgumentException');
        } catch (InvalidArgumentException $e) {
            Assert::string($e->getMessage())->contains('Invalid table name "webhook_deliveries; DROP TABLE users"');
        }

        Understudy::unused($db);
    }
}
