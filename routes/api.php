<?php

use App\Http\Controllers\Api\V1\BulkNotificationController;
use App\Http\Controllers\Api\V1\ProviderWebhookController;
use App\Http\Controllers\Api\V1\SubscriberNotificationHistoryController;
use Illuminate\Support\Facades\Route;

Route::get('/health', function () {
    return response()->json(['status' => 'ok']);
});

Route::prefix('v1')->group(function () {
    Route::post('/notifications/bulk', BulkNotificationController::class);
    Route::get('/subscribers/{subscriber}/notifications', SubscriberNotificationHistoryController::class)
        ->where('subscriber', '.+');
    Route::post('/webhooks/provider', ProviderWebhookController::class);
});
