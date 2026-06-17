# Сервис уведомлений

Laravel API для массовой отправки SMS и email с приоритетными очередями RabbitMQ, хранением статусов в PostgreSQL и идемпотентностью на Redis.

## Запуск проекта

```bash
docker compose up -d --build
```

| Сервис | URL |
|--------|-----|
| API | http://localhost:8080/api/health |
| OpenAPI (Scramble) | http://localhost:8080/docs/api |
| RabbitMQ UI | http://localhost:15672 (`guest` / `guest`) |

Миграции (автоматически при старте контейнера `app` через entrypoint):

```bash
docker compose exec app php artisan migrate
```

## Архитектура

### Почему RabbitMQ (а не Kafka)

RabbitMQ подходит для модели **очереди задач**: принять задачу → воркер отправляет → обновить статус. Встроенные приоритетные очереди, dead-letter exchanges и зрелая интеграция с Laravel (`vladimir-yuldashev/laravel-queue-rabbitmq`). Kafka лучше для потоковой обработки событий и replay в масштабе; для этого сценария она добавляет операционную сложность без выгоды.

### Топология RabbitMQ

```mermaid
flowchart LR
    API[Laravel API] --> EX[notifications.exchange]
    EX --> QC[notification.critical]
    EX --> QM[notification.marketing]
    QC -->|DLX| DLX[notifications.dlx]
    QM -->|DLX| DLX
    DLX --> QF[notification.failed]
    QC --> WC[worker-critical]
    QM --> WM[worker-marketing]
    P[Twilio / SendGrid] -->|webhook| API
```

| Очередь | Воркер | Назначение |
|---------|--------|------------|
| `notification.critical` | `worker-critical` | OTP, срочные SMS |
| `notification.marketing` | `worker-marketing` | Рассылки |
| `notification.failed` | `worker-failed` | DLQ после исчерпания повторов |

Инициализация топологии: `php artisan rabbitmq:setup-topology` (выполняется при старте контейнера).

### Автомасштабирование critical-воркеров

Скрипт `scripts/autoscale-critical-workers.sh` опрашивает RabbitMQ Management API и меняет число реплик `worker-critical` через Docker Compose.

```bash
# один проход (удобно для cron)
make autoscale-critical

# фоновый цикл
make autoscale-critical-daemon
```

| Переменная | По умолчанию | Описание |
|------------|--------------|----------|
| `MIN_REPLICAS` | `1` | Минимум воркеров |
| `MAX_REPLICAS` | `10` | Максимум воркеров |
| `TARGET_MESSAGES_PER_REPLICA` | `30` | Целевая длина очереди на одну реплику |
| `COOLDOWN_SECONDS` | `120` | Пауза между изменениями масштаба |
| `SCALE_DOWN_IDLE_SECONDS` | `300` | Сколько держать очередь пустой перед уменьшением |
| `POLL_INTERVAL_SECONDS` | `30` | Интервал опроса в режиме `MODE=loop` |
| `RABBITMQ_MANAGEMENT_HOST` | `localhost` | Хост management API (с хоста, не из контейнера) |

Формула: `desired = ceil((ready + unacked) / TARGET_MESSAGES_PER_REPLICA)`, с ограничением `MIN`…`MAX`. При пустой очереди — сжатие до `MIN_REPLICAS` после `SCALE_DOWN_IDLE_SECONDS`.

Каждая реплика регистрируется в RabbitMQ с уникальным именем `critical-<hostname>`.

Пример cron (каждую минуту):

```bash
* * * * * cd /path/to/project && ./scripts/autoscale-critical-workers.sh >> /var/log/autoscale-critical.log 2>&1
```

### Жизненный цикл статуса

`queued` → `sent` → `delivered` | `rejected`

| Статус | Значение |
|--------|----------|
| `queued` | Принято, ожидает обработки воркером |
| `sent` | Передано провайдеру (Twilio / SendGrid) |
| `delivered` | Доставка подтверждена (SMS: немедленный статус Twilio; email: webhook SendGrid) |
| `rejected` | Постоянная ошибка или исчерпаны повторы |

### Провайдеры (Twilio + SendGrid SDK)

Режим задаётся переменной `NOTIFICATION_PROVIDERS_MODE`:

| Режим | Поведение |
|-------|-----------|
| `mock` (по умолчанию) | `MockTwilioSmsProvider` / `MockSendGridEmailProvider` — без сети, учётные данные не нужны |
| `real` | Официальные SDK с `TWILIO_*` и `SENDGRID_*` из `.env` |

```env
NOTIFICATION_PROVIDERS_MODE=mock   # локальная разработка, Docker
NOTIFICATION_PROVIDERS_MODE=real   # production
```

| Канал | Реализация (mode=real) |
|-------|------------------------|
| `sms` | `TwilioSmsProvider` → `$client->api->v2010->account->messages->create(...)` |
| `email` | `SendGridEmailProvider` → `$sendGrid->send($mail)` |

