<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class OfflineSyncOperation extends Model
{
    use HasFactory;

    protected $table = 'offline_sync_operations';

    protected $fillable = [
        'app_id',
        'branch_id',
        'user_id',
        'operation_uuid',
        'client_temp_id',
        'action',
        'entity_type',
        'entity_id',
        'entity_uuid',
        'status',
        'response_payload',
        'synced_at',
    ];

    protected $casts = [
        'response_payload' => 'array',
        'synced_at'        => 'datetime',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function app(): BelongsTo
    {
        return $this->belongsTo(App::class, 'app_id');
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class, 'branch_id');
    }
}
