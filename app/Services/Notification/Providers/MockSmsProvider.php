<?php

namespace App\Services\Notification\Providers;

use App\Contracts\Notification\NotificationProvider;
use App\Data\ProviderSendResult;
use App\Enums\NotificationChannel;
use App\Exceptions\Notification\PermanentProviderException;
use App\Exceptions\Notification\TransientProviderException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

class MockSmsProvider implements NotificationProvider
{
    public function name(): string
    {
        return 'mock-sms';
    }

    public function channel(): NotificationChannel
    {
        return NotificationChannel::Sms;
    }

    public function send(string $subscriberId, string $message): ProviderSendResult
    {
        $this->assertCanSend($message);

        return new ProviderSendResult(
            providerMessageId: 'sms-'.Str::uuid()->toString(),
            deliveredImmediately: (bool) config('notifications.mock.sms_immediate_delivery', true),
        );
    }

    private function assertCanSend(string $message): void
    {
        if (str_contains($message, '[PERMANENT_FAIL]')) {
            throw new PermanentProviderException('SMS provider rejected the message.');
        }

        if (str_contains($message, '[TRANSIENT_FAIL_ONCE]')) {
            $attempts = (int) Cache::increment($this->transientOnceKey($message));

            if ($attempts === 1) {
                throw new TransientProviderException('SMS provider is temporarily unavailable.');
            }

            return;
        }

        if (str_contains($message, '[TRANSIENT_FAIL]')) {
            throw new TransientProviderException('SMS provider is temporarily unavailable.');
        }
    }

    private function transientOnceKey(string $message): string
    {
        return 'mock-sms:transient-once:'.md5($message);
    }
}
