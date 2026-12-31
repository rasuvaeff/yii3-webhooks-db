# Changelog

## 6.0.2 — 2026-12-31

- **Fixed:** an error text the database refuses made a webhook go out for ever. A receiver's response cut inside a character, or longer than 65,535 bytes on MySQL and MariaDB, made `save()` and `markFailed()` throw, so the attempt never counted. The text is made to fit the column now: invalid UTF-8 becomes U+FFFD, on PostgreSQL a NUL byte too, and MySQL and MariaDB get the first 65,535 bytes (#40).
- **Fixed:** on PostgreSQL an id, an event, a URL or a nonce with a NUL byte was cut at the byte without an error, so a new nonce could be refused as a replay. Such a value is refused with `InvalidArgumentException` (#40).
- **Fixed:** with emulated prepares on PostgreSQL a statement the driver refused counted as done: `save()` returned `true` with nothing stored, and a new nonce was reported as a replay. That is a `RuntimeException` now (#40).
- **Fixed:** `claimReady()` answered with an empty list while deliveries were ready when another worker took every row it had chosen. It chooses again, up to 100 times; inside the caller's transaction the limit is five (#40).

## 6.0.1 — 2026-12-31

- **Fixed:** `DbNonceStorage::add()` returned `false`, a replay, for any failure that yiisoft/db raises as `IntegrityException`: a locked SQLite database, a lock wait timeout, a lost connection. `ReplayGuard` then refused a webhook that had never been seen. Only a duplicate key is a replay now, any other failure is thrown (#38).

## 6.0.0 — 2026-12-25

See UPGRADE.md. No migration: the tables are unchanged.

- **Breaking: needs `rasuvaeff/webhooks` ^1.0; `save()`, `markDelivered()` and `markFailed()` return `bool`** — whether the write landed. The storage has always dropped a write whose claim token is no longer the current lease; now the caller is told. On MySQL and MariaDB a `save()` that changes nothing still answers `true` while the lease holds: those servers count changed rows, not matched ones, so the storage looks the lease up in that case.
- **Breaking: a `limit` below 1 claims and lists nothing.** A negative limit meant "no limit" to the query builder, so `findPending(-1)` returned every pending delivery and `claimReady(limit: -1)` leased them all.
- The contract suite is `rasuvaeff/webhooks-testing` ^0.2: 48 scenarios.

## 5.1.0 — 2026-12-25

See UPGRADE.md.

- Fixed: on MySQL and MariaDB delivery ids and nonces that differ only in case or accents (on MariaDB in trailing spaces too) were the same value, because a `VARCHAR` compares by the collation of the server. Saving the delivery `d-a` **silently overwrote** `d-A`, and a nonce that differed from a known one only in case was refused as a replay. The new migration `M261225000000CompareWebhookKeysByBytes` turns `id` of the delivery table and `nonce` of the nonce table into `VARBINARY` on both servers; it skips a column that is no longer a `VARCHAR` and does nothing on PostgreSQL and SQLite, which always compared bytes. It rebuilds each table once (#33).
- The storages are now checked against the 46 contract scenarios of `rasuvaeff/webhooks-testing`, on SQLite in the build and on MySQL, MariaDB and PostgreSQL in CI.


See UPGRADE.md.

- **Breaking:** the core is now `rasuvaeff/webhooks` ^0.1 (namespace `Rasuvaeff\Webhooks`) instead of `rasuvaeff/yii3-webhooks`. This package keeps its name, namespace, tables and migrations.
- **Breaking:** `DbWebhookDeliveryStorage` no longer declares `ClaimingDeliveryStorage`: the interface is gone, `claimReady()` and `releaseClaim()` are part of `WebhookDeliveryStorage`. Behaviour is unchanged.
- Migrations and both storages are now tested on MySQL 8.4, MariaDB 11.8 and PostgreSQL 17 (`CrossDatabaseMigrationTest`, CI job `database-integration`), including the claim fence of 4.0.0. Until now only SQLite ran them. No `src/` changes.

## 4.0.0 — 2026-12-03

- **Fixed:** claimed writes are fenced on `claimed_by` (#27, rasuvaeff/yii3-webhooks#38). `claimReady()` returns each delivery with the token it wrote (`withClaimToken()`), and `save()`, `markDelivered()`, `markFailed()` and `releaseClaim()` of a claimed copy update only `WHERE claimed_by = :token`, so a worker whose lease overran and was taken over can no longer free the new holder's lease or write its older attempt state over a newer one. A claimed copy is never inserted. Unclaimed copies behave as before. No migration: the column and its index exist since 3.0.0.
- **Changed:** requires `rasuvaeff/yii3-webhooks` `^3.0`.
- Mutation testing now counts uncovered code (`--with-uncovered`, template mutator settings): overall MSI 98% before the change, 100% after, against `minMsi` 100. `DbWebhookDeliveryStorage::findPending()` signature reformatted to one parameter per line (no behaviour change) so the template ignore pattern matches its `$limit = 100` default. No tests added.

## 3.0.0 — 2026-08-22

**Breaking.** See [UPGRADE.md](UPGRADE.md): this release requires
`rasuvaeff/yii3-webhooks` ^2.0, needs a schema migration, and changes what
`save()` writes. The backward-compatibility check reports none of that — it
compares PHP signatures, and the breaks here are in the required core version,
in the schema and in behaviour.

- **Breaking (dependency).** `rasuvaeff/yii3-webhooks` is now required at ^2.0,
  up from ^1.0. `DbWebhookDeliveryStorage` declares `ClaimingDeliveryStorage`,
  the interface 2.0.0 introduces, and a worker takes the claiming path only for
  a storage that declares it — the core detects it with `instanceof` and nothing
  else. Upgrade the core first; this package cannot be installed beside a 1.x
  core any more.
- `DbWebhookDeliveryStorage::claimReady()` and `releaseClaim()`: lease-based
  claiming, so two workers polling the same table no longer hand the same
  delivery to both — for as long as the lease holds. A lease that expires before
  its worker finishes is exactly what makes the delivery claimable again, so
  `leaseSeconds` must outlive the slowest delivery attempt; set it too short and
  a second worker re-claims a delivery still in flight and the receiver sees the
  event twice. The claim also filters by readiness — a backlog of deliveries
  waiting out their backoff no longer fills every batch while the ready ones
  behind them starve — and it deliberately hands out deliveries that are out of
  attempts, because nothing else could ever mark them `Failed`.
- Ownership is a lease, not a status: a claimed delivery stays `pending`, the
  claim writes only the `claimed_at` / `claimed_by` columns, and the delivery
  becomes claimable again once `claimed_at` is older than `leaseSeconds` — a
  worker that dies strands nothing.
- Each `readyThresholds` key governs every attempt count from itself up to the
  next key, rather than that one count alone. A map that skips a count — legal,
  since callers may build one by hand — used to leave a delivery on the skipped
  count matching no branch at all: never ready, never exhausted, stuck `pending`
  for good.
- **Breaking (schema).** New migration `M260822120000AddDeliveryClaimColumns`
  adds the nullable `claimed_at` / `claimed_by` columns the claim needs, plus an
  index on `claimed_by`. Apply it before deploying code that calls
  `claimReady()` — see [UPGRADE.md](UPGRADE.md). Rolling it back works on MySQL
  and PostgreSQL only: `yiisoft/db-sqlite` cannot drop a column.
- **Breaking (behaviour).** `save()` no longer writes the `status` of a delivery
  that already exists. The upsert used to overwrite every column, so a worker
  that lost the race and still held a stale `pending` copy put a finished
  delivery back into the queue and the webhook went out again. Status is now
  written by `markDelivered()`/`markFailed()` alone, and lease ownership by the
  claim; the attempt state is still written by `save()`.
- `markDelivered()`/`markFailed()` clear the lease on the terminal transition, so
  a finished row never looks busy to whoever reads the table.
- `DbWebhookDeliveryStorage::deleteOlderThan()`: retention for the delivery
  table, which previously had no supported way to remove finished rows at all —
  only hand-written SQL around the package. Terminal statuses by default; the
  existing `(status, created_at)` index serves the query.
- Tooling: `rasuvaeff/rector-named-literals` in `require-dev` and its rule in
  `rector.php`; the mutation job in CI has its own narrow paths filter, so a
  documentation change no longer pays a full mutation run.

## 2.0.2 — 2026-08-04

### Fixed

- Require `yiisoft/db-migration` ^2.1, which fixes `setSourceNamespaces()` matching a sibling namespace as a parent (upstream [yiisoft/db-migration#350](https://github.com/yiisoft/db-migration/pull/350)). Drop the manual `Injector::make()` migration workaround from both READMEs.

## 2.0.1 — 2026-08-01

- Docs: the documented `setSourceNamespaces()` migration registration does not
  find the bundled migration and never has — `yiisoft/db-migration` matches the
  PSR-4 map by string prefix and resolves into the core package, so
  `./yii migrate:up` exits 0 having created nothing. Both READMEs now say so and
  give a working `Injector`-based recipe until the upstream fix ships.

## 2.0.0 — 2026-07-25

**Breaking.** See [UPGRADE.md](UPGRADE.md) — an installation that already
applied the migration must rewrite one row in the `migration` table.

- The bundled migration moved to `Rasuvaeff\Yii3WebhooksDb\Migration\M260612000000CreateWebhookTables`
  (`src/Migration/`, PSR-4 autoloaded) from a global class in `migrations/`.
  Register it with `setSourceNamespaces()` instead of a `vendor/` path. Being
  autoloadable is what makes it safe to reference in DI at all: with the old
  global class, adding any container definition for it made
  `Yiisoft\Di\Container` fatal at build time in every request, because
  `new ReflectionClass()` ran before the migration runner had required the file.
- **The documented way to rename the table never worked.**
  `M...::class => ['__construct()' => ['table' => ...]]` is ignored:
  `yiisoft/db-migration` builds migrations through `Injector::make()`, which
  resolves arguments by name or type from the container and does not read
  definitions keyed by the migration's class — and a scalar `string $table` has
  no type to resolve. Users following the README silently got the default name.
- The table names are now typed value objects that `Injector` *can* resolve,
  built by `config/di.php` from params. One source of truth: the migration and
  `DbWebhookDeliveryStorage` cannot disagree any more (in 1.x the runtime read params while the
  migration used its own default, so configuring params pointed the runtime at a
  table the migration had never created).
- New `table_prefix` param, prepended to both `deliveryTable` and `nonceTable`
  — a single place to keep package tables out of the way of an application's
  own.
- Two value objects, one per table (`WebhookDeliveryTableName`,
  `WebhookNonceTableName`), matching the two existing params keys. A single
  `table_prefix` applies to both.
- All three index names are derived from their table's name. Unchanged for the
  default names; in PostgreSQL, where index names are unique per schema rather
  than per table, hard-coded names collided between two installations sharing a
  schema.
- The identifier regex, previously duplicated in both storages, now lives only
  in the value objects.


## 1.0.1 — 2026-06-27

- Migrate test suite from PHPUnit to Testo. Internal change, no public API impact.

## 1.0.0 — 2026-06-19

- Initial database-backed delivery and nonce storage for yii3-webhooks.

