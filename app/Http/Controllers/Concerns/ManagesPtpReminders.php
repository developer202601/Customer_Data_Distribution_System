<?php

namespace App\Http\Controllers\Concerns;

use App\Models\CallCenterAssignment;
use App\Models\CallCenterInteraction;
use App\Models\CallCenterPtpRecord;
use App\Models\Configurations;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;

trait ManagesPtpReminders
{
    abstract protected function ptpSystem(): string;

    abstract protected function ptpReportType(): string;

    protected function ptpTableExists(): bool
    {
        return Schema::hasTable('call_center_ptp_records');
    }

    protected function getOutstandingThresholdValue(): float
    {
        $threshold = Configurations::where('config_name', 'outstanding_threshold')->value('value');

        return $threshold !== null ? (float) $threshold : 0.0;
    }

    protected function isPromiseToPayOutcome(?string $outcome): bool
    {
        if (! $outcome) {
            return false;
        }

        $normalized = strtolower(trim($outcome));

        return $normalized === 'promise_to_pay'
            || in_array($normalized, ['agreed to pay within 3 days', 'agreed to pay within 7 days'], true);
    }

    /**
     * Create or advance a CallCenterPtpRecord (rounds 1..5) inside the caller's interaction transaction.
     */
    protected function recordPromiseToPayIfApplicable(
        CallCenterAssignment $assignment,
        CallCenterInteraction $interaction,
        array $payload,
        int $agentId
    ): ?CallCenterPtpRecord {
        if (! $this->ptpTableExists()) {
            return null;
        }

        if (! empty($payload['paid'])) {
            CallCenterPtpRecord::where('assignment_id', $assignment->id)
                ->where('status', CallCenterPtpRecord::STATUS_PENDING)
                ->update(['status' => CallCenterPtpRecord::STATUS_KEPT]);

            return null;
        }

        $outcome = $payload['outcome'] ?? null;
        $expectedDate = $payload['payment_expected_at'] ?? null;

        if (! $this->isPromiseToPayOutcome($outcome) || empty($expectedDate)) {
            return null;
        }

        $record = CallCenterPtpRecord::where('assignment_id', $assignment->id)
            ->lockForUpdate()
            ->first();

        if (! $record) {
            $record = new CallCenterPtpRecord([
                'assignment_id' => $assignment->id,
                'agent_id' => $agentId,
                'account_number' => $interaction->account_number,
                'report_type' => $assignment->report_type ?: $this->ptpReportType(),
                'current_round' => 1,
                'status' => CallCenterPtpRecord::STATUS_PENDING,
            ]);
        } else {
            if (! $record->account_number && $interaction->account_number) {
                $record->account_number = $interaction->account_number;
            }
            if (! $record->report_type) {
                $record->report_type = $assignment->report_type ?: $this->ptpReportType();
            }
        }

        $reason = $payload['outcome_detail'] ?? $outcome;
        $note = $payload['note'] ?? null;

        $record->appendRound(
            (string) $expectedDate,
            $reason !== null ? (string) $reason : null,
            $note !== null ? (string) $note : null,
            $interaction->id,
            $agentId
        );

        return $record;
    }

    protected function resolveAuthorizedCallerUserId(Request $request): ?int
    {
        $sessionUser = $request->session()->get('user');
        if (! $sessionUser || ($sessionUser['system'] ?? null) !== $this->ptpSystem()) {
            return null;
        }

        if (($sessionUser['assignment'] ?? null) === 'super') {
            abort(403);
        }

        $userId = $sessionUser['id'] ?? null;

        return $userId ? (int) $userId : null;
    }

    protected function scopePtpRecordsForCaller(int $userId)
    {
        return CallCenterPtpRecord::with(['assignment.row'])
            ->where('report_type', $this->ptpReportType())
            ->where(function ($query) use ($userId) {
                $query->where('agent_id', $userId)
                    ->orWhereHas('assignment', function ($assignmentQuery) use ($userId) {
                        $assignmentQuery->where('assigned_user_id', $userId);
                    });
            });
    }

    public function ptpIndex(Request $request): JsonResponse
    {
        $userId = $this->resolveAuthorizedCallerUserId($request);
        if (! $userId) {
            return response()->json(['error' => 'Unauthenticated'], 401);
        }

        if (! $this->ptpTableExists()) {
            return response()->json([
                'records' => [],
                'counts' => [
                    'total' => 0,
                    'active' => 0,
                    'due_today' => 0,
                    'overdue' => 0,
                    'upcoming' => 0,
                    'kept' => 0,
                    'broken' => 0,
                    'expired' => 0,
                ],
            ]);
        }

        $threshold = $this->getOutstandingThresholdValue();
        $records = $this->scopePtpRecordsForCaller($userId)
            ->orderByRaw("CASE WHEN status = 'pending' THEN 0 ELSE 1 END")
            ->orderBy('latest_ptp_date', 'asc')
            ->orderByDesc('id')
            ->get()
            ->map(fn (CallCenterPtpRecord $record) => $record->serializeForCaller($this->ptpSystem(), $threshold))
            ->values();

        $counts = [
            'total' => $records->count(),
            'active' => $records->whereIn('due_category', ['due_today', 'overdue', 'upcoming'])->count(),
            'due_today' => $records->where('due_category', 'due_today')->count(),
            'overdue' => $records->where('due_category', 'overdue')->count(),
            'upcoming' => $records->where('due_category', 'upcoming')->count(),
            'kept' => $records->where('due_category', 'kept')->count(),
            'broken' => $records->where('due_category', 'broken')->count(),
            'expired' => $records->where('due_category', 'expired')->count(),
        ];

        return response()->json([
            'records' => $records,
            'counts' => $counts,
        ]);
    }

