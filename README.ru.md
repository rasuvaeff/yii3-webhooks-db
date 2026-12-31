# rasuvaeff/yii3-webhooks-db

[![Stable Version](https://poser.pugx.org/rasuvaeff/yii3-webhooks-db/v/stable)](https://packagist.org/packages/rasuvaeff/yii3-webhooks-db)
[![Total Downloads](https://poser.pugx.org/rasuvaeff/yii3-webhooks-db/downloads)](https://packagist.org/packages/rasuvaeff/yii3-webhooks-db)
[![Build](https://github.com/rasuvaeff/yii3-webhooks-db/actions/workflows/build.yml/badge.svg)](https://github.com/rasuvaeff/yii3-webhooks-db/actions)
[![Static analysis](https://github.com/rasuvaeff/yii3-webhooks-db/actions/workflows/static-analysis.yml/badge.svg)](https://github.com/rasuvaeff/yii3-webhooks-db/actions)
[![Psalm Level](https://shepherd.dev/github/rasuvaeff/yii3-webhooks-db/level.svg)](https://shepherd.dev/github/rasuvaeff/yii3-webhooks-db)
[![License](https://poser.pugx.org/rasuvaeff/yii3-webhooks-db/license)](https://packagist.org/packages/rasuvaeff/yii3-webhooks-db)
[English version](README.md)

База данных для хранения доставок и nonce в `rasuvaeff/webhooks`.
Обеспечивает production-хранилище попыток доставки и атомарную защиту от повторного воспроизведения.

> Используете AI-ассистента для написания кода? В [llms.txt](llms.txt) есть компактный справочник по API.

## Требования

- PHP 8.3+
- `rasuvaeff/webhooks` ^0.1
- `yiisoft/db` ^2.0
- `yiisoft/db-migration` ^2.1
- `psr/clock` ^1.0

## Установка

```bash
composer require rasuvaeff/yii3-webhooks-db
```

## Использование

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

При использовании `yiisoft/config` этот пакет биндит только `WebhookDeliveryStorage` и `NonceStorage`.

### Больше одного worker-а

`findPending()` отдаёт одни и те же строки каждому, кто спросит, и ничего не
знает про backoff: два worker-а доставят одно событие дважды, а бэклог доставок,
ожидающих backoff, займёт всю пачку, пока готовые за ними голодают.
`claimReady()` вместо этого захватывает строки в аренду:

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
    // ... доставить, затем вывести из захвата:
    // $deliveries->markDelivered($delivery->withAttempt($now));
    // $deliveries->markFailed($delivery->withAttempt($now, error: $error));
    // либо, при повторяемой ошибке:
    //   $deliveries->save($delivery->withAttempt($now, error: $error));
    //   $deliveries->releaseClaim($delivery);
}
```

Владение — это аренда, а не статус: захваченная доставка остаётся `Pending` и
снова становится доступной, как только `claimed_at` старше `leaseSeconds`, —
умерший worker не оставляет ничего в состоянии, из которого нет выхода.
`leaseSeconds` обязан переживать самую медленную попытку доставки, иначе одну
доставку получат два worker-а. Доставка, исчерпавшая попытки, **выдаётся** —
ничто иное не сможет пометить её `Failed`.

Этим дублем overrun и ограничивается. Каждая захваченная копия несёт токен,
который `claimReady()` записал в `claimed_by`, и `save()`, `markDelivered()`,
`markFailed()` и `releaseClaim()` для захваченной копии добавляют
`claimed_by = :token` в свой `UPDATE`: после того как строку захватил другой
worker, опоздавший не может ни снять его аренду, ни записать старый счётчик
попыток поверх нового. Захваченная копия никогда не вставляется; копия без
токена (из `findPending()`, `getById()` или новая доставка) сохраняется upsert-ом,
как раньше.

**Пустой ответ означает, что готовых строк не было.** Если другой воркер забрал
все выбранные строки, `claimReady()` выбирает снова, до 100 раз. Внутри вашей
транзакции — до пяти раз, потому что при REPEATABLE READ транзакция всё время
видит одни и те же строки: там пустой ответ может значить и то, что другие
воркеры успели раньше.

`readyThresholds()` приходит из `WebhookRetryPolicy` пакета
`rasuvaeff/webhooks`: правило backoff принадлежит ядру и здесь не
пересчитывается. Каждый ключ действует на все счётчики попыток от себя до
следующего ключа, поэтому карта, собранная руками, может пропускать значения —
доставки с такими счётчиками не застрянут.

`claimReady()` и `releaseClaim()` входят в `WebhookDeliveryStorage` ядра,
поэтому воркеру не нужна проверка `instanceof` перед захватом.

### Удержание записей

Больше ничто в этом пакете не удаляет строки доставок — таблица растёт всё
время, пока живёт приложение:

```php
$deleted = $deliveries->deleteOlderThan(new DateTimeImmutable('-90 days'));
```

По умолчанию удаляются только терминальные статусы. Передача
`WebhookDeliveryStatus::Pending` удалит работу, которая так и не была сделана, —
это решение вызывающий обязан принять вслух.

## Миграция

Регистрируйте поставляемую миграцию
(`Rasuvaeff\Yii3WebhooksDb\Migration\M260612000000CreateWebhookTables`)
**по namespace** — без путей в `vendor/`:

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

В этом namespace живут три миграции, по порядку:

| Миграция | Что делает |
|---|---|
| `M260612000000CreateWebhookTables` | создаёт обе таблицы |
| `M260822120000AddDeliveryClaimColumns` | добавляет колонки `claimed_at` / `claimed_by`, нужные `claimReady()` |
| `M261225000000CompareWebhookKeysByBytes` | только MySQL и MariaDB: переводит `id` доставки и `nonce` в `VARBINARY`, чтобы они сравнивались побайтно |

Инсталляция, уже накатившая первые, получит только остальные. `down()` у
`M260822120000AddDeliveryClaimColumns` работает только на MySQL и PostgreSQL —
`yiisoft/db-sqlite` не умеет удалять колонки. `down()` у
`M261225000000CompareWebhookKeysByBytes` оставляет двоичные колонки: под collation
значения, отличающиеся только регистром, столкнулись бы на первичном ключе.

#### Id доставок и nonce сравниваются побайтно

`d-A` и `d-a` — две доставки, `Nonce-A` и `nonce-a` — два nonce. PostgreSQL и
SQLite всегда сравнивали так. В MySQL и MariaDB `VARCHAR` сравнивается по
collation сервера, которая не различает регистр и диакритику (в MariaDB ещё и
пробелы в конце), поэтому до `M261225000000CompareWebhookKeysByBytes` сохранение
`d-a` перезаписывало `d-A`, а nonce, отличавшийся от известного только
регистром, отклонялся как повтор. Миграция перестраивает каждую таблицу один
раз (см. UPGRADE.md) и пропускает колонку, которая уже не `VARCHAR`.

`yiisoft/db-migration` строит миграцию через `Injector::make()`, поэтому она
получает value object'ы имён таблиц из контейнера так же, как и хранилища —
никакой ручной проводки сверх `setSourceNamespaces()` выше не нужно.

Имена таблиц задаются в params — те же значения получают и миграция, и оба
хранилища (через `WebhookDeliveryTableName` / `WebhookNonceTableName`):

```php
// config/common/params.php
'rasuvaeff/yii3-webhooks-db' => [
    'deliveryTable' => 'my_webhook_deliveries',
    'nonceTable' => 'my_webhook_nonces',
    'table_prefix' => '',   // добавляется к обоим; например 'rsv_' → rsv_my_webhook_deliveries
],
```

Имена индексов следуют за именами таблиц, поэтому две инсталляции могут делить
одну схему PostgreSQL — там имена индексов уникальны в пределах схемы, а не
таблицы.

> **Не настраивайте миграцию через DI-контейнер.**
> `M...::class => ['__construct()' => [...]]` не работает: миграцию создаёт
> `Injector::make()`, который резолвит аргументы по типу и никогда не читает
> определение контейнера по имени класса самой миграции. Хуже того, добавление
> такого определения роняет контейнер на этапе сборки в **каждом** запросе,
> потому что класс не автозагружается, пока его не подключит раннер миграций.
> Этот рецепт был описан в 1.x и никогда не работал.

## Справочник API

### DbWebhookDeliveryStorage

| Метод | Описание |
|---|---|
| `save(delivery)` | Вставляет доставку либо обновляет состояние попыток уже сохранённой; статус существующей строки не пишет никогда. `false`, если захват копии уже не текущий и ничего не записано |
| `findPending(limit)` | Возвращает ожидающие доставки, старейшие первыми — без аренды и без учёта backoff |
| `claimReady(now, readyThresholds, maxAttempts, leaseSeconds?, limit?)` | Захватывает готовые доставки в аренду этого worker-а |
| `releaseClaim(delivery)` | Досрочно возвращает аренду; false, если её не было |
| `markDelivered(delivery)` | Сохраняет доставку как успешную, если она ещё `Pending`; `true`, если сохранил |
| `markFailed(delivery)` | Сохраняет доставку как неуспешную, если она ещё `Pending`; `true`, если сохранил |
| `deleteOlderThan(threshold, ...statuses)` | Удаляет доставки, созданные раньше порога; возвращает число строк. По умолчанию — терминальные статусы; явно переданные могут включать `Pending`, и тогда удалится работа, которая так и не была сделана |
| `getById(id)` | Загружает доставку по ID |

### DbNonceStorage

| Метод | Описание |
|---|---|
| `has(nonce)` | Проверяет, существует ли nonce |
| `add(nonce)` | Атомарная вставка; возвращает false при дубликате |
| `deleteOlderThan(threshold)` | Удаляет устаревшие nonce для очистки по сроку хранения |

## Безопасность

- `DbNonceStorage::add()` опирается на первичный ключ и перехватывает ошибки дублирования ключа. Любой другой сбой базы бросается: ответьте отправителю ошибкой, чтобы он прислал webhook ещё раз.
- `DbWebhookDeliveryStorage` сохраняет только данные `WebhookDelivery`, секреты endpoint'ов не хранятся.
- Текст ошибки может цитировать ответ получателя, поэтому он приводится к тому,
  что вмещает колонка, а не срывает запись исхода: в PostgreSQL, MySQL и MariaDB
  неверный UTF-8 заменяется на U+FFFD, в PostgreSQL и нулевой байт, а в MySQL и
  MariaDB текст обрезается до 65 535 байт.
- PostgreSQL обрезал бы текст на нулевом байте. Id, событие, адрес или nonce с
  таким байтом отклоняется с `InvalidArgumentException`.
- Держите записи nonce не менее времени, равного допустимому окну временно́й метки webhook'а.
- При более чем одном worker-е используйте `claimReady()`. `findPending()` выдаёт
  всем одни и те же строки, и получатель увидит одно событие дважды.
- `endpoint_url` хранится дословно. `WebhookEndpoint` больше не принимает
  credentials в URL, так что новых секретов там не появится, — но строки,
  записанные старой версией ядра, могут содержать `https://user:pass@host/`.
  Проверьте колонку один раз и перепишите найденное; для аутентификации есть
  `headers` endpoint-а, они в базу не попадают.

## Примеры

Смотрите [examples/](examples/) для запускаемого примера на SQLite.

## Разработка

```bash
make install
make build
make cs-fix
make test
make test-coverage
make mutation
make release-check
```

`tests/Integration/CrossDatabaseMigrationTest.php` накатывает и откатывает обе
миграции и прогоняет оба хранилища (upsert, захват и его fencing, уникальность
nonce) на живом сервере MySQL, MariaDB или PostgreSQL, когда `WEBHOOKS_TEST_DB`
равен `mysql`, `mariadb` или `pgsql`; CI гоняет все три. Подключение к
`127.0.0.1` (база `webhooks`, пароль `webhooks`, пользователи `root` /
`postgres`); `WEBHOOKS_TEST_MYSQL_PORT`, `WEBHOOKS_TEST_MARIADB_PORT` и
`WEBHOOKS_TEST_PGSQL_PORT` переопределяют порты 3306, 3307 и 5432.

## Лицензия

BSD-3-Clause. Смотрите [LICENSE.md](LICENSE.md).
