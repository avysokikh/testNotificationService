<?php

namespace App\Services\RabbitMQ;

use VladimirYuldashev\LaravelQueueRabbitMQ\Queue\Connectors\RabbitMQConnector;
use VladimirYuldashev\LaravelQueueRabbitMQ\Queue\RabbitMQQueue;

class TopologySetup
{
    public function __construct(
        private readonly RabbitMQConnector $connector,
    ) {}

    public function setup(): void
    {
        $topology = config('rabbitmq-topology');
        $connection = config('queue.connections.rabbitmq');

        /** @var RabbitMQQueue $queue */
        $queue = $this->connector->connect($connection);

        $exchange = $topology['exchange'];
        $dlx = $topology['dlx'];

        $this->declareExchange($queue, $exchange, $topology['exchange_type']);
        $this->declareExchange($queue, $dlx, 'direct');

        foreach (['critical', 'marketing'] as $type) {
            $definition = $topology['queues'][$type];

            $arguments = [
                'x-dead-letter-exchange' => $dlx,
                'x-dead-letter-routing-key' => $definition['dlx_routing_key'],
            ];

            if ($definition['max_priority']) {
                $arguments['x-max-priority'] = $definition['max_priority'];
            }

            $this->declareQueue($queue, $definition['name'], $arguments);
            $this->bindQueue($queue, $definition['name'], $exchange, $definition['routing_key']);
        }

        $failed = $topology['queues']['failed'];
        $this->declareQueue($queue, $failed['name']);

        foreach ($failed['dlx_bindings'] as $routingKey) {
            $this->bindQueue($queue, $failed['name'], $dlx, $routingKey);
        }
    }

    public function purgeQueues(): void
    {
        $topology = config('rabbitmq-topology');
        $hosts = config('queue.connections.rabbitmq.hosts.0');

        $connection = new \PhpAmqpLib\Connection\AMQPStreamConnection(
            (string) $hosts['host'],
            (int) $hosts['port'],
            (string) $hosts['user'],
            (string) $hosts['password'],
            (string) $hosts['vhost'],
        );

        $channel = $connection->channel();

        foreach (['critical', 'marketing', 'failed'] as $type) {
            $channel->queue_purge($topology['queues'][$type]['name']);
        }

        $channel->close();
        $connection->close();
    }

    private function declareExchange(RabbitMQQueue $queue, string $name, string $type): void
    {
        if ($queue->isExchangeExists($name)) {
            return;
        }

        $queue->declareExchange($name, $type);
    }

    private function declareQueue(RabbitMQQueue $queue, string $name, array $arguments = []): void
    {
        if ($queue->isQueueExists($name)) {
            return;
        }

        $queue->declareQueue($name, true, false, $arguments);
    }

    private function bindQueue(RabbitMQQueue $queue, string $queueName, string $exchange, string $routingKey): void
    {
        $queue->bindQueue($queueName, $exchange, $routingKey);
    }
}
