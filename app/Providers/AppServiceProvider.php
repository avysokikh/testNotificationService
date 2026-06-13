<?php

namespace App\Providers;

use App\Infrastructure\Console\RabbitMQConsumeCommand;
use Illuminate\Support\ServiceProvider;
use VladimirYuldashev\LaravelQueueRabbitMQ\Console\ConsumeCommand;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->singleton(ConsumeCommand::class, function ($app) {
            return new RabbitMQConsumeCommand(
                $app['rabbitmq.consumer'],
                $app['cache.store'],
            );
        });
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        //
    }
}
