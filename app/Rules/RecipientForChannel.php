<?php

namespace App\Rules;

use App\Enums\NotificationChannel;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

class RecipientForChannel implements ValidationRule
{
    public function __construct(private readonly NotificationChannel $channel) {}

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value) || $value === '') {
            $fail('The :attribute must be a valid recipient identifier.');

            return;
        }

        match ($this->channel) {
            NotificationChannel::Sms => $this->validatePhone($attribute, $value, $fail),
            NotificationChannel::Email => $this->validateEmail($attribute, $value, $fail),
        };
    }

    public static function isPhone(string $value): bool
    {
        return (bool) preg_match('/^\+?[1-9]\d{6,14}$/', $value);
    }

    public static function isEmail(string $value): bool
    {
        return filter_var($value, FILTER_VALIDATE_EMAIL) !== false;
    }

    public static function isValidIdentifier(string $value): bool
    {
        return self::isPhone($value) || self::isEmail($value);
    }

    private function validatePhone(string $attribute, string $value, Closure $fail): void
    {
        if (! self::isPhone($value)) {
            $fail('The :attribute must be a valid phone number (E.164 format, e.g. +79001234567).');
        }
    }

    private function validateEmail(string $attribute, string $value, Closure $fail): void
    {
        if (! self::isEmail($value)) {
            $fail('The :attribute must be a valid email address.');
        }
    }
}
