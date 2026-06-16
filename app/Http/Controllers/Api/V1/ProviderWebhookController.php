<?php

namespace App\Http\Controllers\Api\V1;

use App\Data\ProviderWebhookData;
use App\Enums\ProviderWebhookStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\ProviderWebhookRequest;
use App\Http\Resources\NotificationResource;
use App\Services\Notification\ProviderWebhookService;
use Illuminate\Http\JsonResponse;

class ProviderWebhookController extends Controller
{
    public function __construct(
        private readonly ProviderWebhookService $webhook,
    ) {}

    public function __invoke(ProviderWebhookRequest $request): JsonResponse
    {
        $validated = $request->validated();

        $notification = $this->webhook->process(new ProviderWebhookData(
            providerMessageId: $validated['provider_message_id'],
            status: ProviderWebhookStatus::from($validated['status']),
            error: $validated['error'] ?? null,
        ));

        return (new NotificationResource($notification))
            ->response()
            ->setStatusCode(200);
    }
}
