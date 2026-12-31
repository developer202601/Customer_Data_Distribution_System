<?php

namespace App\Http\Controllers\CallCenter;

use App\Http\Controllers\CallCenter\Concerns\InteractsWithSharedSegmentAdmins;
use App\Http\Controllers\Controller;
use App\Models\CallCenterAssignment;
use App\Models\CallCenterInteraction;
use App\Models\CallCenterReport;
use App\Models\CallCenter\CallCenterUser;
use App\Models\DatasetExport;
use App\Models\MasterDatasetRow;
use App\Models\User;
use App\Support\MasterDatasetExportService;
use Carbon\CarbonPeriod;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ReportController extends Controller
{
    use InteractsWithSharedSegmentAdmins;

    public function index(Request $request): View|\Illuminate\Http\RedirectResponse
    {
        // Reports are owned by segment admins only — super admins are redirected
        $sessionAssignment = strtolower(trim((string) (session('user.assignment') ?? '')));
        if ($sessionAssignment === 'super') {
            return redirect()->route('cc.super.segments');
        }

        $reports = CallCenterReport::callCenter()->withoutRowIds()->with('process')
            ->orderByDesc('created_at')
            ->get();

        $selectedReport = null;
        $requested = $request->query('report');

        if ($reports->isNotEmpty()) {
            if ($requested !== null) {
                $selectedReport = $reports->firstWhere('id', (int) $requested);
            }

            $selectedReport ??= $reports->first();
            $selectedReport->refresh(); // loads row_ids, needed below
        }

        $rejectedAssignments = $selectedReport
            ? CallCenterAssignment::callCenter()->with(['row', 'rejectedBy', 'interactions.agent'])
            ->where('call_center_report_id', $selectedReport->id)
            ->rejected()
            ->where('status', 'pending')
            ->orderByDesc('rejected_at')
            ->get()
            : collect();

        $acceptedAssignments = $selectedReport
            ? CallCenterAssignment::callCenter()->with(['row', 'agent', 'interactions.agent'])
            ->where('call_center_report_id', $selectedReport->id)
            ->where('accepted', true)
            ->orderByDesc('accepted_at')
            ->get()
            : collect();

        $sessionUser    = session('user');
        $sessionAssignment = strtolower(trim((string) ($sessionUser['assignment'] ?? '')));
        $isSegmentAdmin = str_starts_with($sessionAssignment, 'segment_');
        $isSuperAdmin   = $sessionAssignment === 'super';

        // Segment admins see all callers in their shared segment group (same segment)
        if ($isSegmentAdmin) {
            $callerAssignment = 'caller_' . substr($sessionAssignment, strlen('segment_'));
            $sharedIds = $this->getSharedSegmentAdminIds();
            $ccUsers = User::where('system', 'cc')
                ->where('assignment', $callerAssignment)
                ->whereIn('supervisor', $sharedIds)
                ->where('status', 1)
                ->orderBy('username')
                ->get();
        } else {
            $ccUsers = collect();
        }

        $pendingCounts = [];
        foreach ($ccUsers as $u) {
            $query = CallCenterAssignment::callCenter()->where('assigned_user_id', $u->id)
                ->where('call_center_report_id', $selectedReport->id)
                ->pendingApproval();
            $pendingCounts[$u->id] = $selectedReport ? $query->count() : 0;
        }

        // Also compute previous-report pending counts for each user so admins can see carry-overs
        $prevPendingCounts = [];
        if ($selectedReport) {
            $previousReport = CallCenterReport::callCenter()->withoutRowIds()->where('created_at', '<', $selectedReport->created_at)
                ->orderByDesc('created_at')
                ->first();

            if (! $previousReport && $selectedReport->dataset_month) {
                $prevMonth = (string) $selectedReport->dataset_month;
                $previousReport = CallCenterReport::callCenter()->withoutRowIds()->whereNotNull('dataset_month')
                    ->where('dataset_month', '<', $prevMonth)
                    ->orderByDesc('dataset_month')
                    ->first();
            }

            if ($previousReport) {
                foreach ($ccUsers as $u) {
                    $prevPendingCounts[$u->id] = CallCenterAssignment::callCenter()->where('assigned_user_id', $u->id)
                        ->where('call_center_report_id', $previousReport->id)
                        ->pendingApproval()
                        ->count();
                }
            }
        }
        $hiddenRowIds = [];
        if ($selectedReport) {
            $hiddenRowIds = DB::table('call_center_report_hidden_rows')
                ->where('call_center_report_id', $selectedReport->id)
                ->pluck('master_dataset_row_id')
                ->map(fn($id) => (int) $id)
                ->all();
        }

        // Compute assigned / distributable counts. Supervisors should only be able to distribute rows
        // that match their RTOM (and by extension the region(s) where that RTOM appears).
        $assignedCount = 0;
        $allowedRowIds = [];
        $effectiveRowCount = $selectedReport ? max(0, (int) $selectedReport->row_count - count($hiddenRowIds)) : 0;
        if ($selectedReport) {
            $allAssignedForReport = CallCenterAssignment::callCenter()->where('call_center_report_id', $selectedReport->id)->whereNotNull('assigned_user_id');
            $assignedCount = $allAssignedForReport->count();
            $allowedRowIds = collect($selectedReport->row_ids ?? [])->map(fn($id) => (int) $id)->filter(fn($id) => $id > 0)->values()->all();
            $effectiveRowCount = count($allowedRowIds);
        }

        $anyAssigned = $assignedCount > 0;
        $allAssigned = $selectedReport ? ($effectiveRowCount > 0 && $assignedCount >= $effectiveRowCount) : false;
        $distributableRows = $selectedReport ? max(0, $effectiveRowCount - $assignedCount) : 0;
        $bucketRowCount = $effectiveRowCount; // overridden below for segment admins

        // For segment admins, restrict distributable count to their bucket rows only
        if ($isSegmentAdmin && $selectedReport && ! empty($allowedRowIds)) {
            $bucketLabel = $this->segmentBucketLabel($sessionAssignment);
            if ($bucketLabel !== '') {
                $bucketRowIds = \App\Models\MasterDatasetRow::whereIn('id', $allowedRowIds)
                    ->whereRaw('LOWER(TRIM(assigned_to)) = ?', [$bucketLabel])
                    ->pluck('id')
                    ->map(fn($id) => (int) $id)
                    ->values()
                    ->all();
                $bucketAssigned = CallCenterAssignment::callCenter()
                    ->where('call_center_report_id', $selectedReport->id)
                    ->whereIn('master_dataset_row_id', $bucketRowIds)
                    ->whereNotNull('assigned_user_id')
                    ->count();
                $distributableRows = max(0, count($bucketRowIds) - $bucketAssigned);
                $allAssigned = count($bucketRowIds) > 0 && $bucketAssigned >= count($bucketRowIds);
                $anyAssigned = $bucketAssigned > 0;
                $bucketRowCount = count($bucketRowIds);
            } else {
                // Unknown segment — nothing to distribute
                $distributableRows = 0;
                $allAssigned = false;
            }
        }

        $regionalReviewStatus = [
            'hidden_count' => count($hiddenRowIds),
            'pending_regions' => [],
        ];

        $hasInteractions = false;
        if ($selectedReport) {
            $hasInteractions = CallCenterInteraction::whereHas('assignment', fn($query) => $query->where('call_center_report_id', $selectedReport->id))->exists();
        }

        $acceptedUserIds = $acceptedAssignments->pluck('assigned_user_id')->filter()->unique()->values()->all();
        $pendingUserIds = array_keys(array_filter($pendingCounts, function ($count, $uid) use ($acceptedUserIds) {
            return $count > 0 && !in_array($uid, $acceptedUserIds, true);
        }, ARRAY_FILTER_USE_BOTH));

        $rejectedSummary = $rejectedAssignments->groupBy('assigned_user_id')->map(function ($group, $uid) {
            $first = $group->first();
            return [
                'user_id' => $uid,
                'label' => $this->formatAgentLabel(optional($first)->agent ?? null),
                'count' => $group->count(),
                'reason' => optional($first)->rejection_note,
                'last_rejected_at' => optional($first)->rejected_at ? optional($first->rejected_at)->diffForHumans() : null,
            ];
        })->values();

        $rejectedUserIds = $rejectedAssignments->pluck('assigned_user_id')->filter()->unique()->values()->all();
        $nonRejectingUsers = $ccUsers->whereNotIn('id', $rejectedUserIds);

        return view('callcenter.reports.index', [
            'reports' => $reports,
            'selectedReport' => $selectedReport,
            'ccUsers' => $ccUsers,
            'isSegmentAdmin' => $isSegmentAdmin,
            'currentSupervisorId' => $isSegmentAdmin ? ($sessionUser['id'] ?? null) : null,
            'bucketRowCount' => $bucketRowCount ?? $effectiveRowCount,
            'allowedRowIds' => $allowedRowIds,
            'rejectedAssignments' => $rejectedAssignments,
            'acceptedAssignments' => $acceptedAssignments,
            'pendingCounts' => $pendingCounts,
            'prevPendingCounts' => $prevPendingCounts ?? [],
            'anyAssigned' => $anyAssigned,
            'allAssigned' => $allAssigned,
            'distributableRows' => $distributableRows,
            'regionalReviewStatus' => $regionalReviewStatus,
            'hasInteractions' => $hasInteractions,
            'rejectedSummary' => $rejectedSummary,
            'reassignPendingUserIds' => $pendingUserIds,
            'reassignAcceptedUserIds' => $acceptedUserIds,
            'nonRejectingUsers' => $nonRejectingUsers,
        ]);
    }

    public function download(Request $request, int $id, MasterDatasetExportService $exportService): StreamedResponse|RedirectResponse
    {
        $report = CallCenterReport::callCenter()->findOrFail($id);

        $sessionAssignment = strtolower(trim((string) (session('user.assignment') ?? '')));
        $bucketMap = [
            'segment_ccs' => 'call-center-staff',
            'segment_cc'  => 'call-center',
            'segment_s'   => 'staff',
        ];
        $preferredBucket = $bucketMap[$sessionAssignment] ?? null;

        $export = null;
        if ($preferredBucket) {
            $export = DatasetExport::where('token', $report->token)
                ->where('bucket', $preferredBucket)
                ->first();
        }

        if (! $export) {
            $export = DatasetExport::where('token', $report->token)
                ->whereIn('bucket', ['call-center-staff', 'call-center', 'staff'])
                ->orderByRaw("FIELD(bucket, 'call-center-staff', 'call-center', 'staff')")
                ->first();
        }

        if (! $export) {
            abort(404, 'Export file not found for this report.');
        }

        $disk = $export->file_disk ?: config('filesystems.default', 'local');
        $path = $export->file_path;
        $format = strtolower((string) $request->query('format', 'xlsx'));

        if (! in_array($format, ['csv', 'xlsx'], true)) {
            abort(400, 'Invalid download format.');
        }

        if (! Storage::disk($disk)->exists($path)) {
            abort(404, 'Export file not found on disk.');
        }

        $storedExtension = strtolower((string) pathinfo($path, PATHINFO_EXTENSION));

        if ($format === 'csv') {
            if ($storedExtension === 'csv') {
                return Storage::disk($disk)->download($path, $export->filename, [
                    'Content-Type' => 'text/csv',
                ]);
            }

            return Storage::disk($disk)->download($path, $export->filename, [
                'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            ]);
        }

        if ($storedExtension === 'csv') {
            $downloadName = preg_replace('/\.csv$/i', '.xlsx', $export->filename) ?: 'call_center.xlsx';

            return $exportService->xlsxDownload($export, $downloadName)
                ?? redirect()->route('cc.reports', ['report' => $report->id])
                    ->withErrors(['download' => $exportService->xlsxPendingMessage($export)]);
        }

        return Storage::disk($disk)->download($path, $export->filename, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ]);
    }

    public function downloadWithResponses(int $id, MasterDatasetExportService $exportService): StreamedResponse
    {
        $bucketLabel = $this->segmentBucketLabel(strtolower(trim((string) (session('user.assignment') ?? ''))));
        if ($bucketLabel === '') {
            abort(403, 'Only segment admins can download caller responses.');
        }

        $report = CallCenterReport::callCenter()->findOrFail($id);

        $process = $report->process;
        if (! $process) {
            abort(404, 'Report dataset not found.');
        }

        $rowIds = array_map('intval', $report->row_ids ?? []);
        $query = MasterDatasetRow::query()
            ->whereIntegerInRaw('id', $rowIds)
            ->whereRaw('LOWER(TRIM(assigned_to)) = ?', [$bucketLabel]);

        if (! (clone $query)->exists()) {
            abort(404, 'No rows available for your segment in this report.');
        }

        $filename = 'cc_report_' . $report->id . '_responses_' . date('Ymd_His') . '.xlsx';

        return $exportService->streamWithResponses($process, $report, $filename, $query);
    }

    private function segmentBucketLabel(string $assignment): string
    {
        return match ($assignment) {
            'segment_ccs' => 'call center staff',
            'segment_cc'  => 'call center',
            'segment_s'   => 'staff',
            default       => '',
        };
    }

    public function history(): View|\Illuminate\Http\RedirectResponse
    {
        $sessionAssignment = strtolower(trim((string) (session('user.assignment') ?? '')));
        if ($sessionAssignment === 'super') {
            return redirect()->route('cc.super.segments');
        }

        $reports = CallCenterReport::callCenter()->withoutRowIds()->with('process')
            ->orderByDesc('created_at')
            ->get();

        $assignmentStats = CallCenterAssignment::callCenter()->selectRaw(
            'call_center_report_id,
            SUM(CASE WHEN assigned_user_id IS NOT NULL THEN 1 ELSE 0 END) as assigned_rows,
            SUM(CASE WHEN accepted = 1 THEN 1 ELSE 0 END) as accepted_rows,
            SUM(CASE WHEN rejected = 1 THEN 1 ELSE 0 END) as rejected_rows,
            SUM(COALESCE(paid_amount, 0)) as assignment_payments'
        )
            ->groupBy('call_center_report_id')
            ->get()
            ->keyBy('call_center_report_id');

        $interactionStats = CallCenterInteraction::selectRaw(
            'call_center_row_assignments.call_center_report_id as report_id,
            COUNT(*) as interactions,
            SUM(COALESCE(call_center_interactions.paid_amount, 0)) as interaction_payments'
        )
            ->join('call_center_row_assignments', 'call_center_interactions.assignment_id', '=', 'call_center_row_assignments.id')
            ->groupBy('call_center_row_assignments.call_center_report_id')
            ->get()
            ->keyBy('report_id');

        $history = $reports->map(function (CallCenterReport $report) use ($assignmentStats, $interactionStats) {
            $assignmentSummary = $assignmentStats->get($report->id);
            $interactionSummary = $interactionStats->get($report->id);
            $assignedRows = $assignmentSummary?->assigned_rows ?? 0;
            $acceptedRows = $assignmentSummary?->accepted_rows ?? 0;
            $rejectedRows = $assignmentSummary?->rejected_rows ?? 0;
            $assignmentPayments = $assignmentSummary?->assignment_payments ?? 0;
            $interactionPayments = $interactionSummary?->interaction_payments ?? 0;
            $totalPayments = round($interactionPayments, 2);
            $interactions = $interactionSummary?->interactions ?? 0;
            $acceptanceRate = $assignedRows ? round(($acceptedRows / $assignedRows) * 100, 1) : 0;

            return [
                'id' => $report->id,
                'label' => $this->formatReportLabel($report),
                'row_count' => $report->row_count,
                'assigned_rows' => $assignedRows,
                'accepted_rows' => $acceptedRows,
                'rejected_rows' => $rejectedRows,
                'interactions' => $interactions,
                'payment_amount' => $totalPayments,
                'acceptance_rate' => $acceptanceRate,
                'created_at' => $report->created_at,
                'assigner' => optional($report->process)->user_name ?? optional(optional($report->process)->user)->username ?? 'System',
            ];
        });

        $currentYear = Carbon::now()->year;
        $yearPayments = $history->filter(function ($entry) use ($currentYear) {
            $created = $entry['created_at'];
            if (! $created) {
                return false;
            }
            return Carbon::parse($created)->year === $currentYear;
        })->sum('payment_amount');

        return view('callcenter.reports.history', [
            'history' => $history,
            'yearPayments' => $yearPayments,
        ]);
    }

    public function summary(CallCenterReport $report): View|\Illuminate\Http\RedirectResponse
    {
        $sessionAssignment = strtolower(trim((string) (session('user.assignment') ?? '')));
        if ($sessionAssignment === 'super') {
            return redirect()->route('cc.super.segments');
        }

        $label = $this->formatReportLabel($report);
        $assignments = CallCenterAssignment::callCenter()->with(['agent', 'row', 'interactions.agent'])
            ->where('call_center_report_id', $report->id)
            ->get();

        $hiddenRows = DB::table('call_center_report_hidden_rows as h')
            ->leftJoin('master_dataset_rows as r', 'h.master_dataset_row_id', '=', 'r.id')
            ->leftJoin('users as u', 'h.hidden_by_user_id', '=', 'u.id')
            ->where('h.call_center_report_id', $report->id)
            ->orderByDesc('h.hidden_at')
            ->get([
                'h.master_dataset_row_id',
                'h.hidden_at',
                'u.name as hidden_by_name',
                'u.username as hidden_by_username',
                'r.account_num',
                'r.customer_ref',
                'r.mobile_contact_tel',
                'r.region',
                'r.rtom',
            ])
            ->map(function ($item) {
                $actor = trim((string) ($item->hidden_by_name ?? ''));
                if ($actor === '') {
                    $actor = trim((string) ($item->hidden_by_username ?? ''));
                }
                if ($actor === '') {
                    $actor = 'Unknown';
                }

                return [
                    'row_id' => (int) $item->master_dataset_row_id,
                    'account_num' => $item->account_num,
                    'customer_ref' => $item->customer_ref,
                    'phone' => $item->mobile_contact_tel,
                    'region' => $item->region,
                    'rtom' => $item->rtom,
                    'hidden_by' => $actor,
                    'hidden_at' => $item->hidden_at ? Carbon::parse($item->hidden_at) : null,
                ];
            })
            ->values();


        $assignedCount = $assignments->whereNotNull('assigned_user_id')->count();
        $acceptedCount = $assignments->where('accepted', true)->count();
        $acceptanceRate = $assignedCount ? round(($acceptedCount / $assignedCount) * 100, 1) : 0;
        $interactionCollection = $assignments->flatMap->interactions;
        $totalInteractions = $interactionCollection->count();
        $totalPayments = $interactionCollection->sum(fn(CallCenterInteraction $interaction) => $interaction->paid_amount ?? 0);

        $agentMetrics = $assignments->whereNotNull('assigned_user_id')->groupBy('assigned_user_id')->map(function ($group) {
            $acceptedAssignments = $group->where('accepted', true);
            $assignmentCount = $acceptedAssignments->count();
            $paid = $acceptedAssignments->where('paid', true)->count();
            $rejected = $group->where('rejected', true)->count();
            $interactions = $acceptedAssignments->flatMap->interactions;
            $callCount = $interactions->count();
            $paymentAmount = $interactions->sum(fn(CallCenterInteraction $interaction) => $interaction->paid_amount ?? 0);
            $agent = $group->first()->agent;

            return [
                'user_id' => $group->first()->assigned_user_id,
                'name' => $this->formatAgentLabel($agent),
                'assigned_rows' => $assignmentCount,
                'accepted_rows' => $assignmentCount, // since already filtered
                'paid_rows' => $paid,
                'rejected_rows' => $rejected,
                'acceptance_rate' => $group->count() ? round(($assignmentCount / $group->count()) * 100, 1) : 0,
                'coverage' => $assignmentCount ? round(($paid / $assignmentCount) * 100, 1) : 0,
                'call_count' => $callCount,
                'payment_amount' => round($paymentAmount, 2),
            ];
        })->values()->filter(fn($m) => $m['assigned_rows'] > 0);

        $agentCollection = $agentMetrics->sortByDesc('payment_amount')->values();
        $topAgentByPayment = $agentCollection->first();
        $topAgentByCoverage = $agentCollection->sortByDesc('coverage')->first();
        $topAgentByCalls = $agentCollection->sortByDesc('call_count')->first();

        $earliestAssignment = $assignments->whereNotNull('created_at')->min('created_at');
        $reportStart = Carbon::parse($earliestAssignment ?? $report->created_at ?? Carbon::now())->startOfDay();

        $nextReport = CallCenterReport::callCenter()->withoutRowIds()->where('created_at', '>', $report->created_at)
            ->orderBy('created_at')
            ->first();

        $nextAssignmentStart = $nextReport
            ? CallCenterAssignment::callCenter()->where('call_center_report_id', $nextReport->id)
            ->whereNotNull('created_at')
            ->orderBy('created_at')
            ->value('created_at')
            : null;

        $reportEndCandidate = $nextAssignmentStart
            ? Carbon::parse($nextAssignmentStart)
            : Carbon::parse($report->updated_at ?? $report->created_at ?? Carbon::now());

        $reportEnd = $reportEndCandidate->copy()->endOfDay();
        if ($reportEnd->lessThan($reportStart)) {
            $reportEnd = $reportStart->copy();
        }

        $interactionCounts = $this->groupCountsByDate($interactionCollection);
        $dailyBestAgents = $this->buildDailyBestAgents($interactionCollection);
        $callsCalendar = $this->buildDailyCalendar($interactionCounts, $reportStart, $reportEnd);
        $callsPerWeek = $this->summarizeWeeklyFrom($interactionCounts, $reportStart, $reportEnd);

        $nonAcceptedAssignments = CallCenterAssignment::callCenter()->with(['agent', 'row', 'rejectedBy'])
            ->where('call_center_report_id', $report->id)
            ->whereNotNull('assigned_user_id')
            ->where('accepted', false)
            ->orderByDesc('created_at')
            ->get();

        return view('callcenter.reports.summary', [
            'report' => $report,
            'label' => $label,
            'assigner' => optional($report->process)->user_name ?? optional(optional($report->process)->user)->username ?? 'System',
            'hiddenRows' => $hiddenRows,
            'assignedCount' => $assignedCount,
            'acceptedCount' => $acceptedCount,
            'acceptanceRate' => $acceptanceRate,
            'totalInteractions' => $totalInteractions,
            'totalPayments' => round($totalPayments, 2),
            'agentMetrics' => $agentCollection,
            'topAgentByPayment' => $topAgentByPayment,
            'topAgentByCoverage' => $topAgentByCoverage,
            'topAgentByCalls' => $topAgentByCalls,
            'callsCalendar' => $callsCalendar,
            'callsPerWeek' => $callsPerWeek,
            'reportStart' => $reportStart,
            'reportEnd' => $reportEnd,
            'dailyBestAgents' => $dailyBestAgents,
            'nonAcceptedAssignments' => $nonAcceptedAssignments,
        ]);
    }

    private function formatReportLabel(CallCenterReport $report): string
    {
        $month = $report->dataset_month;
        if ($month && strlen($month) === 6) {
            return substr($month, 0, 4) . '/' . substr($month, 4, 2) . ' report';
        }

        return 'Report #' . $report->id;
    }

    private function formatAgentLabel(?User $agent): string
    {
        if (! $agent) {
            return 'Unassigned';
        }

        $name = trim((string) ($agent->name ?? ''));
        $username = trim((string) ($agent->username ?? ''));

        if ($name && $username) {
            return $name . ' (' . $username . ')';
        }

        if ($name) {
            return $name;
        }

        if ($username) {
            return $username;
        }

        return 'Agent ' . ($agent->id ?? 'unknown');
    }

    private function groupCountsByDate(Collection $interactions): array
    {
        return $interactions
            ->filter(fn($interaction) => $interaction->created_at)
            ->groupBy(fn($interaction) => $interaction->created_at->toDateString())
            ->map(fn($group) => $group->count())
            ->all();
    }

    private function buildDailyBestAgents(Collection $interactions): array
    {
        return $interactions
            ->filter(fn($interaction) => $interaction->created_at)
            ->groupBy(fn($interaction) => $interaction->created_at->toDateString())
            ->mapWithKeys(function (Collection $group, string $date) {
                $agentBuckets = $group->groupBy(fn($interaction) => $interaction->agent?->id ?? 'unassigned');
                $best = $agentBuckets->map(function (Collection $bucket, $agentId) {
                    $interaction = $bucket->first();
                    $name = optional($interaction->agent)->username
                        ?? ($agentId === 'unassigned' ? 'Unassigned' : 'Agent ' . $agentId);
                    return [
                        'name' => $name,
                        'calls' => $bucket->count(),
                    ];
                })->sortByDesc('calls')->values()->first();

                return [$date => $best];
            })
            ->filter()
            ->all();
    }

    private function buildDailyCalendar(array $counts, Carbon $start, Carbon $end): array
    {
        $startOfWeek = $start->copy()->startOfWeek();
        $endDate = $end->copy()->endOfWeek();
        $period = CarbonPeriod::create($startOfWeek, '1 day', $endDate);
        $weeks = [];
        $currentWeek = [];

        foreach ($period as $date) {
            $currentWeek[] = [
                'date' => $date->copy(),
                'count' => $counts[$date->toDateString()] ?? 0,
                'isStartDate' => $date->isSameDay($start),
                'in_range' => $date->between($start, $end, true),
            ];

            if (count($currentWeek) === 7) {
                $weeks[] = $currentWeek;
                $currentWeek = [];
            }
        }

        return [
            'weeks' => $weeks,
            'startLabel' => $start->format('M j, Y'),
            'endLabel' => $end->format('M j, Y'),
        ];
    }

    private function summarizeWeeklyFrom(array $counts, Carbon $start, Carbon $end): array
    {
        $firstWeekStart = $start->copy()->startOfWeek();
        $lastWeekStart = $end->copy()->startOfWeek();
        $weekSpan = (int) floor($firstWeekStart->diffInDays($lastWeekStart) / 7) + 1;
        return collect(range(0, max($weekSpan - 1, 0)))->map(function (int $offset) use ($counts, $firstWeekStart) {
            $weekStart = $firstWeekStart->copy()->addWeeks($offset);
            $weekEnd = $weekStart->copy()->endOfWeek();

            return [
                'label' => $weekStart->format('M j') . ' – ' . $weekEnd->format('M j'),
                'count' => $this->sumCountsBetween($counts, $weekStart, $weekEnd),
            ];
        })->values()->all();
    }

    private function sumCountsBetween(array $counts, Carbon $start, Carbon $end): int
    {
        $total = 0;
        foreach ($counts as $date => $value) {
            $current = Carbon::parse($date);
            if ($current->between($start, $end, true)) {
                $total += $value;
            }
        }

        return $total;
    }

    public function getAgentDetails(Request $request)
    {
        $userId = $request->query('user_id');
        $agent = User::find($userId);

        if (!$agent) {
            return response()->json(['error' => 'Agent not found'], 404);
        }

        $supervisor = null;
        $region = null;

        $supervisorUser = $agent->supervisor ? User::find($agent->supervisor) : null;
        $supervisor = $supervisorUser ? $this->formatAgentLabel($supervisorUser) : 'N/A';

        $region = $supervisorUser ? $supervisorUser->assignment : 'N/A';

        return response()->json([
            'name' => $this->formatAgentLabel($agent),
            'supervisor' => $supervisor,
            'rtom' => 'N/A',
            'region' => $region,
        ]);
    }
}
