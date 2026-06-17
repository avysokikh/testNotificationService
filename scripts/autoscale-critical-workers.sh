#!/usr/bin/env sh
# Autoscale docker compose worker-critical replicas from RabbitMQ queue depth.
#
# Usage:
#   ./scripts/autoscale-critical-workers.sh          # one shot (cron-friendly)
#   MODE=loop ./scripts/autoscale-critical-workers.sh  # daemon loop
#
# See header defaults below or override via environment / .env

set -eu

SCRIPT_DIR=$(CDPATH= cd -- "$(dirname -- "$0")" && pwd)
PROJECT_ROOT=$(CDPATH= cd -- "$SCRIPT_DIR/.." && pwd)
cd "$PROJECT_ROOT"

# shellcheck disable=SC1091
if [ -f .env ]; then
    set -a
    # shellcheck disable=SC1091
    . ./.env
    set +a
fi

# --- configuration (override via env) ---
MODE=${MODE:-once}                          # once | loop
SERVICE_NAME=${SERVICE_NAME:-worker-critical}
QUEUE_NAME=${QUEUE_NAME:-notification.critical}
COMPOSE_FILE=${COMPOSE_FILE:-docker-compose.yml}

MIN_REPLICAS=${MIN_REPLICAS:-1}
MAX_REPLICAS=${MAX_REPLICAS:-10}
TARGET_MESSAGES_PER_REPLICA=${TARGET_MESSAGES_PER_REPLICA:-30}

COOLDOWN_SECONDS=${COOLDOWN_SECONDS:-120}
POLL_INTERVAL_SECONDS=${POLL_INTERVAL_SECONDS:-30}
SCALE_DOWN_IDLE_SECONDS=${SCALE_DOWN_IDLE_SECONDS:-300}

