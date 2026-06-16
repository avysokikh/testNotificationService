<?php

namespace Tests\Integration;

use Illuminate\Support\Facades\Artisan;

trait InteractsWithRabbitMq
{
    protected function setUpRabbitMqTopology(): void
    {
        Artisan::call('rabbitmq:setup-topology');
    }

    protected function consumeOneJob(string $queue): void
    {
        $exitCode = Artisan::call('rabbitmq:consume', [
            'connection' => 'rabbitmq',
            '--name' => 'integration-test-'.uniqid(),
            '--queue' => $queue,
            '--once' => true,
            '--tries' => 5,
            '--timeout' => 90,
        ]);

        if ($exitCode !== 0) {
            $this->fail('rabbitmq:consume failed: '.Artisan::output());
        }
    }

    protected function consumeJobs(string $queue, int $count): void
    {
        for ($i = 0; $i < $count; $i++) {
            $this->consumeOneJob($queue);
        }
    }
}
