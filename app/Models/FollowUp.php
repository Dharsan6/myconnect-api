<?php

namespace App\Models;

use App\Enums\FollowUpQueue;
use App\Enums\FollowUpReason;
use App\Enums\FollowUpStatus;
use App\Models\Concerns\BelongsToBranch;
use Database\Factories\FollowUpFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class FollowUp extends Model
{
    /** @use HasFactory<FollowUpFactory> */
    use BelongsToBranch, HasFactory;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'branch_id',
        'assigned_to',
        'queue',
        'lead_id',
        'customer_id',
        'callback_phone',
        'due_at',
        'status',
        'reason',
        'notes',
        'completed_at',
        'source_call_id',
    ];

    protected $hidden = [
        'due_reminder_sent_at',
        'due_reminder_claimed_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'queue' => FollowUpQueue::class,
            'status' => FollowUpStatus::class,
            'reason' => FollowUpReason::class,
            'due_at' => 'datetime',
            'completed_at' => 'datetime',
            'due_reminder_sent_at' => 'datetime',
            'due_reminder_claimed_at' => 'datetime',
        ];
    }

    public function isOverdue(?\Carbon\CarbonInterface $asOf = null): bool
    {
        if ($this->status === FollowUpStatus::Completed) {
            return false;
        }

        return $this->due_at->lt($asOf ?? now('UTC'));
    }

    public function effectiveStatus(?\Carbon\CarbonInterface $asOf = null): FollowUpStatus
    {
        return $this->isOverdue($asOf)
            ? FollowUpStatus::Overdue
            : $this->status;
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function assignedTo(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_to');
    }

    public function lead(): BelongsTo
    {
        return $this->belongsTo(Lead::class);
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function sourceCall(): BelongsTo
    {
        return $this->belongsTo(Call::class, 'source_call_id');
    }

    public function calls(): HasMany
    {
        return $this->hasMany(Call::class, 'follow_up_id');
    }

    public function interactions(): HasMany
    {
        return $this->hasMany(Interaction::class);
    }
}
