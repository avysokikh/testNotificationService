<?php

namespace App\Http\Requests\Api\V1;

use App\Enums\NotificationStatus;
use App\Rules\RecipientForChannel;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class SubscriberNotificationHistoryRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $this->merge([
            'subscriber' => $this->route('subscriber'),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'subscriber' => [
                'required',
                'string',
                'max:255',
                function (string $attribute, mixed $value, \Closure $fail): void {
                    if (! is_string($value) || ! RecipientForChannel::isValidIdentifier($value)) {
                        $fail('The subscriber must be a valid phone number or email address.');
                    }
                },
            ],
            'status' => ['sometimes', Rule::enum(NotificationStatus::class)],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
            'page' => ['sometimes', 'integer', 'min:1'],
        ];
    }
}
