# rasuvaeff/outbox-webhooks-bridge

[![Stable Version](https://img.shields.io/packagist/v/rasuvaeff/outbox-webhooks-bridge.svg)](https://packagist.org/packages/rasuvaeff/outbox-webhooks-bridge)
[![Total Downloads](https://img.shields.io/packagist/dt/rasuvaeff/outbox-webhooks-bridge.svg)](https://packagist.org/packages/rasuvaeff/outbox-webhooks-bridge)
[![Build](https://github.com/rasuvaeff/outbox-webhooks-bridge/actions/workflows/build.yml/badge.svg)](https://github.com/rasuvaeff/outbox-webhooks-bridge/actions/workflows/build.yml)
[![Static analysis](https://github.com/rasuvaeff/outbox-webhooks-bridge/actions/workflows/static-analysis.yml/badge.svg)](https://github.com/rasuvaeff/outbox-webhooks-bridge/actions/workflows/static-analysis.yml)
[![Psalm level](https://shepherd.dev/github/rasuvaeff/outbox-webhooks-bridge/level.svg)](https://shepherd.dev/github/rasuvaeff/outbox-webhooks-bridge)
[![License](https://img.shields.io/badge/license-BSD--3--Clause-blue.svg)](LICENSE.md)
[English version](README.md)

Связывает `rasuvaeff/outbox` и `rasuvaeff/webhooks` для надёжной доставки webhook-ов с
семантикой at-least-once. Каждое outbox-сообщение преобразуется в
`WebhookEvent` и отправляется на настроенные эндпоинты через инжектируемый
`WebhookDispatcher`.

> Используете AI-ассистента? В [llms.txt](llms.txt) — компактный API-справочник для LLM.

## Требования

- PHP 8.3–8.6
- `rasuvaeff/outbox` ^1.0
- `rasuvaeff/webhooks` ^1.0
- Реализация `WebhookDeliveryStorage` (например, `yii3-webhooks-db`)

## Установка

```bash
composer require rasuvaeff/outbox-webhooks-bridge
```

## Использование

### 1. Конфигурация эндпоинтов

```php
use Rasuvaeff\OutboxWebhooksBridge\ConfigWebhookEndpointProvider;
use Rasuvaeff\Webhooks\WebhookEndpoint;

$endpointProvider = new ConfigWebhookEndpointProvider(map: [
    'order.created' => [
        new WebhookEndpoint(url: 'https://partner-a.example.com/hooks', secret: 'secret-a'),
        new WebhookEndpoint(url: 'https://partner-b.example.com/hooks', secret: 'secret-b'),
    ],
    'order.paid' => [
        new WebhookEndpoint(url: 'https://partner-a.example.com/hooks', secret: 'secret-a'),
    ],
]);
```

### 2. Подключение publisher-а

```php
use Rasuvaeff\OutboxWebhooksBridge\OutboxWebhookPublisher;

$publisher = new OutboxWebhookPublisher(
    dispatcher: $dispatcher,        // your WebhookDispatcher impl
    endpointProvider: $endpointProvider,
    deliveryStorage: $deliveryStorage, // e.g. DbWebhookDeliveryStorage
);
```

### 3. Запуск процессора outbox

```php
use Rasuvaeff\Outbox\Processor;
use Rasuvaeff\Outbox\RetryPolicy;

$processor = new Processor(
    storage: $outboxStorage,
    publisher: $publisher,
    retryPolicy: new RetryPolicy(maxAttempts: 5, delaySeconds: 60),
    clock: $clock,
    types: $endpointProvider->configuredTypes(),   // только то, у чего есть эндпоинты
);

// В фоновом воркере или консольной команде:
$result = $processor->process();
```

`process()` не принимает аргументов; что забирает процессор, решает `types:`
при конструировании. Опустите его — и он заберёт **все** ожидающие сообщения
из хранилища независимо от типа; прочитайте следующий раздел, прежде чем
делать так на outbox, из которого читают другие потребители.

### Общий outbox с другими потребителями

`OutboxWebhookPublisher` считает тип без настроенных эндпоинтов доставленным:
`publish()` возвращается, `Processor` вызывает `markPublished()`, и сообщения
больше нет. Пока вебхуки — единственный потребитель, это безобидно. Но это
потеря данных, как только из того же хранилища по типу забирает другой
потребитель — например, `ClickHouseOutboxExporter` из
`rasuvaeff/yii3-outbox-clickhouse` забирает только те типы, которые
маршрутизирует, а нескоупленный `Processor` забирает всё, включая их, и
паблишер подтверждает их с нулём доставок. Ничего не логируется, ни один
алерт не срабатывает.

Ограничьте процессор типами, которыми владеет паблишер. С любым
`WebhookEndpointProvider` это один вызов — `configuredTypes()`
перечисляет каждый тип, у которого есть хотя бы один эндпоинт:

```php
$processor = new Processor(
    storage: $outboxStorage,
    publisher: $publisher,
    retryPolicy: $policy,
    clock: $clock,
    types: $endpointProvider->configuredTypes(),
);
```

Скоуп доходит до `claimReady()` хранилища, так что чужое сообщение даже не видно.
Ещё две линии обороны — на случай, когда нельзя положиться на то, что скоуп
не разойдётся с картой эндпоинтов:

- **Отдельное хранилище.** Дайте вебхук-сообщениям свою таблицу
  (`yii3-outbox-db` принимает имя через `OutboxTableName`) и запускайте этот
  `Processor` только на ней.
- **Паблишер-охранник.** Оберните `OutboxWebhookPublisher` в
  `PublisherInterface`, который бросает `PublishException` для любого типа вне
  allow-list. Такое сообщение уйдёт в retry и в итоге в `Failed`, а не будет
  молча подтверждено — видимо и восстановимо.

```php
final readonly class OwnedTypesPublisher implements PublisherInterface
{
    /** @param list<string> $types */
    public function __construct(
        private PublisherInterface $inner,
        private array $types,
    ) {}

    public function publish(OutboxMessage $message): void
    {
        if (!in_array($message->getType(), $this->types, true)) {
            throw new PublishException(
                message: sprintf('Message type "%s" is not owned by the webhook publisher', $message->getType()),
                outboxMessage: $message,
            );
        }

        $this->inner->publish($message);
    }
}
```

### Поведение

| Ситуация | Результат |
|---|---|
| Dispatcher вернул `Delivered` | Доставка сохранена; сообщение помечено как опубликованное |
| Dispatcher вернул что угодно, кроме `Delivered`, в том числе `Failed` | Доставка сохранена как `Failed`; бросается `PublishException` → outbox делает retry |
| Dispatcher бросает исключение | Бросается `PublishException` → outbox делает retry |
| Для типа нет эндпоинтов | Тихий успех (ноль доставок, сообщение опубликовано) — см. [Общий outbox](#общий-outbox-с-другими-потребителями) |
| Несколько эндпоинтов, один упал | Все получили отправку; бросается `PublishException` → retry по всем |
| Id сообщения не годится в id события | Ничего не отправлено, записи о доставке нет; окончательный `PublishException` → сообщение сразу `Failed` — см. [Id сообщений](#id-сообщений) |

Запись о доставке принадлежит publisher-у. Для каждого эндпоинта и каждого
вызова он создаёт `WebhookDelivery`, передаёт её в
`WebhookDispatcher::dispatch()` на попытку и сохраняет то, что вернулось.
Dispatcher, написанный для воркера webhooks, оставляет неудачную попытку в
`Pending`, чтобы её повторил этот воркер; здесь повторяет outbox, поэтому такая
доставка проваливает сообщение и сохраняется как `Failed`.

### Id сообщений

Id сообщения outbox становится id события вебхука. Outbox принимает любую
непустую строку, а событие — от 1 до 255 печатных символов ASCII без пробела с
краёв: id уходит в HTTP-заголовке и подписывается. Id генератора по умолчанию,
UUID, ULID и id вида `order.created:42` подходят.

Сообщение с неподходящим id помечается `Failed` на первой же попытке, а
остальной батч идёт дальше. Возврат в очередь не поможет: неверен сам id.
Запишите событие заново под допустимым id. Со `StandardWebhooksSigner` в id не
должно быть и точки: её отвергает подписчик, и сообщение повторяется, пока не
кончатся попытки.

### Retry — всё-или-ничего по эндпоинтам

У fan-out нет частичного состояния. Если тип отображается на пять эндпоинтов и
пятый упал, `publish()` бросает исключение — и outbox повторяет **сообщение**, а
не один эндпоинт. Следующая попытка снова разошлёт на все пять, поэтому четыре
уже успешных получат событие повторно.

Это осознанный выбор: мост не хранит покурсорного состояния доставки по
эндпоинтам, а добавить его — значит продублировать то, что уже пишет
`WebhookDeliveryStorage`. Но последствия придётся заложить в дизайн:

| Последствие | Что делать |
|---|---|
| Здоровые эндпоинты получают дубли всякий раз, когда падает соседний | Получатели **обязаны** дедуплицировать по id события — см. ниже. Это требование, а не рекомендация |
| В `WebhookDeliveryStorage` появляется вторая строка для эндпоинта, который уже отработал успешно | Не вешайте unique-constraint на `(event_id, endpoint_url)`. Он выстрелит duplicate-key на совершенно штатном retry, и эта ошибка проявится как сбой доставки, а не как проблема схемы |
| Один навсегда сломанный эндпоинт заставляет повторять всё сообщение | После `maxAttempts` сообщение уйдёт в `Failed` и остановится — но каждая попытка до этого переотправляет здоровым эндпоинтам. Держите `maxAttempts` низким либо выделите нестабильному эндпоинту отдельный тип сообщений, чтобы его сбои не тянули за собой соседей |

### Дедупликация по id события

Id outbox-сообщения переиспользуется как id `WebhookEvent` без изменений. При
retry — включая описанный выше «всё-или-ничего» — отправляется тот же id, и
именно это вообще делает дедупликацию на стороне получателя возможной.

Получатели обязаны строить идемпотентность на этом id. Он едет в заголовке
`X-Webhook-Id`, если ваш dispatcher подписывает через `HmacSha256Signer` из
`rasuvaeff/webhooks`; с другим dispatcher-ом убедитесь, что id как-то передаётся,
иначе получателям не по чему дедуплицировать.

Ещё две детали контракта:

- **`occurredAt` — это `createdAt` outbox-сообщения**, а не момент попытки
  доставки. Получатель, отсчитывающий SLA от `occurredAt`, отсчитывает от
  момента, когда событие произошло, — это верно, но на забитой очереди outbox
  совершенно здоровая доставка будет выглядеть просроченной. Для задержки
  доставки используйте транспортный timestamp.
- **Retry живёт в outbox, а не в `rasuvaeff/webhooks`.** `WebhookRetryPolicy` из того
  пакета здесь не используется; единственный цикл повторов — `RetryPolicy`
  процессора. Настроить оба — значит получить два расписания на одно событие.

### Собственный провайдер эндпоинтов

Реализуйте `WebhookEndpointProvider`, чтобы загружать эндпоинты из БД, кэша или
любого runtime-источника:

```php
use Rasuvaeff\OutboxWebhooksBridge\WebhookEndpointProvider;
use Rasuvaeff\Webhooks\WebhookEndpoint;

final readonly class DbWebhookEndpointProvider implements WebhookEndpointProvider
{
    public function __construct(private \PDO $db) {}

    public function getEndpointsForType(string $type): array
    {
        // SELECT url, secret FROM webhook_endpoints WHERE event_type = ? AND active
    }

    public function configuredTypes(): array
    {
        // SELECT DISTINCT event_type FROM webhook_endpoints WHERE active
    }
}
```

`configuredTypes()` — список типов сообщений, у которых есть хотя бы один
эндпоинт. Передайте его в `Processor` как `types:` — см.
[общий outbox](#общий-outbox-с-другими-потребителями). Процессор читает список
один раз, при создании: долгоживущий воркер увидит новый тип события только
после перезапуска, поэтому создавайте процессор на каждый проход, если набор
типов меняется на ходу. Пустой список не захватывает ничего: сообщения остаются
в `Pending`, пока не будет создан процессор со списком, в котором есть их тип.
Опущенный `types:` — другое дело: он захватывает все типы.

## Безопасность

- Секреты никогда не хранятся в `WebhookDelivery` (это часть `rasuvaeff/webhooks`).
- Используйте `HmacSha256Signer` (из `rasuvaeff/webhooks`) как signer вашего
  `WebhookDispatcher` для аутентификации исходящих запросов.
- Получатели должны проверять подпись через `WebhookVerifier` и использовать
  `ReplayGuard` для защиты от повторного использования nonce.
- URL эндпоинта маскируется перед тем, как попасть в сообщение
  `PublishException`. `Processor` из `rasuvaeff/outbox` пишет это сообщение в лог
  как есть, поэтому эндпоинт с токеном в query-строке (`?access_token=…`) или
  в userinfo (`https://user:pass@…`) иначе оказался бы во всех приёмниках
  логов приложения. Схема, хост, порт, путь и ключи query сохраняются —
  строка лога остаётся диагностируемой; значения query, пароль и fragment
  заменяются на `***`. Передавать учётные данные всё равно лучше заголовками
  на уровне `WebhookDispatcher`: маскирование — страховка, а не разрешение.
- Апстримная половина этого сообщения тоже вычищается. Строка сбоя выглядит как
  `<маскированный эндпоинт>: <ошибка апстрима>`, и вторую половину пишет не этот
  пакет — это `getLastError()` доставки или сообщение того, что бросил
  диспетчер. PSR-18 клиент штатно кладёт туда полный request URI
  (`cURL error 7: Failed to connect ... for https://host/e?access_token=…`),
  так что маскирования одного эндпоинта не хватило бы: учётные данные вернулись
  бы в лог. Каждый секрет, который несёт URL эндпоинта, удаляется из этого
  текста везде, где встретится, — в percent-encoded виде и без. Короткое
  значение query (`?page=1`) заставит вычистить и лишнее вокруг: из двух ошибок
  эта дешевле.

### Показ строк доставок: `UrlMasker`

`webhook_deliveries` хранит `endpoint_url` и `last_error` — оба несут секреты
эндпоинта, и всему, что их рендерит (операторская страница, админка, API), нужно
то же самое затирание, которое мост применяет к своим логам. `UrlMasker` —
публичный API ровно для этого; используйте его вместо локальной копии:

```php
use Rasuvaeff\OutboxWebhooksBridge\UrlMasker;

UrlMasker::mask('https://user:pass@host/e?access_token=secret&page=2#frag');
// 'https://user:***@host/e?access_token=***&page=***#***'

UrlMasker::scrub($delivery->lastError, $delivery->endpointUrl);
// каждый секрет URL удаляется из текста ошибки, в percent-encoded виде и без,
// а сам URL появляется в замаскированном виде
```

Оба метода — чистые статические функции; маскирование сохраняет схему, хост,
порт, путь и ключи query (вывод остаётся диагностируемым) и заменяет пароль
userinfo, значения query и фрагмент на `***`.

## Примеры

См. [`examples/`](examples/) — запускаемые скрипты.

## Разработка

```bash
docker run --rm -v "$PWD":/app -w /app composer:2 composer build
docker run --rm -v "$PWD":/app -w /app composer:2 composer cs:fix
docker run --rm -v "$PWD":/app -w /app composer:2 composer test
```

## Лицензия

BSD-3-Clause. См. [LICENSE.md](LICENSE.md).
