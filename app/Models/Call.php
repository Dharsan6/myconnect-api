<?php

namespace App\Models;

use App\Enums\CallDirection;
use App\Enums\CallInitiationState;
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
        'provider_request_uuid',
        'provider_inbound_call_uuid',
        'employee_leg_uuid',
        'customer_leg_uuid',
        'initiation_state',
        'initiation_claimed_at',
        'initiation_attempts',
        'ivr_attempts',
        'initiation_error_code',
        'dial_started_at',
        'b_leg_reconciled_at',
        'missed_call_processed_at',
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

    protected $attributes = [
        'initiation_state' => CallInitiationState::Pending->value,
        'initiation_attempts' => 0,
        'ivr_attempts' => 0,
    ];

    /**
     * Protect provider identifiers and internal initiation state from accidental serialization.
     *
     * @var list<string>
     */
    protected $hidden = [
        'provider_request_uuid',
        'provider_inbound_call_uuid',
        'employee_leg_uuid',
        'customer_leg_uuid',
        'initiation_state',
        'initiation_claimed_at',
        'initiation_attempts',
        'ivr_attempts',
        'initiation_error_code',
        'dial_started_at',
        'b_leg_reconciled_at',
        'missed_call_processed_at',
        'pending_outcome_pushed_at',
        'pending_reminder_count',
        'last_pending_reminder_at',
        'pending_reminder_claimed_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'direction' => CallDirection::class,
            'status' => CallStatus::class,
            'initiation_state' => CallInitiationState::class,
            'disposition' => Disposition::class,
            'disposition_required' => 'boolean',
            'initiation_attempts' => 'integer',
            'ivr_attempts' => 'integer',
            'duration_seconds' => 'integer',
            'pending_reminder_count' => 'integer',
            'initiation_claimed_at' => 'datetime',
            'dial_started_at' => 'datetime',
            'b_leg_reconciled_at' => 'datetime',
            'missed_call_processed_at' => 'datetime',
            'started_at' => 'datetime',
            'answered_at' => 'datetime',
            'ended_at' => 'datetime',
            'disposition_saved_at' => 'datetime',
            'pending_outcome_pushed_at' => 'datetime',
            'last_pending_reminder_at' => 'datetime',
            'pending_reminder_claimed_at' => 'datetime',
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
