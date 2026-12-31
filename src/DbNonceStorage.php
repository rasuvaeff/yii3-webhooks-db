<?php

declare(strict_types=1);

namespace Rasuvaeff\Yii3WebhooksDb;

use InvalidArgumentException;
use Psr\Clock\ClockInterface;
use Rasuvaeff\Webhooks\NonceStorage;
use Yiisoft\Db\Connection\ConnectionInterface;
use Yiisoft\Db\Exception\IntegrityException;
use Yiisoft\Db\Query\Query;

/**
 * @api
 */
final readonly class DbNonceStorage implements NonceStorage
{
    private const int MYSQL_DUPLICATE_ENTRY = 1062;
    private const string PGSQL_UNIQUE_VIOLATION = '23505';

    private string $table;

    /**
     * @param non-empty-string $table
     *
     * @throws InvalidArgumentException when the name is not a valid identifier
     */
    public function __construct(
        private ConnectionInterface $db,
        private ClockInterface $clock,
        string $table = 'webhook_nonces',
    ) {
        // validation lives in the value object, so the storage and the bundled
        // migration cannot disagree about what a valid table name is
        $this->table = (new WebhookNonceTableName($table))->value;
    }

    #[\Override]
    public function has(string $nonce): bool
    {
        (new StorableText($this->db->getDriverName()))->refuseNul($nonce);

        $row = (new Query($this->db))
            ->from($this->table)
            ->where(condition: ['nonce' => $nonce])
            ->one();

        return $row !== null;
    }

    #[\Override]
    public function add(string $nonce): bool
    {
        (new StorableText($this->db->getDriverName()))->refuseNul($nonce);

        try {
            $affected = $this->db->createCommand()->insert(
                table: $this->table,
                columns: [
                    'nonce' => $nonce,
                    'created_at' => DateTimeSerializer::format($this->clock->now()),
                ],
            )->execute();
        } catch (IntegrityException $failure) {
            if ($this->isDuplicateKey($failure)) {
                return false;
            }

            throw $failure;
        }

        // With emulated prepares pdo_pgsql answers a value that is not valid
        // UTF-8 with false instead of an error, and yiisoft/db does not look at
        // the answer. That is no replay: the nonce was never seen.
        if ($affected < 1 && $this->db->getDriverName() === 'pgsql') {
            throw new \RuntimeException('PostgreSQL did not store the nonce');
        }

        return $affected > 0;
    }

    /**
     * yiisoft/db raises an IntegrityException for every SQLSTATE HY... too: a
     * locked database, a lock wait timeout, a lost connection. None of them
     * says that the nonce is known.
     */
    private function isDuplicateKey(IntegrityException $failure): bool
    {
        $errorInfo = $failure->errorInfo ?? [];

        return match ($this->db->getDriverName()) {
            'mysql' => ($errorInfo[1] ?? null) === self::MYSQL_DUPLICATE_ENTRY,
            'pgsql' => ($errorInfo[0] ?? null) === self::PGSQL_UNIQUE_VIOLATION,
            default => str_contains((string) ($errorInfo[2] ?? ''), 'UNIQUE constraint failed'),
        };
    }

    public function deleteOlderThan(\DateTimeImmutable $threshold): int
    {
        return $this->db->createCommand()->delete(
            table: $this->table,
            condition: ['<', 'created_at', DateTimeSerializer::format($threshold)],
        )->execute();
    }
}
