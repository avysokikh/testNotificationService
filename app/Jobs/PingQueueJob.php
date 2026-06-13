<?php

namespace App\Jobs;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;

class PingQueueJob implements ShouldQueue
{
    use Queueable;

    public function __construct(public readonly string $message = 'pong') {}

    public function handle(): void
    {
        Log::info('PingQueueJob processed', [
            'message' => $this->message,
            'queue' => $this->queue,
        ]);
    }
}
