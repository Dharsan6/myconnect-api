<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBranch;
use Database\Factories\RecordingFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Recording extends Model
{
    /** @use HasFactory<RecordingFactory> */
    use BelongsToBranch, HasFactory;

    public const UPDATED_AT = null;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'branch_id',
        'call_id',
        'storage_key',
        'duration',
        'created_at',
    ];

    /**
     * Protect private S3 storage keys from default serialization.
     *
     * @var list<string>
     */
    protected $hidden = [
        'storage_key',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'duration' => 'integer',
            'created_at' => 'datetime',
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
