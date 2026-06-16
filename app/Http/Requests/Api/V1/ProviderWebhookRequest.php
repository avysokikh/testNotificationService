<?php

namespace App\Http\Requests\Api\V1;

use App\Enums\ProviderWebhookStatus;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ProviderWebhookRequest extends FormRequest
{
    public function authorize(): bool
    {
        $expected = config('notifications.webhook.token');

        if ($expected === null || $expected === '') {
            return true;
        }

        return $this->header('X-Webhook-Token') === $expected;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'provider_message_id' => ['required', 'string', 'max:255'],
            'status' => ['required', Rule::enum(ProviderWebhookStatus::class)],
            'error' => ['required_if:status,rejected', 'nullable', 'string', 'max:2000'],
        ];
    }

    protected function failedAuthorization(): void
    {
        abort(401, 'Invalid webhook token.');
    }
}
