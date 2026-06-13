<?php

namespace App\Console\Commands;

use App\Services\RabbitMQ\TopologySetup;
use Illuminate\Console\Command;

class SetupRabbitMQTopologyCommand extends Command
{
    protected $signature = 'rabbitmq:setup-topology';

    protected $description = 'Declare exchanges, queues and bindings for the notification service';

    public function handle(TopologySetup $topologySetup): int
    {
        $this->components->info('Setting up RabbitMQ topology...');

        $topologySetup->setup();

        $topology = config('rabbitmq-topology');

        $this->components->twoColumnDetail('Exchange', $topology['exchange'].' ('.$topology['exchange_type'].')');
        $this->components->twoColumnDetail('DLX', $topology['dlx']);
        $this->components->twoColumnDetail('Critical queue', $topology['queues']['critical']['name']);
        $this->components->twoColumnDetail('Marketing queue', $topology['queues']['marketing']['name']);
        $this->components->twoColumnDetail('Failed queue', $topology['queues']['failed']['name']);

        $this->components->success('RabbitMQ topology is ready.');

        return self::SUCCESS;
    }
}
