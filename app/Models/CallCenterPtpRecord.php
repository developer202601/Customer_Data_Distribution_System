<?php

namespace App\Models;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CallCenterPtpRecord extends Model
{
    use HasFactory;

    public const MAX_ROUNDS = 5;

    public const STATUS_PENDING = 'pending';
    public const STATUS_KEPT = 'kept';
    public const STATUS_BROKEN = 'broken';
    public const STATUS_EXPIRED = 'expired';

    protected $table = 'call_center_ptp_records';

    protected $fillable = [
        'assignment_id',
        'agent_id',
        'account_number',
        'report_type',
        'current_round',
        'latest_ptp_date',
        'status',
        'ptp_date_1', 'ptp_reason_1', 'ptp_note_1', 'ptp_logged_at_1', 'ptp_interaction_id_1',
        'ptp_date_2', 'ptp_reason_2', 'ptp_note_2', 'ptp_logged_at_2', 'ptp_interaction_id_2',
        'ptp_date_3', 'ptp_reason_3', 'ptp_note_3', 'ptp_logged_at_3', 'ptp_interaction_id_3',
        'ptp_date_4', 'ptp_reason_4', 'ptp_note_4', 'ptp_logged_at_4', 'ptp_interaction_id_4',
        'ptp_date_5', 'ptp_reason_5', 'ptp_note_5', 'ptp_logged_at_5', 'ptp_interaction_id_5',
    ];

    protected $casts = [
        'current_round' => 'integer',
        'latest_ptp_date' => 'date',
        'ptp_date_1' => 'date', 'ptp_logged_at_1' => 'datetime',
        'ptp_date_2' => 'date', 'ptp_logged_at_2' => 'datetime',
        'ptp_date_3' => 'date', 'ptp_logged_at_3' => 'datetime',
        'ptp_date_4' => 'date', 'ptp_logged_at_4' => 'datetime',
        'ptp_date_5' => 'date', 'ptp_logged_at_5' => 'datetime',
    ];

    public function assignment(): BelongsTo
    {
        return $this->belongsTo(CallCenterAssignment::class, 'assignment_id');
    }

    public function agent(): BelongsTo
    {
        return $this->belongsTo(User::class, 'agent_id');
    }

    public function scopeCallCenter($query)
    {
        return $query->where('report_type', CallCenterReport::REPORT_TYPE_CALL_CENTER);
    }

    public function scopeRegionalBilling($query)
    {
        return $query->where('report_type', CallCenterReport::REPORT_TYPE_REGIONAL_BILLING);
    }

    public function scopeForAgent($query, int $agentId)
    {
        return $query->where('agent_id', $agentId);
    }

    public function scopePending($query)
    {
        return $query->where('status', self::STATUS_PENDING);
    }

    /**
     * Append a Promise-to-Pay round into the next unused slot (up to round 5)
     * without overwriting any previously saved round columns.
     */
    public function appendRound(string $date, ?string $reason, ?string $note, ?int $interactionId = null, ?int $agentId = null): bool
    {
        $nextRound = null;
        for ($round = 1; $round <= self::MAX_ROUNDS; $round++) {
            if (empty($this->{"ptp_date_{$round}"})) {
                $nextRound = $round;
                break;
            }
        }

        if ($nextRound === null) {
            $this->status = self::STATUS_EXPIRED;
            $this->save();

            return false;
        }

        $normalizedDate = Carbon::parse($date)->toDateString();

        $this->{"ptp_date_{$nextRound}"} = $normalizedDate;
        $this->{"ptp_reason_{$nextRound}"} = $reason !== '' ? $reason : null;
        $this->{"ptp_note_{$nextRound}"} = $note !== '' ? $note : null;
        $this->{"ptp_logged_at_{$nextRound}"} = now();
        $this->{"ptp_interaction_id_{$nextRound}"} = $interactionId;

        $this->current_round = $nextRound;
        $this->latest_ptp_date = $normalizedDate;
        $this->status = self::STATUS_PENDING;
        if ($agentId !== null) {
            $this->agent_id = $agentId;
        }

        return $this->save();
    }

