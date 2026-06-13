#!/bin/sh
set -e

wait_for_postgres() {
    echo "Waiting for PostgreSQL..."
    until php -r "
    try {
        new PDO(
            'pgsql:host=' . getenv('DB_HOST') . ';port=' . getenv('DB_PORT') . ';dbname=' . getenv('DB_DATABASE'),
            getenv('DB_USERNAME'),
            getenv('DB_PASSWORD')
        );
        exit(0);
    } catch (Throwable \$e) {
        exit(1);
    }
    "; do
        sleep 1
    done
}

wait_for_rabbitmq() {
    echo "Waiting for RabbitMQ..."
    until php -r "
    try {
        require 'vendor/autoload.php';
        \$conn = new PhpAmqpLib\Connection\AMQPStreamConnection(
            getenv('RABBITMQ_HOST'),
            (int) getenv('RABBITMQ_PORT'),
            getenv('RABBITMQ_USER'),
            getenv('RABBITMQ_PASSWORD'),
            getenv('RABBITMQ_VHOST')
        );
        \$conn->close();
        exit(0);
    } catch (Throwable \$e) {
        exit(1);
    }
    "; do
        sleep 1
    done
}

run_bootstrap() {
    wait_for_postgres
    wait_for_rabbitmq
    php artisan rabbitmq:setup-topology --no-interaction
}

if [ "$1" = "php-fpm" ]; then
    run_bootstrap
    php artisan migrate --force --no-interaction
fi

if [ "$1" = "php" ] && [ "$2" = "artisan" ]; then
    case "$3" in
        rabbitmq:consume|rabbitmq:setup-topology)
            run_bootstrap
            ;;
    esac
fi

exec "$@"
