.PHONY: up down test test-integration test-ci build autoscale-critical autoscale-critical-daemon

up:
	docker compose up -d --build

down:
	docker compose down

test:
	docker compose --profile test run --rm --build test

test-integration:
	docker compose up -d postgres redis rabbitmq
	-docker compose stop worker-critical worker-marketing worker-failed
	docker compose --profile test run --rm --build test-integration

# Run tests in CI mode: start dependencies, run tests, propagate exit code
test-ci:
	docker compose up -d postgres redis rabbitmq
	docker compose --profile test run --rm --build test

build:
	docker compose build

# One-shot autoscale (cron-friendly). Requires stack up: make up
autoscale-critical:
	./scripts/autoscale-critical-workers.sh

# Continuous autoscale loop
autoscale-critical-daemon:
	MODE=loop ./scripts/autoscale-critical-workers.sh