RABBITMQ_USER=${RABBITMQ_USER:-guest}
RABBITMQ_PASSWORD=${RABBITMQ_PASSWORD:-guest}
RABBITMQ_VHOST=${RABBITMQ_VHOST:-/}
RABBITMQ_MANAGEMENT_HOST=${RABBITMQ_MANAGEMENT_HOST:-localhost}
RABBITMQ_MANAGEMENT_PORT=${RABBITMQ_MANAGEMENT_PORT:-15672}
RABBITMQ_MANAGEMENT_URL=${RABBITMQ_MANAGEMENT_URL:-http://${RABBITMQ_MANAGEMENT_HOST}:${RABBITMQ_MANAGEMENT_PORT}}

STATE_DIR=${STATE_DIR:-.autoscale}
LAST_SCALE_FILE=$STATE_DIR/critical-workers.last-scale
IDLE_SINCE_FILE=$STATE_DIR/critical-workers.idle-since

DOCKER_COMPOSE="docker compose -f $COMPOSE_FILE"

log() {
    printf '[autoscale-critical] %s\n' "$*" >&2
}

die() {
    log "error: $*"
    exit 1
}

urlencode() {
    if command -v python3 >/dev/null 2>&1; then
        python3 -c 'import urllib.parse, sys; print(urllib.parse.quote(sys.argv[1], safe=""))' "$1"
        return
    fi

    die "python3 is required to URL-encode RabbitMQ vhost/queue names"
}

json_field() {
    field=$1

    if command -v jq >/dev/null 2>&1; then
        jq -r ".$field // empty"
        return
    fi

    if command -v python3 >/dev/null 2>&1; then
        python3 -c 'import json,sys; data=json.load(sys.stdin); key=sys.argv[1]; print(data.get(key, "") or "")' "$field"
        return
    fi

    die "jq or python3 is required to parse RabbitMQ API responses"
}

fetch_queue_stats() {
    vhost_enc=$(urlencode "$RABBITMQ_VHOST")
    queue_enc=$(urlencode "$QUEUE_NAME")
    url="$RABBITMQ_MANAGEMENT_URL/api/queues/$vhost_enc/$queue_enc"

    curl -sf -u "$RABBITMQ_USER:$RABBITMQ_PASSWORD" "$url"
}

current_replicas() {
    # shellcheck disable=SC2046
    $DOCKER_COMPOSE ps "$SERVICE_NAME" --status running -q 2>/dev/null | wc -l | tr -d ' '
}

calculate_desired_replicas() {
    ready=$1
    unacked=$2

    if [ "$ready" -eq 0 ] && [ "$unacked" -eq 0 ]; then
        printf '%s' "$MIN_REPLICAS"
        return
    fi

    # In-flight work still needs capacity; include unacked in pressure estimate.
    backlog=$((ready + unacked))
    desired=$(( (backlog + TARGET_MESSAGES_PER_REPLICA - 1) / TARGET_MESSAGES_PER_REPLICA ))

    if [ "$desired" -lt "$MIN_REPLICAS" ]; then
        desired=$MIN_REPLICAS
    fi
    if [ "$desired" -gt "$MAX_REPLICAS" ]; then
        desired=$MAX_REPLICAS
    fi

    printf '%s' "$desired"
}

cooldown_elapsed() {
    if [ ! -f "$LAST_SCALE_FILE" ]; then
        return 0
    fi

    last=$(cat "$LAST_SCALE_FILE")
    now=$(date +%s)
    elapsed=$((now - last))

    [ "$elapsed" -ge "$COOLDOWN_SECONDS" ]
}

idle_long_enough() {
    if [ ! -f "$IDLE_SINCE_FILE" ]; then
        return 1
    fi

    since=$(cat "$IDLE_SINCE_FILE")
    now=$(date +%s)
    elapsed=$((now - since))

    [ "$elapsed" -ge "$SCALE_DOWN_IDLE_SECONDS" ]
}

record_scale() {
    mkdir -p "$STATE_DIR"
    date +%s >"$LAST_SCALE_FILE"
}

update_idle_tracker() {
    ready=$1
    unacked=$2

    mkdir -p "$STATE_DIR"

    if [ "$ready" -eq 0 ] && [ "$unacked" -eq 0 ]; then
        if [ ! -f "$IDLE_SINCE_FILE" ]; then
            date +%s >"$IDLE_SINCE_FILE"
        fi
    else
        rm -f "$IDLE_SINCE_FILE"
    fi
}

apply_scale() {
    desired=$1
    current=$2

    if [ "$desired" -eq "$current" ]; then
        log "no change (replicas=$current, queue=$QUEUE_NAME)"
        return 0
    fi

    if [ "$desired" -lt "$current" ]; then
        if ! idle_long_enough; then
            log "scale down deferred (waiting ${SCALE_DOWN_IDLE_SECONDS}s idle, replicas=$current desired=$desired)"
            return 0
        fi
    fi

    if ! cooldown_elapsed; then
        log "cooldown active (${COOLDOWN_SECONDS}s), keeping replicas=$current (desired=$desired)"
        return 0
    fi

    log "scaling $SERVICE_NAME: $current -> $desired"
    # shellcheck disable=SC2086
    $DOCKER_COMPOSE up -d --no-recreate --scale "$SERVICE_NAME=$desired" "$SERVICE_NAME"
    record_scale
    rm -f "$IDLE_SINCE_FILE"
}

run_once() {
    body=$(fetch_queue_stats) || die "failed to fetch queue stats from $RABBITMQ_MANAGEMENT_URL (is RabbitMQ management API reachable?)"

    ready=$(printf '%s' "$body" | json_field messages_ready)
    unacked=$(printf '%s' "$body" | json_field messages_unacknowledged)
    consumers=$(printf '%s' "$body" | json_field consumers)

    ready=${ready:-0}
    unacked=${unacked:-0}
    consumers=${consumers:-0}

    current=$(current_replicas)
    desired=$(calculate_desired_replicas "$ready" "$unacked")

    log "queue=$QUEUE_NAME ready=$ready unacked=$unacked consumers=$consumers replicas=$current desired=$desired"

    update_idle_tracker "$ready" "$unacked"
    apply_scale "$desired" "$current"
}

case "$MODE" in
    once)
        run_once
        ;;
    loop)
        log "daemon mode (poll every ${POLL_INTERVAL_SECONDS}s, cooldown ${COOLDOWN_SECONDS}s, min=$MIN_REPLICAS max=$MAX_REPLICAS)"
        while true; do
            run_once || log "iteration failed, retrying..."
            sleep "$POLL_INTERVAL_SECONDS"
        done
        ;;
    *)
        die "unknown MODE=$MODE (use once or loop)"
        ;;
esac
