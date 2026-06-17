<?php

namespace App\Services\Notification\Providers;

use App\Contracts\Notification\NotificationProvider;
use App\Data\ProviderSendResult;
use App\Enums\NotificationChannel;
use App\Exceptions\Notification\PermanentProviderException;
use App\Exceptions\Notification\TransientProviderException;
use SendGrid\Mail\Mail;
use SendGrid\Mail\TypeException;
use SendGrid\Response;

class SendGridEmailProvider implements NotificationProvider
{
    public function __construct(
        private readonly \SendGrid $sendGrid,
    ) {}

    public function name(): string
    {
        return 'sendgrid';
    }

    public function channel(): NotificationChannel
    {
        return NotificationChannel::Email;
    }

    public function send(string $subscriberId, string $message): ProviderSendResult
    {
        try {
            $response = $this->sendGrid->send($this->buildMail($subscriberId, $message));
        } catch (TypeException $exception) {
            throw new PermanentProviderException($exception->getMessage(), previous: $exception);
        }

        return $this->mapResponse($response);
    }

    /**
     * @throws TypeException
     */
    private function buildMail(string $subscriberId, string $message): Mail
    {
        $fromEmail = (string) config('notifications.providers.sendgrid.from');
        $fromName = (string) config('notifications.providers.sendgrid.from_name');
        $subject = (string) config('notifications.providers.sendgrid.subject', 'Notification');

        $mail = new Mail;
        $mail->setFrom($fromEmail, $fromName);
        $mail->addTo($subscriberId);
        $mail->setSubject($subject);
        $mail->addContent('text/plain', $message);

        return $mail;
    }

    private function mapResponse(Response $response): ProviderSendResult
    {
        $statusCode = $response->statusCode();

        if ($statusCode >= 500 || $statusCode === 429) {
            throw new TransientProviderException($this->responseErrorMessage($response));
        }

        if ($statusCode >= 400) {
            throw new PermanentProviderException($this->responseErrorMessage($response));
        }

        $headers = $response->headers(true);
        $messageId = $headers['X-Message-Id'] ?? null;

        if (! is_string($messageId) || $messageId === '') {
            throw new PermanentProviderException('SendGrid response did not include X-Message-Id.');
        }

        return new ProviderSendResult(
            providerMessageId: $messageId,
            deliveredImmediately: false,
        );
    }

    private function responseErrorMessage(Response $response): string
    {
        $body = trim($response->body());

        if ($body === '') {
            return 'SendGrid API returned '.$response->statusCode().'.';
        }

        /** @var array<string, mixed>|null $decoded */
        $decoded = json_decode($body, true);

        if (is_array($decoded) && isset($decoded['errors'][0]['message'])) {
            return 'SendGrid API returned '.$response->statusCode().': '.$decoded['errors'][0]['message'];
        }

        return 'SendGrid API returned '.$response->statusCode().': '.$body;
    }
}
