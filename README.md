# Notification Service

Laravel API for bulk SMS/Email notifications with RabbitMQ priority queues, PostgreSQL status storage, and Redis-backed idempotency.

## Quick start

```bash
docker compose up -d --build
```

| Service | URL |
|---------|-----|
| API | http://localhost:8080/api/health |
| OpenAPI (Scramble) | http://localhost:8080/docs/api |
| RabbitMQ UI | http://localhost:15672 (`guest` / `guest`) |

Run migrations (automatic on `app` container start via entrypoint):

```bash
docker compose exec app php artisan migrate
```

## Architecture

### Why RabbitMQ (not Kafka)

RabbitMQ fits a **work-queue** delivery model: accept job → worker sends → update status. Built-in priority queues, dead-letter exchanges, and mature Laravel integration (`vladimir-yuldashev/laravel-queue-rabbitmq`). Kafka is better for event streaming and replay at scale; it adds operational overhead without benefit for this use case.

### RabbitMQ topology (Option C: exchange + routing)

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
    P[Mock provider] -->|webhook| API
```

| Queue | Worker | Purpose |
|-------|--------|---------|
| `notification.critical` | `worker-critical` | OTP, urgent SMS |
| `notification.marketing` | `worker-marketing` | Campaigns |
| `notification.failed` | `worker-failed` | DLQ after max retries |

Bootstrap topology: `php artisan rabbitmq:setup-topology` (runs on container start).

### Status lifecycle

`queued` → `sent` → `delivered` | `rejected`

| Status | Meaning |
|--------|---------|
| `queued` | Accepted, waiting for consumer |
| `sent` | Handed to mock provider |
| `delivered` | Confirmed (SMS: immediate mock; email: webhook) |
| `rejected` | Permanent failure or retries exhausted |

### Idempotency & exactly-once semantics

1. **API**: optional `Idempotency-Key` header → Redis lock + unique `notification_batches.idempotency_key`
2. **DB**: unique `(batch_id, subscriber_id)` — one notification per subscriber per batch
3. **Worker**: skips if status is already `sent` / `delivered` / `rejected`

Duplicate bulk request with same key → `200 OK` with existing `batch_id`, no new jobs.

## API

| Method | Path | Description |
|--------|------|-------------|
| `GET` | `/api/health` | Health check |
| `POST` | `/api/v1/notifications/bulk` | Bulk send |
| `GET` | `/api/v1/subscribers/{subscriber}/notifications` | Subscriber history + status (`subscriber` = phone or email) |
| `POST` | `/api/v1/webhooks/provider` | Provider delivery report |

### Bulk send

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

`subscriber_ids` must match the channel: **E.164 phone numbers** for `sms`, **email addresses** for `email`.

### Provider webhook

```json
POST /api/v1/webhooks/provider
X-Webhook-Token: <WEBHOOK_TOKEN>   // if configured

{
  "provider_message_id": "email-...",
  "status": "delivered"
}
```

Mock message markers (for testing):

| Marker | Effect |
|--------|--------|
| `[TRANSIENT_FAIL]` | Retry with backoff |
| `[TRANSIENT_FAIL_ONCE]` | Fail once, succeed on retry (integration tests) |
| `[PERMANENT_FAIL]` | Immediate `rejected` |
| `[WEBHOOK_REJECT]` | Async webhook reports `rejected` (email) |

## API testing

- **OpenAPI**: http://localhost:8080/docs/api
- **Postman**: import [`postman/Collection.json`](postman/Collection.json)

## Running tests

### Unit & feature (SQLite, fast)

```bash
make test
# or
docker compose --profile test run --rm --build test
# or
composer test
```

### Integration (PostgreSQL + RabbitMQ + Redis)

```bash
make test-integration
# or
./scripts/test-integration.sh
```

Covers: bulk → RabbitMQ consumer → `delivered`, email → `sent` → webhook → `delivered`, subscriber history, idempotency, priority isolation, transient retry, permanent reject, webhook reject.

### CI

GitHub Actions runs unit/feature tests on every push/PR. Integration tests can be run locally or in CI with service containers.

## Test suites

| Suite | Command | Database | Queue |
|-------|---------|----------|-------|
| Unit + Feature | `php artisan test` | SQLite in-memory | sync |
| Integration | `php artisan test --configuration=phpunit.integration.xml` | PostgreSQL | RabbitMQ |

## Environment variables

| Variable | Default | Description |
|----------|---------|-------------|
| `MOCK_SMS_IMMEDIATE_DELIVERY` | `true` | SMS mock marks `delivered` immediately |
| `MOCK_EMAIL_WEBHOOK_DELAY_SECONDS` | `2` | Delay before mock email webhook job |
| `WEBHOOK_TOKEN` | empty | Optional `X-Webhook-Token` for webhook endpoint |

## Project layout

```
app/
  Http/Controllers/Api/V1/     # API endpoints
  Jobs/                        # SendNotificationJob, SimulateProviderWebhookJob
  Services/Notification/       # Bulk send, consumers, webhook, idempotency
  Enums/                       # Channel, priority, status
tests/
  Feature/                     # API + job tests (SQLite)
  Feature/Integration/         # Full chain tests (Postgres + RabbitMQ)
docker-compose.yml             # app, workers, postgres, redis, rabbitmq
```
