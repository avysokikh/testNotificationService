<?php

namespace Tests\Concerns;

use App\Data\ProviderSendResult;
use App\Enums\NotificationChannel;
use App\Exceptions\Notification\PermanentProviderException;
use App\Exceptions\Notification\TransientProviderException;
use App\Services\Notification\Providers\SendGridEmailProvider;
use App\Services\Notification\Providers\TwilioSmsProvider;
use Illuminate\Support\Str;

/**
 * @mixin \Illuminate\Foundation\Testing\TestCase
 */
trait MocksNotificationProviders
{
    protected function mockTwilioSuccess(
        ?string $messageId = null,
        bool $deliveredImmediately = true,
    ): void {
        $messageId ??= 'SM'.strtoupper(str_replace('-', '', (string) Str::uuid()));

        $mock = $this->mock(TwilioSmsProvider::class);
        $mock->shouldReceive('name')->andReturn('twilio');
        $mock->shouldReceive('channel')->andReturn(NotificationChannel::Sms);
        $mock->shouldReceive('send')->andReturn(new ProviderSendResult(
            providerMessageId: $messageId,
            deliveredImmediately: $deliveredImmediately,
        ));
    }

    protected function mockSendGridSuccess(?string $messageId = null): void
    {
        $messageId ??= Str::lower(str_replace('-', '', (string) Str::uuid()))
            .'.'.Str::lower(Str::random(16))
            .'@parse.notifications.sendgrid.net';

        $mock = $this->mock(SendGridEmailProvider::class);
        $mock->shouldReceive('name')->andReturn('sendgrid');
        $mock->shouldReceive('channel')->andReturn(NotificationChannel::Email);
        $mock->shouldReceive('send')->andReturn(new ProviderSendResult(
            providerMessageId: $messageId,
            deliveredImmediately: false,
        ));
    }

    protected function mockTwilioPermanentFail(
        string $error = "Unable to create record: The 'To' number is not a valid phone number.",
    ): void {
        $mock = $this->mock(TwilioSmsProvider::class);
        $mock->shouldReceive('name')->andReturn('twilio');
        $mock->shouldReceive('channel')->andReturn(NotificationChannel::Sms);
        $mock->shouldReceive('send')->andThrow(new PermanentProviderException($error));
    }

    protected function mockTwilioTransientFail(
        string $error = 'A server error occurred. Error code: 20429',
    ): void {
        $mock = $this->mock(TwilioSmsProvider::class);
        $mock->shouldReceive('name')->andReturn('twilio');
        $mock->shouldReceive('channel')->andReturn(NotificationChannel::Sms);
        $mock->shouldReceive('send')->andThrow(new TransientProviderException($error));
    }

    protected function mockTwilioTransientFailOnce(
        string $error = 'A server error occurred. Error code: 20429',
        ?string $messageId = null,
    ): void {
        $messageId ??= 'SM'.strtoupper(str_replace('-', '', (string) Str::uuid()));

        $mock = $this->mock(TwilioSmsProvider::class);
        $mock->shouldReceive('name')->andReturn('twilio');
        $mock->shouldReceive('channel')->andReturn(NotificationChannel::Sms);
        $mock->shouldReceive('send')
            ->once()
            ->ordered()
            ->andThrow(new TransientProviderException($error));
        $mock->shouldReceive('send')
            ->once()
            ->andReturn(new ProviderSendResult(
                providerMessageId: $messageId,
                deliveredImmediately: true,
            ));
    }
}
