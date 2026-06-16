<?php

namespace App\Http\Requests\Api\V1;

use App\Enums\NotificationChannel;
use App\Enums\NotificationPriority;
use App\Rules\RecipientForChannel;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class BulkNotificationRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $channel = NotificationChannel::tryFrom((string) $this->input('channel'));

        return [
            'channel' => ['required', Rule::enum(NotificationChannel::class)],
            'priority' => ['required', Rule::enum(NotificationPriority::class)],
            'message' => ['required', 'string', 'min:1', 'max:5000'],
            'subscriber_ids' => ['required', 'array', 'min:1', 'max:10000'],
            'subscriber_ids.*' => [
                'required',
                'string',
                'max:255',
                'distinct',
                $channel !== null
                    ? new RecipientForChannel($channel)
                    : 'string',
            ],
        ];
    }
}