    public function ptpDueToday(Request $request): JsonResponse
    {
        $userId = $this->resolveAuthorizedCallerUserId($request);
        if (! $userId) {
            return response()->json(['error' => 'Unauthenticated'], 401);
        }

        $today = Carbon::today()->toDateString();

        if (! $this->ptpTableExists()) {
            return response()->json([
                'count' => 0,
                'overdue_count' => 0,
                'date' => $today,
                'records' => [],
            ]);
        }

        $threshold = $this->getOutstandingThresholdValue();

        $pending = $this->scopePtpRecordsForCaller($userId)
            ->where('status', CallCenterPtpRecord::STATUS_PENDING)
            ->whereNotNull('latest_ptp_date')
            ->orderByDesc('id')
            ->get();

        $dueTodayRecords = collect();
        $overdueCount = 0;

        foreach ($pending as $record) {
            if ($record->isRowPaid($threshold)) {
                continue;
            }

            $activeDate = $record->getActiveDateString();
            if (! $activeDate) {
                continue;
            }

            if ($activeDate === $today) {
                $dueTodayRecords->push($record->serializeForCaller($this->ptpSystem(), $threshold));
            } elseif ($activeDate < $today) {
                $overdueCount++;
            }
        }

        return response()->json([
            'count' => $dueTodayRecords->count(),
            'overdue_count' => $overdueCount,
            'date' => $today,
            'records' => $dueTodayRecords->values(),
        ]);
    }

    public function ptpUpdateStatus(Request $request, $ptpId): JsonResponse
    {
        $userId = $this->resolveAuthorizedCallerUserId($request);
        if (! $userId) {
            return response()->json(['error' => 'Unauthenticated'], 401);
        }

        $validated = $request->validate([
            'status' => ['required', 'string', Rule::in([
                CallCenterPtpRecord::STATUS_KEPT,
                CallCenterPtpRecord::STATUS_BROKEN,
            ])],
        ]);

        $record = $this->scopePtpRecordsForCaller($userId)->findOrFail($ptpId);
        $record->status = $validated['status'];
        $record->save();

        return response()->json([
            'success' => true,
            'status' => $record->status,
        ]);
    }

    /**
     * Format PTP reminder metadata for rows returned by userRows().
     */
    protected function buildRowReminderMeta(
        ?CallCenterPtpRecord $ptpRecord,
        ?string $latestOutcome,
        ?string $latestPaymentExpected,
        bool $isPaid
    ): array {
        $today = Carbon::today();
        $isReminder = false;
        $reminderType = null;
        $promiseOverdue = false;
        $ptpDate = $latestPaymentExpected;
        $ptpRound = $ptpRecord ? (int) $ptpRecord->current_round : null;
        $ptpStatus = $ptpRecord?->status;
        $ptpRounds = $ptpRecord ? $ptpRecord->rounds() : [];
        $latestRound = ! empty($ptpRounds) ? end($ptpRounds) : null;

        if ($ptpRecord && $ptpRecord->status === CallCenterPtpRecord::STATUS_PENDING && ! $isPaid) {
            $activeDate = $ptpRecord->getActiveDateString();
            if ($activeDate) {
                $ptpDate = $activeDate;
                $isReminder = true;
                try {
                    $parsed = Carbon::parse($activeDate)->startOfDay();
                    if ($parsed->lt($today)) {
                        $reminderType = 'overdue';
                        $promiseOverdue = true;
                    } elseif ($parsed->eq($today)) {
                        $reminderType = 'due_today';
                    } else {
                        $reminderType = 'upcoming';
                    }
                } catch (\Exception $e) {
                    $promiseOverdue = false;
                }
            }
        } elseif (! $ptpRecord && $this->isPromiseToPayOutcome($latestOutcome) && ! $isPaid && ! empty($latestPaymentExpected)) {
            $isReminder = true;
            try {
                $parsed = Carbon::parse($latestPaymentExpected)->startOfDay();
                if ($parsed->lt($today)) {
                    $reminderType = 'overdue';
                    $promiseOverdue = true;
                } elseif ($parsed->eq($today)) {
                    $reminderType = 'due_today';
                } else {
                    $reminderType = 'upcoming';
                }
            } catch (\Exception $e) {
                $promiseOverdue = false;
            }
        }

        return [
            'is_reminder' => $isReminder,
            'reminder_type' => $reminderType,
            'promise_overdue' => $promiseOverdue,
            'latest_payment_expected_at' => $ptpDate,
            'ptp_current_round' => $ptpRound,
            'ptp_status' => $ptpStatus,
            'ptp_reason_label' => $latestRound['reason_label'] ?? null,
            'ptp_note' => $latestRound['note'] ?? null,
            'ptp_rounds' => $ptpRounds,
        ];
    }
}
