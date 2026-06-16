<?php

namespace App\Providers;

use App\Infrastructure\Console\RabbitMQConsumeCommand;
use Dedoc\Scramble\Scramble;
use Dedoc\Scramble\Support\Generator\InfoObject;
use Dedoc\Scramble\Support\Generator\OpenApi;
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
        Scramble::configure()
            ->withDocumentTransformers(function (OpenApi $openApi): void {
                $openApi->info = new InfoObject(
                    title: 'Notification Service API',
                    version: '1.0.0',
                );
            });
    }
}
