# rasuvaeff/yii3-webhooks-db

[![Stable Version](https://poser.pugx.org/rasuvaeff/yii3-webhooks-db/v/stable)](https://packagist.org/packages/rasuvaeff/yii3-webhooks-db)
[![Total Downloads](https://poser.pugx.org/rasuvaeff/yii3-webhooks-db/downloads)](https://packagist.org/packages/rasuvaeff/yii3-webhooks-db)
[![Build](https://github.com/rasuvaeff/yii3-webhooks-db/actions/workflows/build.yml/badge.svg)](https://github.com/rasuvaeff/yii3-webhooks-db/actions)
[![Static analysis](https://github.com/rasuvaeff/yii3-webhooks-db/actions/workflows/static-analysis.yml/badge.svg)](https://github.com/rasuvaeff/yii3-webhooks-db/actions)
[![Psalm Level](https://shepherd.dev/github/rasuvaeff/yii3-webhooks-db/level.svg)](https://shepherd.dev/github/rasuvaeff/yii3-webhooks-db)
[![License](https://poser.pugx.org/rasuvaeff/yii3-webhooks-db/license)](https://packagist.org/packages/rasuvaeff/yii3-webhooks-db)
[Русская версия](README.ru.md)

Database storage for `rasuvaeff/webhooks` deliveries and nonces: a
production-grade record of delivery attempts and atomic replay protection.

> **Using an AI coding assistant?** [llms.txt](llms.txt) contains a compact API
> reference you can share with the model.

## Requirements

- PHP 8.3+
- `rasuvaeff/webhooks` ^0.1
- `yiisoft/db` ^2.0
- `yiisoft/db-migration` ^2.1
- `psr/clock` ^1.0

## Installation

```bash
composer require rasuvaeff/yii3-webhooks-db
```

## Usage

```php
use Psr\Clock\ClockInterface;
use Rasuvaeff\Webhooks\WebhookDelivery;
use Rasuvaeff\Yii3WebhooksDb\DbNonceStorage;
use Rasuvaeff\Yii3WebhooksDb\DbWebhookDeliveryStorage;

$deliveries = new DbWebhookDeliveryStorage(db: $db);
$nonces = new DbNonceStorage(db: $db, clock: $clock);

$delivery = WebhookDelivery::create(event: $event, endpoint: $endpoint);
$deliveries->save(delivery: $delivery);
$accepted = $nonces->add(nonce: $signature->getValue());
```

Under `yiisoft/config` this package binds only `WebhookDeliveryStorage` and
`NonceStorage`.

### More than one worker

`findPending()` hands the same rows to every worker that asks and knows nothing
about backoff, so two workers deliver the same event twice and a backlog of
deliveries waiting out their backoff fills every batch while ready ones behind
them starve. `claimReady()` leases instead:

```php
$now = $clock->now();

$batch = $deliveries->claimReady(
    now: $now,
    readyThresholds: $policy->readyThresholds($now),
    maxAttempts: $policy->getMaxAttempts(),
    leaseSeconds: 300,
    limit: 100,
);

foreach ($batch as $delivery) {
    // ... deliver, then move it out of the claim:
    // $deliveries->markDelivered($delivery->withAttempt($now));
    // $deliveries->markFailed($delivery->withAttempt($now, error: $error));
    // or, for a retryable failure:
    //   $deliveries->save($delivery->withAttempt($now, error: $error));
    //   $deliveries->releaseClaim($delivery);
}
```

Ownership is a lease, not a status: a claimed delivery stays `Pending` and
becomes claimable again once `claimed_at` is older than `leaseSeconds`, so a
worker that dies strands nothing. `leaseSeconds` must outlive the slowest
delivery attempt, or two workers get the same delivery. A delivery that is out
of attempts **is** handed out — nothing else could ever mark it `Failed`.

That duplicate is all an overrun costs. Each claimed copy carries the token
`claimReady()` wrote into `claimed_by`, and `save()`, `markDelivered()`,
`markFailed()` and `releaseClaim()` of a claimed copy add `claimed_by = :token`
to their `UPDATE`: once another worker has claimed the row, the late worker can
neither free its lease nor write an older attempt count over a newer one. A
claimed copy is never inserted; a copy without a token (from `findPending()`,
`getById()` or a new delivery) is upserted as before.

**An empty answer means nothing was ready.** When another worker takes every
row a claim has chosen, `claimReady()` chooses again, up to 100 times. Inside
your own transaction it does so up to five times, because under REPEATABLE READ
the transaction keeps seeing the same rows: there an empty answer may also mean
that other workers were faster.

`readyThresholds()` comes from `WebhookRetryPolicy` in `rasuvaeff/webhooks`;
the backoff rule is the core's and is never re-derived here. Each key governs
every attempt count from itself up to the next key, so a map built by hand may
skip counts without stranding the deliveries that land on them.

`claimReady()` and `releaseClaim()` are part of `WebhookDeliveryStorage` in the
core, so a worker needs no `instanceof` check before it claims.

### Retention

Nothing else in this package removes a delivery row, so the table grows for as
long as the application runs:

```php
$deleted = $deliveries->deleteOlderThan(new DateTimeImmutable('-90 days'));
```

The default statuses are the terminal ones. Passing `WebhookDeliveryStatus::Pending`
deletes work that was never done — a decision the caller has to make out loud.

## Migration

Register the bundled migration
(`Rasuvaeff\Yii3WebhooksDb\Migration\M260612000000CreateWebhookTables`)
**by namespace** — no vendor paths:

```php
// config/common/di/migration.php
use Yiisoft\Db\Migration\Service\MigrationService;

return [
    MigrationService::class => [
        'setSourceNamespaces()' => [['App\\Migration', 'Rasuvaeff\\Yii3WebhooksDb\\Migration']],
    ],
];
```

```bash
./yii migrate:up
```

Three migrations live in that namespace, in order:

| Migration | What it does |
|---|---|
| `M260612000000CreateWebhookTables` | creates both tables |
| `M260822120000AddDeliveryClaimColumns` | adds the `claimed_at` / `claimed_by` columns `claimReady()` needs |
| `M261225000000CompareWebhookKeysByBytes` | MySQL and MariaDB only: turns the delivery `id` and the `nonce` into `VARBINARY`, so they compare byte for byte |

An installation that already ran the earlier ones only gets the rest. `down()`
of `M260822120000AddDeliveryClaimColumns` works on MySQL and PostgreSQL only —
`yiisoft/db-sqlite` cannot drop a column. `down()` of
`M261225000000CompareWebhookKeysByBytes` keeps the binary columns: back under a
collation, values that differ only in case would collide on the primary key.

#### Delivery ids and nonces compare byte for byte

`d-A` and `d-a` are two deliveries, `Nonce-A` and `nonce-a` are two nonces.
PostgreSQL and SQLite always compared this way. On MySQL and MariaDB a
`VARCHAR` compares by the collation of the server, which ignores case and
accents (on MariaDB trailing spaces too), so before
`M261225000000CompareWebhookKeysByBytes` saving `d-a` overwrote `d-A`, and a
nonce that differed from a known one only in case was refused as a replay. The
migration rebuilds each table once (see UPGRADE.md) and skips a column that is
no longer a `VARCHAR`.

`yiisoft/db-migration` resolves the migration through `Injector::make()`, so
it picks up the table-name value objects from the container the same way the
storages do — no manual wiring needed beyond `setSourceNamespaces()` above.

Set the table names in params — the same values reach the migration **and**
both storages (as `WebhookDeliveryTableName` / `WebhookNonceTableName`):

```php
// config/common/params.php
'rasuvaeff/yii3-webhooks-db' => [
    'deliveryTable' => 'my_webhook_deliveries',
    'nonceTable' => 'my_webhook_nonces',
    'table_prefix' => '',   // prepended to both; e.g. 'rsv_' → rsv_my_webhook_deliveries
],
```

Index names follow the table names, so two installations can share one
PostgreSQL schema — index names are unique per schema there, not per table.

> **Do not configure the migration through the DI container.**
> `M...::class => ['__construct()' => [...]]` does not work: the migration is
> built by `Injector::make()`, which resolves arguments by type and never reads
> a container definition keyed by the migration's own class. Worse, adding that
> definition makes the container fatal at build time in **every** request,
> because the class is not autoloadable until the migration runner requires it.
> That recipe was documented in 1.x; it never worked.

## API reference

### DbWebhookDeliveryStorage

| Method | Description |
|---|---|
| `save(delivery)` | Inserts the delivery, or updates the attempt state of one already stored; never writes the status of an existing row. `false` when the copy's lease is no longer the current one and nothing was written |
| `findPending(limit)` | Returns pending deliveries, oldest first — no lease, no backoff |
| `claimReady(now, readyThresholds, maxAttempts, leaseSeconds?, limit?)` | Leases the ready deliveries to this worker alone |
| `releaseClaim(delivery)` | Gives a lease back early; false when there was none |
| `markDelivered(delivery)` | Stores the delivery as succeeded, if it is still pending; `true` when it did |
| `markFailed(delivery)` | Stores the delivery as failed, if it is still pending; `true` when it did |
| `deleteOlderThan(threshold, ...statuses)` | Deletes deliveries created before the threshold; returns the row count. The terminal statuses are the default — passing statuses explicitly can include `Pending`, which deletes work that was never done |
| `getById(id)` | Loads a delivery by id |

### DbNonceStorage

| Method | Description |
|---|---|
| `has(nonce)` | Whether the nonce is already known |
| `add(nonce)` | Atomic insert; returns false on a duplicate |
| `deleteOlderThan(threshold)` | Drops stale nonces for retention cleanup |

## Security

- `DbNonceStorage::add()` relies on the primary key and catches duplicate-key
  errors — that is what makes replay protection atomic instead of a
  check-then-write race. Any other failure of the database is thrown: answer
  the sender with an error, so that the webhook is sent again.
- `DbWebhookDeliveryStorage` persists `WebhookDelivery` fields only; endpoint
  secrets are never stored.
- An error text may quote the receiver's response, so it is made to fit the
  column instead of refusing the outcome: on PostgreSQL, MySQL and MariaDB
  invalid UTF-8 becomes U+FFFD, on PostgreSQL a NUL byte too, and on MySQL and
  MariaDB the text ends at 65,535 bytes.
- PostgreSQL would cut a text value at a NUL byte. An id, an event, a URL or a
  nonce with one is refused with `InvalidArgumentException`.
- Keep nonce rows for at least the webhook timestamp tolerance window: prune
  them sooner and a replay becomes possible again.
- With more than one worker, use `claimReady()`. `findPending()` gives every
  worker the same rows, and the receiver sees the same event delivered twice.
- `endpoint_url` is stored verbatim. `WebhookEndpoint` refuses credentials in the
  URL, so nothing new can put a secret there — but rows written by an older core
  version may still carry `https://user:pass@host/`. Audit the column once and
  rewrite what you find; use endpoint `headers` for authentication, they never
  reach the database.

## Examples

See [examples/](examples/) for a runnable SQLite example.

## Development

```bash
make install
make build
make cs-fix
make test
make test-coverage
make mutation
make release-check
```

`tests/Integration/CrossDatabaseMigrationTest.php` applies both migrations, up
and down, and drives both storages (upsert, claim and its fence, nonce
uniqueness) on a live MySQL, MariaDB or PostgreSQL server when
`WEBHOOKS_TEST_DB` is `mysql`, `mariadb` or `pgsql`; CI runs all three. It
connects to `127.0.0.1` (database `webhooks`, password `webhooks`, users `root`
/ `postgres`); `WEBHOOKS_TEST_MYSQL_PORT`, `WEBHOOKS_TEST_MARIADB_PORT` and
`WEBHOOKS_TEST_PGSQL_PORT` override the ports 3306, 3307 and 5432.

## License

BSD-3-Clause. See [LICENSE.md](LICENSE.md).
