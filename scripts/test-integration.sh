#!/usr/bin/env sh
set -e

docker compose --profile test run --rm --build test-integration
