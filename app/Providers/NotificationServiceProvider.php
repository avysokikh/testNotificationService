<?php

namespace App\Providers;

use App\Services\Notification\NotificationProviderResolver;
use App\Services\Notification\Providers\Mock\MockSendGridEmailProvider;
use App\Services\Notification\Providers\Mock\MockTwilioSmsProvider;
use App\Services\Notification\Providers\SendGridEmailProvider;
use App\Services\Notification\Providers\TwilioSmsProvider;
use Illuminate\Support\ServiceProvider;
use SendGrid;
use Twilio\Rest\Client as TwilioClient;

class NotificationServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        if ($this->usesMockProviders()) {
            $this->app->singleton(NotificationProviderResolver::class, fn () => new NotificationProviderResolver(
                smsProvider: new MockTwilioSmsProvider,
                emailProvider: new MockSendGridEmailProvider,
            ));

            return;
        }

        $this->app->singleton(TwilioClient::class, function (): TwilioClient {
            $config = config('notifications.providers.twilio');

            return new TwilioClient(
                username: (string) $config['account_sid'],
                password: (string) $config['auth_token'],
                accountSid: (string) $config['account_sid'],
            );
        });

        $this->app->singleton(SendGrid::class, function (): SendGrid {
            return new SendGrid((string) config('notifications.providers.sendgrid.api_key'));
        });

        $this->app->singleton(NotificationProviderResolver::class, fn ($app) => new NotificationProviderResolver(
            smsProvider: $app->make(TwilioSmsProvider::class),
            emailProvider: $app->make(SendGridEmailProvider::class),
        ));
    }

    private function usesMockProviders(): bool
    {
        return config('notifications.providers.mode') === 'mock';
    }
}
