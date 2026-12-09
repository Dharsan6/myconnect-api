<?php

namespace App\Models;

use App\Enums\CallDirection;
use App\Enums\CallStatus;
use App\Enums\Disposition;
use App\Models\Concerns\BelongsToBranch;
use Database\Factories\CallFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class Call extends Model
{
    /** @use HasFactory<CallFactory> */
    use BelongsToBranch, HasFactory;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'branch_id',
        'employee_id',
        'lead_id',
        'customer_id',
        'follow_up_id',
        'direction',
        'status',
        'client_request_id',
        'employee_leg_uuid',
        'customer_leg_uuid',
        'counterparty_phone',
        'started_at',
        'answered_at',
        'ended_at',
        'duration_seconds',
        'disposition_required',
        'disposition',
        'notes',
        'disposition_saved_at',
    ];

    /**
     * Protect provider leg UUIDs from accidental serialization.
     *
     * @var list<string>
     */
    protected $hidden = [
        'employee_leg_uuid',
        'customer_leg_uuid',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'direction' => CallDirection::class,
            'status' => CallStatus::class,
            'disposition' => Disposition::class,
            'disposition_required' => 'boolean',
            'duration_seconds' => 'integer',
            'started_at' => 'datetime',
            'answered_at' => 'datetime',
            'ended_at' => 'datetime',
            'disposition_saved_at' => 'datetime',
        ];
    }

    public function scopePendingOutcome(Builder $query): Builder
    {
        return $query->where('disposition_required', true)
            ->whereNull('disposition_saved_at');
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(User::class, 'employee_id');
    }

    public function lead(): BelongsTo
    {
        return $this->belongsTo(Lead::class);
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function followUp(): BelongsTo
    {
        return $this->belongsTo(FollowUp::class, 'follow_up_id');
    }

    public function sourceFollowUp(): HasOne
    {
        return $this->hasOne(FollowUp::class, 'source_call_id');
    }

    public function interactions(): HasMany
    {
        return $this->hasMany(Interaction::class);
    }

    public function recordings(): HasMany
    {
        return $this->hasMany(Recording::class);
    }
}
