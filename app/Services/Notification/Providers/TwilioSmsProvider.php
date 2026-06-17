<?php

namespace App\Services\Notification\Providers;

use App\Contracts\Notification\NotificationProvider;
use App\Data\ProviderSendResult;
use App\Enums\NotificationChannel;
use App\Exceptions\Notification\PermanentProviderException;
use App\Exceptions\Notification\TransientProviderException;
use Twilio\Exceptions\RestException;
use Twilio\Rest\Client as TwilioClient;

class TwilioSmsProvider implements NotificationProvider
{
    public function __construct(
        private readonly TwilioClient $client,
    ) {}

    public function name(): string
    {
        return 'twilio';
    }

    public function channel(): NotificationChannel
    {
        return NotificationChannel::Sms;
    }

    public function send(string $subscriberId, string $message): ProviderSendResult
    {
        try {
            $instance = $this->client->api->v2010->account->messages->create(
                $subscriberId,
                [
                    'from' => (string) config('notifications.providers.twilio.from'),
                    'body' => $message,
                ],
            );

            $status = (string) ($instance->status ?? 'queued');
            $immediate = (bool) config('notifications.providers.twilio.immediate_delivery', true);

            return new ProviderSendResult(
                providerMessageId: (string) $instance->sid,
                deliveredImmediately: $immediate || $status === 'delivered',
            );
        } catch (RestException $exception) {
            throw $this->mapTwilioException($exception);
        }
    }

    private function mapTwilioException(RestException $exception): PermanentProviderException|TransientProviderException
    {
        $statusCode = $exception->getStatusCode();

        if ($statusCode >= 500 || $statusCode === 429) {
            return new TransientProviderException($exception->getMessage(), previous: $exception);
        }

        return new PermanentProviderException($exception->getMessage(), previous: $exception);
    }
}
