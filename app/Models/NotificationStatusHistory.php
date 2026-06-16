<?php

namespace App\Models;

use App\Enums\NotificationStatus;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class NotificationStatusHistory extends Model
{
    /** @use HasFactory<\Database\Factories\NotificationStatusHistoryFactory> */
    use HasFactory, HasUuids;

    public $timestamps = false;

    protected $table = 'notification_status_history';

    protected $fillable = [
        'notification_id',
        'from_status',
        'to_status',
        'meta',
        'created_at',
    ];

    protected function casts(): array
    {
        return [
            'from_status' => NotificationStatus::class,
            'to_status' => NotificationStatus::class,
            'meta' => 'array',
            'created_at' => 'datetime',
        ];
    }

    public function notification(): BelongsTo
    {
        return $this->belongsTo(Notification::class);
    }
}
