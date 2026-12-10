<?php

namespace App\Models;

use App\Enums\RecordingStatus;
use App\Models\Concerns\BelongsToBranch;
use Database\Factories\RecordingFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Recording extends Model
{
    /** @use HasFactory<RecordingFactory> */
    use BelongsToBranch, HasFactory;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'branch_id',
        'call_id',
        'provider_recording_id',
        'storage_key',
        'status',
        'file_format',
        'mime_type',
        'size_bytes',
        'failure_reason',
        'duration',
        'stored_at',
        'created_at',
    ];

    protected $attributes = [
        'status' => RecordingStatus::Pending->value,
        'file_format' => 'mp3',
    ];

    /**
     * Protect private S3 storage keys and provider identifiers from accidental serialization.
     *
     * @var list<string>
     */
    protected $hidden = [
        'storage_key',
        'provider_recording_id',
        'failure_reason',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => RecordingStatus::class,
            'duration' => 'integer',
            'size_bytes' => 'integer',
            'stored_at' => 'datetime',
            'created_at' => 'datetime',
            'updated_at' => 'datetime',
        ];
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function call(): BelongsTo
    {
        return $this->belongsTo(Call::class);
    }
}