    /**
     * Return all recorded PTP rounds (1..5) in chronological round order.
     */
    public function rounds(): array
    {
        $items = [];
        for ($round = 1; $round <= self::MAX_ROUNDS; $round++) {
            $date = $this->{"ptp_date_{$round}"};
            if (! $date) {
                continue;
            }

            $reason = $this->{"ptp_reason_{$round}"};
            $items[] = [
                'round' => $round,
                'date' => $date instanceof Carbon ? $date->toDateString() : (string) $date,
                'reason' => $reason,
                'reason_label' => self::formatReasonLabel($reason),
                'note' => $this->{"ptp_note_{$round}"},
                'logged_at' => $this->{"ptp_logged_at_{$round}"} instanceof Carbon
                    ? $this->{"ptp_logged_at_{$round}"}->toDateTimeString()
                    : null,
                'interaction_id' => $this->{"ptp_interaction_id_{$round}"},
            ];
        }

        return $items;
    }

    public static function formatReasonLabel(?string $reason): ?string
    {
        if (! $reason) {
            return null;
        }

        return ucfirst(str_replace('_', ' ', trim($reason)));
    }

    public function getActiveDateString(): ?string
    {
        if ($this->latest_ptp_date) {
            return $this->latest_ptp_date instanceof Carbon
                ? $this->latest_ptp_date->toDateString()
                : (string) $this->latest_ptp_date;
        }

        $round = max(1, min(self::MAX_ROUNDS, (int) $this->current_round));
        $date = $this->{"ptp_date_{$round}"};

        return $date instanceof Carbon ? $date->toDateString() : ($date ?: null);
    }

    public function isRowPaid(float $threshold = 0.0): bool
    {
        $assignment = $this->assignment;
        if (! $assignment) {
            return false;
        }

        if ($assignment->paid) {
            return true;
        }

        $row = $assignment->row;
        if (! $row) {
            return false;
        }

        if ($row->outstanding_balance !== null) {
            return (float) $row->outstanding_balance < $threshold;
        }

        if ($row->new_arrears_value !== null) {
            $outstanding = (float) $row->new_arrears_value - (float) ($row->payments_value ?? 0);

            return $outstanding < $threshold;
        }

        return false;
    }

    public function serializeForCaller(string $system, float $threshold = 0.0): array
    {
        $assignment = $this->assignment;
        $row = $assignment?->row;
        $isPaid = $this->isRowPaid($threshold);
        $activeDate = $this->getActiveDateString();
        $today = Carbon::today()->toDateString();

        $effectiveStatus = $this->status ?: self::STATUS_PENDING;
        if ($effectiveStatus === self::STATUS_PENDING && $isPaid) {
            $effectiveStatus = self::STATUS_KEPT;
        }

        $dueCategory = $effectiveStatus;
        if ($effectiveStatus === self::STATUS_PENDING && $activeDate) {
            if ($activeDate === $today) {
                $dueCategory = 'due_today';
            } elseif ($activeDate < $today) {
                $dueCategory = 'overdue';
            } else {
                $dueCategory = 'upcoming';
            }
        }

        $arrears = $row?->new_arrears_value !== null ? (float) $row->new_arrears_value : null;
        $paymentsValue = $row?->payments_value !== null ? (float) $row->payments_value : null;
        $outstanding = $row?->outstanding_balance !== null
            ? (float) $row->outstanding_balance
            : ($arrears !== null ? $arrears - ($paymentsValue ?? 0.0) : null);

        $rounds = $this->rounds();
        $latestRound = ! empty($rounds) ? end($rounds) : null;

        return [
            'id' => $this->id,
            'assignment_id' => $this->assignment_id,
            'row_id' => $assignment?->master_dataset_row_id,
            'report_id' => $assignment?->call_center_report_id,
            'account_number' => $this->account_number ?? $row?->account_num ?? $row?->customer_ref,
            'customer_ref' => $row?->customer_ref,
            'address_name' => $row?->address_name,
            'phone' => $row?->mobile_contact_tel,
            'product_label' => $row?->product_label,
            'rtom' => $row?->rtom,
            'arrears' => $arrears,
            'bill' => $row?->latest_bill_mny !== null ? (float) $row->latest_bill_mny : null,
            'payment_value' => $paymentsValue,
            'outstanding_balance' => $outstanding,
            'is_paid' => $isPaid,
            'current_round' => (int) $this->current_round,
            'max_rounds' => self::MAX_ROUNDS,
            'latest_ptp_date' => $activeDate,
            'latest_reason' => $latestRound['reason'] ?? null,
            'latest_reason_label' => $latestRound['reason_label'] ?? null,
            'latest_note' => $latestRound['note'] ?? null,
            'status' => $effectiveStatus,
            'due_category' => $dueCategory,
            'rounds' => $rounds,
            'show_url' => route($system . '.assignments.show', $this->assignment_id),
        ];
    }
}
