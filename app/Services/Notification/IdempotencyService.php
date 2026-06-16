<?php

namespace App\Services\Notification;

use App\Models\NotificationBatch;
use Closure;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;

class IdempotencyService
{
    public function execute(?string $idempotencyKey, Closure $callback): NotificationBatch
    {
        if ($idempotencyKey === null) {
            return $callback();
        }

        $existing = NotificationBatch::query()
            ->where('idempotency_key', $idempotencyKey)
            ->first();

        if ($existing !== null) {
            return $existing;
        }

        $lock = Cache::lock($this->lockKey($idempotencyKey), 10);

        try {
            return $lock->block(5, function () use ($idempotencyKey, $callback) {
                $existing = NotificationBatch::query()
                    ->where('idempotency_key', $idempotencyKey)
                    ->first();

                if ($existing !== null) {
                    return $existing;
                }

                return $callback();
            });
        } catch (LockTimeoutException $exception) {
            $existing = NotificationBatch::query()
                ->where('idempotency_key', $idempotencyKey)
                ->first();

            if ($existing !== null) {
                return $existing;
            }

            throw $exception;
        }
    }

    private function lockKey(string $idempotencyKey): string
    {
        return 'idempotency:'.$idempotencyKey;
    }
}