| Канал | Доставка |
|-------|----------|
| `sms` | `sent` → опционально сразу `delivered` при `TWILIO_IMMEDIATE_DELIVERY=true` |
| `email` | `sent` → `delivered` через webhook провайдера (`SimulateProviderWebhookJob` в dev, реальный webhook в prod) |

В тестах провайдеры дополнительно мокаются через `$this->mock()` — см. `tests/Concerns/MocksNotificationProviders.php`.

### Идемпотентность и семантика exactly-once

1. **API**: опциональный заголовок `Idempotency-Key` → блокировка в Redis + уникальный `notification_batches.idempotency_key`
2. **БД**: уникальная пара `(batch_id, subscriber_id)` — одно уведомление на подписчика в рамках батча
3. **Воркер**: пропускает отправку, если статус уже `sent` / `delivered` / `rejected`

Повторный bulk-запрос с тем же ключом → `200 OK` с существующим `batch_id`, новые задачи не создаются.

## API

| Метод | Путь | Описание |
|-------|------|----------|
| `GET` | `/api/health` | Проверка работоспособности |
| `POST` | `/api/v1/notifications/bulk` | Массовая отправка |
| `GET` | `/api/v1/subscribers/{subscriber}/notifications` | История и статусы подписчика (`subscriber` = телефон или email) |
| `POST` | `/api/v1/webhooks/provider` | Отчёт о доставке от провайдера |

### Массовая отправка

```json
POST /api/v1/notifications/bulk
Idempotency-Key: optional-unique-key

{
  "channel": "sms",
  "priority": "critical",
  "message": "Your code: 1234",
  "subscriber_ids": ["+79001234567", "+79007654321"]
}
```

`subscriber_ids` должны соответствовать каналу: **номера телефонов в формате E.164** для `sms`, **адреса email** для `email`.

### Webhook провайдера

```json
POST /api/v1/webhooks/provider
X-Webhook-Token: <WEBHOOK_TOKEN>   // если настроен

{
  "provider_message_id": "SM... or user@filter.parse.notifications.sendgrid.net",
  "status": "delivered"
}
```

## Тестирование API

- **OpenAPI**: http://localhost:8080/docs/api
- **Postman**: импорт [`postman/Collection.json`](postman/Collection.json)

## Запуск тестов

### Unit и feature (SQLite, быстро)

```bash
make test
# или
docker compose --profile test run --rm --build test
# или
composer test
```

### Интеграционные (PostgreSQL + RabbitMQ + Redis)

```bash
make test-integration
# или
./scripts/test-integration.sh
```

Покрывают: bulk → consumer RabbitMQ → `delivered`, email → `sent` → webhook → `delivered`, история подписчика, идемпотентность, изоляция приоритетов, повтор при transient-ошибке, permanent reject, reject через webhook.

### CI

GitHub Actions запускает unit/feature-тесты при каждом push/PR. Интеграционные тесты можно запускать локально или в CI с service containers.

## Наборы тестов

Тесты написаны на [Pest](https://pestphp.com/) (наборы и окружение задаются в конфигах PHPUnit).

| Набор | Команда | База данных | Очередь |
|-------|---------|-------------|---------|
| Unit + Feature | `php artisan test` или `./vendor/bin/pest` | SQLite in-memory | sync |
| Integration | `php artisan test --configuration=phpunit.integration.xml` | PostgreSQL | RabbitMQ |

## Переменные окружения

| Переменная | По умолчанию | Описание |
|------------|--------------|----------|
| `NOTIFICATION_PROVIDERS_MODE` | `mock` | `mock` = без сети, `real` = живые API |
| `TWILIO_ACCOUNT_SID` / `TWILIO_AUTH_TOKEN` | — | Учётные данные Twilio API (нужны при `real`) |
| `TWILIO_FROM` | `+15551234567` | Номер отправителя SMS |
| `TWILIO_IMMEDIATE_DELIVERY` | `false` | Сразу помечать SMS как `delivered` после отправки |
| `SENDGRID_API_KEY` | — | API-ключ SendGrid (нужен при `real`) |
| `SENDGRID_FROM` | `noreply@example.com` | Адрес отправителя email |
| `SENDGRID_WEBHOOK_DELAY_SECONDS` | `2` | Задержка перед симулированным webhook о доставке |
| `WEBHOOK_TOKEN` | пусто | Опциональный `X-Webhook-Token` для endpoint webhook |

## Структура проекта

```
app/
  Http/Controllers/Api/V1/     # API endpoints
  Jobs/                        # SendNotificationJob, SimulateProviderWebhookJob
  Services/Notification/       # Массовая отправка, consumers, webhook, идемпотентность
  Enums/                       # Канал, приоритет, статус
tests/
  Feature/                     # API и job-тесты (SQLite)
  Feature/Integration/         # Сквозные тесты (Postgres + RabbitMQ)
docker-compose.yml             # app, workers, postgres, redis, rabbitmq
```
