.PHONY: up down test test-integration test-ci build

up:
	docker compose up -d --build

down:
	docker compose down

test:
	docker compose --profile test run --rm --build test

test-integration:
	docker compose up -d postgres redis rabbitmq app
	docker compose --profile test run --rm --build test-integration

# Run tests in CI mode: start dependencies, run tests, propagate exit code
test-ci:
	docker compose up -d postgres redis rabbitmq
	docker compose --profile test run --rm --build test

build:
	docker compose build
