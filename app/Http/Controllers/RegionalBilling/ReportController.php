<?php

namespace App\Http\Controllers\RegionalBilling;

use App\Http\Controllers\Controller;
use App\Models\CallCenterAssignment;
use App\Models\CallCenterReportDraftHiddenRow;
use App\Models\CallCenterReportHiddenRow;
use App\Models\CallCenterReportRegionReview;
use App\Models\CallCenterReport;
use App\Models\MasterDatasetRow;
use App\Models\User;
use App\Support\MasterDatasetExportService;
use Carbon\Carbon;
use Illuminate\Http\UploadedFile;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

class ReportController extends Controller
{
    private const WRITE_CHUNK = 1000;
    private const MAX_REPORTED_ROWS = 20;

    protected function normalizeAssignment(?string $assignment): string
    {
        return strtolower(trim((string) $assignment));
    }

    protected function applyRegionFilter($query, ?string $region): void
    {
        $normalizedRegion = strtolower(trim((string) $region));
        $query->whereRaw('LOWER(TRIM(region)) = ?', [$normalizedRegion]);
    }

    protected function ensureRegionalBillingUser()
    {
        $sessionUser = session('user');
        if (! $sessionUser || ($sessionUser['system'] ?? null) !== 'rb') {
            abort(403);
        }

        return $sessionUser;
    }

    /**
     * Detect if user is an RTOM admin (assignment starts with 'rtom_')
     */
    protected function isRtomAdmin(?string $assignment): bool
    {
        $normalized = $this->normalizeAssignment($assignment);
        return $normalized !== '' && str_starts_with($normalized, 'rtom_');
    }

    /**
     * Detect if user is a region admin (not caller, not supervisor, not rtom, not super)
     */
    protected function isRegionAdmin(?string $assignment): bool
    {
        $normalized = $this->normalizeAssignment($assignment);
        if ($normalized === '') {
            return false;
        }
        return !str_starts_with($normalized, 'caller_')
            && !str_starts_with($normalized, 'supervisor_')
            && !str_starts_with($normalized, 'rtom_')
            && $normalized !== 'super';
    }

    /**
     * Extract RTOM value from assignment (e.g., 'rtom_kx' -> 'kx')
     */
    protected function extractRtomValue(string $assignment): ?string
    {
        $normalized = $this->normalizeAssignment($assignment);
        if (!str_starts_with($normalized, 'rtom_')) {
            return null;
        }
        return substr($normalized, 5); // remove 'rtom_' prefix
    }

    protected function isReviewLocked(?CallCenterReportRegionReview $reviewRecord): bool
    {
        if (!$reviewRecord) {
            return false;
        }

        // Get all unique RTOMs in this region for this report
        $report = CallCenterReport::find($reviewRecord->call_center_report_id);
        if (!$report) {
            return false;
        }

        $reportRowIds = collect($report->row_ids ?? [])
            ->map(fn ($id) => (int) $id)
            ->filter(fn ($id) => $id > 0)
            ->values()
            ->all();

        if (empty($reportRowIds)) {
            return false;
        }

        $normalizedRegion = strtolower(trim($reviewRecord->region_name));

        $allRtoms = MasterDatasetRow::whereIntegerInRaw('id', $reportRowIds)
            ->whereRaw('LOWER(TRIM(region)) = ?', [$normalizedRegion])
            ->whereNotNull('rtom')
            ->where('rtom', '<>', '')
            ->distinct()
            ->pluck('rtom')
            ->map(fn($r) => strtolower(trim($r)))
            ->all();

        if (empty($allRtoms)) {
            return false;
        }

        // Fetch existing passes for these RTOMs
        $passedRtoms = \App\Models\CallCenterReportRtomPass::where('call_center_report_id', $reviewRecord->call_center_report_id)
            ->whereRaw('LOWER(TRIM(region_name)) = ?', [$normalizedRegion])
            ->pluck('rtom')
            ->map(fn($r) => strtolower(trim($r)))
            ->all();

        return count($allRtoms) === count($passedRtoms);
    }

    protected function respondError(Request $request, string $message, int $status = 422)
    {
        if ($request->ajax() || $request->wantsJson()) {
            return response()->json(['message' => $message, 'errors' => ['rows' => [$message]]], $status);
        }

        return back()->withErrors(['rows' => $message]);
    }

    /**
     * Derive region from RTOM by looking up master_dataset_rows where rtom matches
     */
    protected function deriveRegionFromRtom(string $rtomValue): ?string
    {
        $query = MasterDatasetRow::query();

        // Get the latest process ID to restrict the search and avoid a full-table scan on millions of rows
        $latestProcessId = MasterDatasetRow::query()->max('process_id');
        if ($latestProcessId) {
            $query->where('process_id', $latestProcessId);
        }

        $region = $query
            ->whereRaw('LOWER(TRIM(rtom)) = ?', [strtolower(trim($rtomValue))])
            ->whereNotNull('region')
            ->where('region', '<>', '')
            ->value('region');

        // Fallback to full table search in case it's not found in the latest process
        if (!$region) {
            $region = MasterDatasetRow::query()
                ->whereRaw('LOWER(TRIM(rtom)) = ?', [strtolower(trim($rtomValue))])
                ->whereNotNull('region')
                ->where('region', '<>', '')
                ->value('region');
        }

        return $region;
    }

    protected function getRtomAdminRegion(User $user): ?string
    {
        $currentUser = $user->supervisor ? User::find($user->supervisor) : null;
        while ($currentUser) {
            $currentAssignment = $currentUser->assignment ?? null;
            if ($currentAssignment && !str_starts_with($currentAssignment, 'caller_') && !str_starts_with($currentAssignment, 'rtom_') && !str_starts_with($currentAssignment, 'supervisor_') && $currentAssignment !== 'super') {
                return $currentAssignment;
            }
            $currentUser = $currentUser->supervisor ? User::find($currentUser->supervisor) : null;
        }

        $assignment = strtolower(trim((string) $user->assignment));
        $rtomValue = preg_replace('/^rtom_/', '', $assignment);
        return $rtomValue ? $this->deriveRegionFromRtom($rtomValue) : null;
    }

    public function index(Request $request): View|JsonResponse
    {
        $sessionUser = $this->ensureRegionalBillingUser();
        $assignment = $this->normalizeAssignment($sessionUser['assignment'] ?? null);

        // Route RTOM admins to their allocation flow (not regional review)
        if ($this->isRtomAdmin($assignment)) {
            return $this->rtomReportsIndex($request);
        }

        // Route region admins (and other roles) to regional review
        return $this->reviewReport($request);
    }

    /**
     * Reports page for RTOM admins: show allocation interface for distributing to callers
     */
    protected function rtomReportsIndex(Request $request): View
    {
        $sessionUser = $this->ensureRegionalBillingUser();
        $assignment = $this->normalizeAssignment($sessionUser['assignment'] ?? null);
        $rtomValue = $this->extractRtomValue($assignment);

        $dbUser = User::find($sessionUser['id'] ?? 0);
        $region = $dbUser ? $this->getRtomAdminRegion($dbUser) : null;

        if (!$region || !$rtomValue) {
            return view('regionalbilling.reports.index', [
                'region' => $region,
                'rtom' => $rtomValue,
                'reports' => collect(),
                'selectedReport' => null,
            ]);
        }

        // Fetch regional billing reports that have rows for this RTOM and region
        $reports = CallCenterReport::regionalBilling()
            ->with('process')
            ->get()
            ->sortByDesc('created_at') // sorted here: row_ids is too large for MySQL's sort buffer
            ->filter(function (CallCenterReport $report) use ($rtomValue, $region) {
                $rowIds = collect($report->row_ids ?? [])->map(fn($id) => (int) $id)->filter(fn($id) => $id > 0)->values()->all();
                if (empty($rowIds)) {
                    return false;
                }
                // Check if any row has this RTOM and region
                $hasRows = MasterDatasetRow::whereIntegerInRaw('id', $rowIds)
                    ->whereRaw('LOWER(TRIM(rtom)) = ?', [strtolower($rtomValue)])
                    ->whereRaw('LOWER(TRIM(region)) = ?', [strtolower($region)])
                    ->exists();

                if (!$hasRows) {
                    return false;
                }

                // Check if regional review is enabled for this region
                $gateUser = User::where('system', 'rb')
                    ->whereRaw('LOWER(TRIM(assignment)) = ?', [strtolower(trim($region))])
                    ->where('enable_regional_review', 1)
                    ->first();

                if ($gateUser) {
                    $enabledAt = $gateUser->enable_regional_review_enabled_at;
                    if ($enabledAt && $report->created_at && $report->created_at->greaterThanOrEqualTo($enabledAt)) {
                        // Check if the report has been passed for this specific RTOM
                        return \App\Models\CallCenterReportRtomPass::where('call_center_report_id', $report->id)
                            ->whereRaw('LOWER(TRIM(region_name)) = ?', [strtolower(trim($region))])
                            ->whereRaw('LOWER(TRIM(rtom)) = ?', [strtolower(trim($rtomValue))])
                            ->exists();
                    }
                }

                return true;
            })
            ->values();

        $selectedReport = null;
        $requested = $request->query('report');
        if ($reports->isNotEmpty()) {
            if ($requested !== null) {
                $selectedReport = $reports->firstWhere('id', (int) $requested);
            }
            $selectedReport ??= $reports->first();
        }

        if (! $selectedReport) {
            return view('regionalbilling.reports.index', [
                'region' => $region,
                'rtom' => $rtomValue,
                'reports' => $reports,
                'selectedReport' => null,
            ]);
        }

        return $this->rtomReportSummary($request, $selectedReport, $assignment, $reports);
    }

    public function history(Request $request): View
    {
        $sessionUser = $this->ensureRegionalBillingUser();
        $region = $sessionUser['assignment'] ?? null;

        $reports = CallCenterReport::regionalBilling()
            ->withoutRowIds()
            ->whereHas('assignments.row', function ($query) use ($region) {
                $this->applyRegionFilter($query, $region);
            })
            ->orderByDesc('created_at')
            ->paginate(20);

        return view('regionalbilling.reports.history', compact('reports', 'region'));
    }

    public function summary(Request $request, CallCenterReport $report): View|RedirectResponse|\Illuminate\Http\JsonResponse
    {
        abort_if($report->report_type !== CallCenterReport::REPORT_TYPE_REGIONAL_BILLING, 404);
        $sessionUser = $this->ensureRegionalBillingUser();
        $assignment = $this->normalizeAssignment($sessionUser['assignment'] ?? null);

        if ($this->isRtomAdmin($assignment)) {
            return redirect()->route('rb.reports', ['report' => $report->id]);
        }

        $request->merge(['report' => (string) $report->id]);
        return $this->reviewReport($request);
    }

    protected function rtomReportSummary(Request $request, CallCenterReport $report, string $assignment, $reports = null): View
    {
        $rtom = $this->extractRtomValue($assignment);
        abort_if(! $rtom, 403, 'Invalid RTOM admin assignment.');

        $dbUser = User::find(session('user.id') ?? session('user')['id'] ?? 0);
        $region = $dbUser ? $this->getRtomAdminRegion($dbUser) : null;

        if (!$region) {
            abort(403, 'Could not determine region for your RTOM.');
        }

        // Check if regional review is enabled for this region
        $gateUser = User::where('system', 'rb')
            ->whereRaw('LOWER(TRIM(assignment)) = ?', [strtolower(trim($region))])
            ->where('enable_regional_review', 1)
            ->first();

        if ($gateUser) {
            $enabledAt = $gateUser->enable_regional_review_enabled_at;
            if ($enabledAt && $report->created_at && $report->created_at->greaterThanOrEqualTo($enabledAt)) {
                // Check if the report has been passed for this specific RTOM
                $passed = \App\Models\CallCenterReportRtomPass::where('call_center_report_id', $report->id)
                    ->whereRaw('LOWER(TRIM(region_name)) = ?', [strtolower(trim($region))])
                    ->whereRaw('LOWER(TRIM(rtom)) = ?', [strtolower(trim($rtom))])
                    ->exists();
                if (!$passed) {
                    abort(403, 'This report is currently pending regional admin review and has not been passed to your RTOM yet.');
                }
            }
        }

        $search = trim((string) $request->query('q', ''));
        $reportRowIds = collect($report->row_ids ?? [])->map(fn ($id) => (int) $id)->filter(fn ($id) => $id > 0)->values()->all();

        $hiddenRowIds = DB::table('call_center_report_hidden_rows')
            ->where('call_center_report_id', $report->id)
            ->where('report_type', CallCenterReport::REPORT_TYPE_REGIONAL_BILLING)
            ->pluck('master_dataset_row_id')
            ->map(fn ($id) => (int) $id)
            ->all();

        $visibleRowIds = array_values(array_diff($reportRowIds, $hiddenRowIds));

        $rtomScopedRowIds = empty($visibleRowIds)
            ? []
            : MasterDatasetRow::query()
                ->whereIntegerInRaw('id', $visibleRowIds)
                ->whereRaw('LOWER(TRIM(rtom)) = ?', [strtolower($rtom)])
                ->whereRaw('LOWER(TRIM(region)) = ?', [strtolower($region)])
                ->pluck('id')
                ->map(fn ($id) => (int) $id)
                ->values()
                ->all();

        $rowsQuery = MasterDatasetRow::query()->whereIntegerInRaw('id', $rtomScopedRowIds);
        if ($search !== '') {
            $rowsQuery->where(function ($q) use ($search) {
                $q->where('account_num', 'like', '%' . $search . '%')
                    ->orWhere('customer_ref', 'like', '%' . $search . '%')
                    ->orWhere('mobile_contact_tel', 'like', '%' . $search . '%')
                    ->orWhere('new_arrears_value', 'like', '%' . $search . '%');
            });
        }

        $rows = $rowsQuery->orderBy('id')->paginate(15)->withQueryString();

        $assignmentRows = empty($rtomScopedRowIds)
            ? collect()
            : DB::table('call_center_row_assignments as a')
                ->leftJoin('users as u', 'u.id', '=', 'a.assigned_user_id')
                ->where('a.call_center_report_id', $report->id)
                ->where('a.report_type', CallCenterReport::REPORT_TYPE_REGIONAL_BILLING)
                ->whereIntegerInRaw('a.master_dataset_row_id', $rtomScopedRowIds)
                ->where('a.status', '<>', 'completed')
                ->orderBy('a.id', 'asc')
                ->select([
                    'a.master_dataset_row_id',
                    'a.assigned_user_id',
                    'a.accepted',
                    'a.rejected',
                    'a.status',
                    'u.username as agent_username',
                ])
                ->get()
                ->keyBy('master_dataset_row_id');

        $rows->getCollection()->transform(function ($row) use ($assignmentRows) {
            $a = $assignmentRows->get((int) $row->id);
            $row->assigned_user_id = $a->assigned_user_id ?? null;
            $row->assigned_username = $a->agent_username ?? null;
            $row->accepted = (bool) ($a->accepted ?? false);
            $row->rejected = (bool) ($a->rejected ?? false);
            $row->assignment_status = $a->status ?? null;
            return $row;
        });

        $assigned = $assignmentRows->filter(fn ($a) => ! empty($a->assigned_user_id))->count();
        $total = count($rtomScopedRowIds);
        $unassigned = max(0, $total - $assigned);
        $hidden = empty($reportRowIds)
            ? 0
            : MasterDatasetRow::query()
                ->whereIntegerInRaw('id', $hiddenRowIds)
                ->whereRaw('LOWER(TRIM(rtom)) = ?', [strtolower($rtom)])
                ->count();

        $sessionUserId = (int) (session('user.id') ?? session('user')['id'] ?? 0);
        $sessionAssignment = strtolower(trim((string) (session('user.assignment') ?? '')));
        $sharedRtomAdminIds = [];
        if (str_starts_with($sessionAssignment, 'rtom_')) {
            $dbUser = User::find($sessionUserId);
            $region = $dbUser ? $this->getRtomAdminRegion($dbUser) : null;
            if ($region) {
                $rtomValue = substr($sessionAssignment, 5);
                $sharedUsers = User::where('system', 'rb')
                    ->where('status', 1)
                    ->where('assignment', 'rtom_' . $rtomValue)
                    ->get();
                foreach ($sharedUsers as $user) {
                    if ($this->getRtomAdminRegion($user) === $region && $user->id !== $sessionUserId) {
                        $sharedRtomAdminIds[] = (int) $user->id;
                    }
                }
            }
        }
        $supervisorIds = array_merge([$sessionUserId], $sharedRtomAdminIds);

        $callers = User::query()
            ->where('system', 'rb')
            ->where('status', 1)
            ->where('assignment', 'like', 'caller_%')
            ->whereIn('supervisor', $supervisorIds)
            ->orderBy('username')
            ->get();

        $pendingCounts = [];
        foreach ($callers as $caller) {
            $pendingCounts[$caller->id] = DB::table('call_center_row_assignments')
                ->where('call_center_report_id', $report->id)
                ->where('report_type', CallCenterReport::REPORT_TYPE_REGIONAL_BILLING)
                ->whereIntegerInRaw('master_dataset_row_id', $rtomScopedRowIds)
                ->where('assigned_user_id', $caller->id)
                ->where('status', '<>', 'completed')
                ->where(function ($q) {
                    $q->whereNull('accepted')->orWhere('accepted', false);
                })
                ->where(function ($q) {
                    $q->whereNull('rejected')->orWhere('rejected', false);
                })
                ->count();
        }

        $acceptedCounts = DB::table('call_center_row_assignments')
            ->select('assigned_user_id', DB::raw('COUNT(*) as count'))
            ->where('call_center_report_id', $report->id)
            ->where('report_type', CallCenterReport::REPORT_TYPE_REGIONAL_BILLING)
            ->whereIntegerInRaw('master_dataset_row_id', $rtomScopedRowIds)
            ->whereNotNull('assigned_user_id')
            ->where('accepted', true)
            ->groupBy('assigned_user_id')
            ->pluck('count', 'assigned_user_id')
            ->map(fn ($count) => (int) $count)
            ->all();

        $rejectedCounts = DB::table('call_center_row_assignments')
            ->select('assigned_user_id', DB::raw('COUNT(*) as count'))
            ->where('call_center_report_id', $report->id)
            ->where('report_type', CallCenterReport::REPORT_TYPE_REGIONAL_BILLING)
            ->whereIntegerInRaw('master_dataset_row_id', $rtomScopedRowIds)
            ->whereNotNull('assigned_user_id')
            ->where('rejected', true)
            ->where('status', 'pending')
            ->groupBy('assigned_user_id')
            ->pluck('count', 'assigned_user_id')
            ->map(fn ($count) => (int) $count)
            ->all();

        $rejectedAssignments = empty($rtomScopedRowIds)
            ? collect()
            : CallCenterAssignment::regionalBilling()
                ->with(['row', 'rejectedBy', 'agent'])
                ->where('call_center_report_id', $report->id)
                ->whereIntegerInRaw('master_dataset_row_id', $rtomScopedRowIds)
                ->rejected()
                ->where('status', 'pending')
                ->orderByDesc('rejected_at')
                ->get();

        $anyAssigned = $assigned > 0;

        return view('regionalbilling.reports.summary', [
            'report' => $report,
            'reports' => $reports,
            'region' => $region,
            'rtom' => $rtom,
            'assigned' => $assigned,
            'unassigned' => $unassigned,
            'hidden' => $hidden,
            'reviews' => 0,
            'rows' => $rows,
            'search' => $search,
            'callers' => $callers,
            'pendingCounts' => $pendingCounts,
            'acceptedCounts' => $acceptedCounts,
            'rejectedCounts' => $rejectedCounts,
            'rejectedAssignments' => $rejectedAssignments,
            'anyAssigned' => $anyAssigned,
        ]);
    }

    public function updateReviewPreference(Request $request): RedirectResponse
    {
        $this->ensureRegionalBillingUser();

        $data = $request->validate([
            'enable_regional_review' => 'required|in:0,1',
        ]);

        $sessionUserId = (int) (session('user.id') ?? session('user')['id'] ?? 0);
        if ($sessionUserId <= 0) {
            abort(403);
        }

        $enable = (string) $data['enable_regional_review'] === '1';

        User::where('id', $sessionUserId)->update([
            'enable_regional_review' => $enable,
            'enable_regional_review_enabled_at' => $enable ? now() : null,
        ]);

        return redirect()->back()->with('status', 'Review preference updated.');
    }

    public function reviewReport(Request $request): View|\Illuminate\Http\JsonResponse
    {
        $sessionUser = $this->ensureRegionalBillingUser();
        $assignment = $this->normalizeAssignment($sessionUser['assignment'] ?? null);

        // Enforce: only region admins can access regional review (not RTOM admins, callers, supervisors)
        if (!$this->isRegionAdmin($assignment)) {
            abort(403, 'Regional review is only available for region admins.');
        }

        $region = $assignment;
        $normalizedRegion = $this->normalizeRegionName($region);
        $gate = $this->currentRegionAdminReviewGate();
        $reviewOptIn = (bool) ($gate['opt_in'] ?? false);
        /** @var Carbon|null $reviewEnabledAt */
        $reviewEnabledAt = $gate['enabled_at'] ?? null;
        $search = trim((string) $request->query('q', ''));
        $reportId = (int) $request->query('report', 0);
        $showHidden = filter_var($request->query('show_hidden', false), FILTER_VALIDATE_BOOLEAN);
        $showHiddenOnly = filter_var($request->query('show_hidden_only', false), FILTER_VALIDATE_BOOLEAN);

        if ($showHiddenOnly) {
            $showHidden = true;
        }

        $reports = collect();
        if ($reviewOptIn && $reviewEnabledAt) {
            // Sort on ids only: row_ids is too large for MySQL's sort buffer.
            $recentIds = CallCenterReport::regionalBilling()
                ->where('created_at', '>=', $reviewEnabledAt)
                ->orderByDesc('created_at')
                ->limit(20)
                ->pluck('id');

            $reports = CallCenterReport::whereIn('id', $recentIds)->with('process')
                ->get()
                ->sortByDesc('created_at')
                ->filter(function (CallCenterReport $candidate) use ($normalizedRegion) {
                    $ids = collect($candidate->row_ids ?? [])->map(fn ($id) => (int) $id)->filter(fn ($id) => $id > 0)->values()->all();
                    if (empty($ids)) {
                        return false;
                    }

                    return MasterDatasetRow::whereIntegerInRaw('id', $ids)
                        ->whereRaw('LOWER(TRIM(region)) = ?', [$normalizedRegion])
                        ->exists();
                })
                ->values();
        }

        $selectedReport = $reportId > 0
            ? $reports->firstWhere('id', $reportId)
            : $reports->first();

        $reportRows = null;
        $hiddenRowIds = [];
        $reviewRecord = null;
        $isLocked = false;
        $counts = [
            'total' => 0,
            'hidden' => 0,
            'visible' => 0,
        ];

        if ($selectedReport) {
            $reviewRecord = CallCenterReportRegionReview::where('call_center_report_id', $selectedReport->id)
                ->whereRaw('LOWER(TRIM(region_name)) = ?', [$normalizedRegion])
                ->first();
            $isLocked = $this->isReviewLocked($reviewRecord);

            $rowIds = collect($selectedReport->row_ids ?? [])->map(fn ($id) => (int) $id)->filter(fn ($id) => $id > 0)->values()->all();
            if (! empty($rowIds)) {
                $committedHiddenRowIds = CallCenterReportHiddenRow::where('call_center_report_id', $selectedReport->id)
                    ->where('report_type', CallCenterReport::REPORT_TYPE_REGIONAL_BILLING)
                    ->pluck('master_dataset_row_id')
                    ->map(fn ($id) => (int) $id)
                    ->all();
                $draftHiddenRowIds = $this->getDraftHiddenRowIds($selectedReport->id, $normalizedRegion);
                $hiddenRowIds = array_values(array_unique(array_merge($committedHiddenRowIds, $draftHiddenRowIds)));

                $regionRowIds = MasterDatasetRow::query()
                    ->whereIntegerInRaw('id', $rowIds)
                    ->whereRaw('LOWER(TRIM(region)) = ?', [$normalizedRegion])
                    ->pluck('id')
                    ->map(fn ($id) => (int) $id)
                    ->all();

                $hiddenRowIds = array_values(array_intersect($hiddenRowIds, $regionRowIds));
                $counts['total'] = count($regionRowIds);
                $counts['hidden'] = count($hiddenRowIds);
                $counts['visible'] = max(0, $counts['total'] - $counts['hidden']);

                if (! empty($regionRowIds)) {
                    $query = MasterDatasetRow::query()
                        ->whereIntegerInRaw('id', $regionRowIds);

                    if ($showHiddenOnly) {
                        if (! empty($hiddenRowIds)) {
                            $query->whereIntegerInRaw('id', $hiddenRowIds);
                        } else {
                            $query->whereRaw('1 = 0');
                        }
                    } elseif (! $showHidden) {
                        $query->whereIntegerNotInRaw('id', $hiddenRowIds);
                    }

                    if ($search !== '') {
                        $query->where(function ($q) use ($search) {
                            $q->where('account_num', 'like', '%' . $search . '%')
                                ->orWhere('customer_ref', 'like', '%' . $search . '%')
                                ->orWhere('mobile_contact_tel', 'like', '%' . $search . '%')
                                ->orWhere('new_arrears_value', 'like', '%' . $search . '%');
                        });
                    }

                    $reportRows = $query->orderBy('id')->paginate(10)->withQueryString();
                    $reportRows->getCollection()->transform(function ($row) use ($hiddenRowIds) {
                        $row->is_hidden_for_distribution = in_array((int) $row->id, $hiddenRowIds, true);
                        return $row;
                    });
                }
            }
        }

        $rtomsWithDetails = [];
        if ($selectedReport && isset($regionRowIds) && !empty($regionRowIds)) {
            // Get all unique RTOMs in the region for this report
            $allRtoms = MasterDatasetRow::whereIntegerInRaw('id', $regionRowIds)
                ->whereNotNull('rtom')
                ->where('rtom', '<>', '')
                ->distinct()
                ->pluck('rtom')
                ->all();

            $visibleRowIds = array_values(array_diff($regionRowIds, $hiddenRowIds));

            $visibleCounts = empty($visibleRowIds) ? [] : MasterDatasetRow::whereIntegerInRaw('id', $visibleRowIds)
                ->whereNotNull('rtom')
                ->where('rtom', '<>', '')
                ->select('rtom', DB::raw('count(*) as count'))
                ->groupBy('rtom')
                ->pluck('count', 'rtom')
                ->all();

            // Fetch existing passes for these RTOMs
            $rtomPasses = \App\Models\CallCenterReportRtomPass::with('passedBy')
                ->where('call_center_report_id', $selectedReport->id)
                ->whereRaw('LOWER(TRIM(region_name)) = ?', [$normalizedRegion])
                ->get()
                ->keyBy(fn($p) => strtolower(trim($p->rtom)));

            foreach ($allRtoms as $rtomName) {
                $count = $visibleCounts[$rtomName] ?? 0;
                $passRecord = $rtomPasses->get(strtolower(trim($rtomName)));
                $rtomsWithDetails[] = [
                    'name' => $rtomName,
                    'count' => $count,
                    'is_passed' => $passRecord !== null,
                    'passed_at' => $passRecord?->passed_at,
                    'passed_by' => $passRecord?->passedBy?->username ?? $passRecord?->passedBy?->name ?? 'System',
                ];
            }

            // Sort RTOMs alphabetically
            usort($rtomsWithDetails, fn($a, $b) => strcmp($a['name'], $b['name']));
        }

        $passedRtomNames = [];
        if (!empty($rtomsWithDetails)) {
            foreach ($rtomsWithDetails as $rwd) {
                if ($rwd['is_passed']) {
                    $passedRtomNames[] = strtolower(trim($rwd['name']));
                }
            }
        }

        if ($request->ajax() || $request->wantsJson()) {
            $canUnlockReview = $this->isRegionAdmin($assignment);
            $tableHtml = view('regionalbilling.reports._review_table', [
                'selectedReport' => $selectedReport,
                'rows' => $reportRows,
                'showHidden' => $showHidden,
                'showHiddenOnly' => $showHiddenOnly,
                'isLocked' => $isLocked,
                'search' => $search,
                'passedRtomNames' => $passedRtomNames,
                'rtomsWithDetails' => $rtomsWithDetails,
                'canUnlockReview' => $canUnlockReview,
            ])->render();

            return response()->json([
                'table_html' => $tableHtml,
                'counts' => $counts,
                'reviewed_at' => optional($reviewRecord?->reviewed_at)?->toDateTimeString(),
                'is_locked' => $isLocked,
            ]);
        }

        $canUnlockReview = $this->isRegionAdmin($assignment);

        return view('regionalbilling.reports.review', [
            'region' => $region,
            'reviewOptIn' => $reviewOptIn,
            'reviewEnabledAt' => $reviewEnabledAt,
            'reports' => $reports,
            'selectedReport' => $selectedReport,
            'rows' => $reportRows,
            'hiddenRowIds' => $hiddenRowIds,
            'search' => $search,
            'showHidden' => $showHidden,
            'showHiddenOnly' => $showHiddenOnly,
            'counts' => $counts,
            'reviewRecord' => $reviewRecord,
            'canUnlockReview' => $canUnlockReview,
            'rtomsWithDetails' => $rtomsWithDetails,
            'passedRtomNames' => $passedRtomNames,
            'isLocked' => $isLocked,
        ]);
    }

    public function hideRows(Request $request, int $reportId): RedirectResponse|\Illuminate\Http\JsonResponse
    {
        $sessionUser = $this->ensureRegionalBillingUser();
        $assignment = $this->normalizeAssignment($sessionUser['assignment'] ?? null);
        
        // Only region admins can hide/unhide rows
        if (!$this->isRegionAdmin($assignment)) {
            abort(403, 'Only region admins can modify row visibility.');
        }
        
        $region = $assignment;
        $normalizedRegion = $this->normalizeRegionName($region);
        $report = CallCenterReport::regionalBilling()->findOrFail($reportId);

        $respondError = function (string $message, int $status = 422) use ($request) {
            if ($request->ajax() || $request->wantsJson()) {
                return response()->json(['message' => $message, 'errors' => ['rows' => [$message]]], $status);
            }
            return back()->withErrors(['rows' => $message]);
        };

        $gate = $this->currentRegionAdminReviewGate();
        $reviewOptIn = (bool) ($gate['opt_in'] ?? false);
        /** @var Carbon|null $reviewEnabledAt */
        $reviewEnabledAt = $gate['enabled_at'] ?? null;
        if (! $reviewOptIn) {
            return $respondError('Regional Review Gate is disabled.');
        }
        if (! $this->isReportEligibleForCurrentGate($report, $reviewEnabledAt)) {
            return $respondError('This report was generated before Regional Review Gate was enabled and cannot be reviewed.');
        }

        $data = $request->validate([
            'row_ids' => 'required|array|min:1',
            'row_ids.*' => 'integer|min:1',
            'action' => 'nullable|in:hide,unhide',
        ]);

        $action = (string) ($data['action'] ?? 'hide');
        $rowIds = collect($data['row_ids'])->map(fn ($id) => (int) $id)->unique()->values()->all();
        $reportRowIds = collect($report->row_ids ?? [])->map(fn ($id) => (int) $id)->all();
        $validIds = array_values(array_intersect($rowIds, $reportRowIds));

        if (empty($validIds)) {
            return $respondError('No valid rows were selected.');
        }

        $regionScopedIds = MasterDatasetRow::whereIntegerInRaw('id', $validIds)
            ->whereRaw('LOWER(TRIM(region)) = ?', [$normalizedRegion])
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();

        if (empty($regionScopedIds)) {
            return $respondError('Selected rows are outside your region.');
        }

        $reviewRecord = CallCenterReportRegionReview::where('call_center_report_id', $report->id)
            ->whereRaw('LOWER(TRIM(region_name)) = ?', [$normalizedRegion])
            ->first();
        if ($this->isReviewLocked($reviewRecord)) {
            // If the whole region is locked, block
            return $this->respondError($request, 'This review is already passed and locked.', 423);
        }

        // Get passed RTOMs for this report and region
        $passedRtoms = \App\Models\CallCenterReportRtomPass::where('call_center_report_id', $report->id)
            ->whereRaw('LOWER(TRIM(region_name)) = ?', [$normalizedRegion])
            ->pluck('rtom')
            ->map(fn($r) => strtolower(trim($r)))
            ->all();

        if (!empty($passedRtoms)) {
            // Check if any of the regionScopedIds belong to a passed RTOM
            $hasPassedRtomRows = MasterDatasetRow::whereIntegerInRaw('id', $regionScopedIds)
                ->whereIn(DB::raw('LOWER(TRIM(rtom))'), $passedRtoms)
                ->exists();
            if ($hasPassedRtomRows) {
                return $respondError('Some selected rows belong to RTOMs that have already been passed and locked.', 423);
            }
        }

        if ($action === 'unhide') {
            $this->changeDraftHiddenRows($report->id, $normalizedRegion, [], $regionScopedIds);

            if ($request->ajax() || $request->wantsJson()) {
                return response()->json([
                    'message' => count($regionScopedIds) . ' row(s) set as visible in draft review. Use Pass to make it permanent.',
                ]);
            }

            return back()->with('status', count($regionScopedIds) . ' row(s) set as visible in draft review. Use Pass to make it permanent.');
        }

        $this->changeDraftHiddenRows($report->id, $normalizedRegion, $regionScopedIds, []);

        if ($request->ajax() || $request->wantsJson()) {
            return response()->json([
                'message' => count($regionScopedIds) . ' row(s) hidden in draft review. Use Pass to make it permanent.',
            ]);
        }

        return back()->with('status', count($regionScopedIds) . ' row(s) hidden in draft review. Use Pass to make it permanent.');
    }

    public function submitExcludeFile(Request $request, int $reportId): RedirectResponse|JsonResponse
    {
        $sessionUser = $this->ensureRegionalBillingUser();
        $assignment = $this->normalizeAssignment($sessionUser['assignment'] ?? null);

        if (! $this->isRegionAdmin($assignment)) {
            abort(403, 'Only region admins can upload exclusion files.');
        }

        $region = $assignment;
        $normalizedRegion = $this->normalizeRegionName($region);
        $report = CallCenterReport::regionalBilling()->findOrFail($reportId);

        $gate = $this->currentRegionAdminReviewGate();
        $reviewOptIn = (bool) ($gate['opt_in'] ?? false);
        /** @var Carbon|null $reviewEnabledAt */
        $reviewEnabledAt = $gate['enabled_at'] ?? null;
        if (! $reviewOptIn) {
            return $this->respondError($request, 'Regional Review Gate is disabled.');
        }
        if (! $this->isReportEligibleForCurrentGate($report, $reviewEnabledAt)) {
            return $this->respondError($request, 'This report was generated before Regional Review Gate was enabled and cannot be reviewed.');
        }

        $reviewRecord = CallCenterReportRegionReview::where('call_center_report_id', $report->id)
            ->whereRaw('LOWER(TRIM(region_name)) = ?', [$normalizedRegion])
            ->first();
        if ($this->isReviewLocked($reviewRecord)) {
            return $this->respondError($request, 'This review is already passed and locked.', 423);
        }

        $data = $request->validate([
            'exclude_file' => 'required|file|mimes:xlsx|max:20480',
        ]);

        /** @var UploadedFile $file */
        $file = $data['exclude_file'];
        $accountNumbers = $this->extractExcludeAccountNumbers($file);

        if (empty($accountNumbers)) {
            return $this->respondError($request, 'The uploaded exclusion file did not contain any account numbers.');
        }

        $reportRowIds = collect($report->row_ids ?? [])
            ->map(fn ($id) => (int) $id)
            ->filter(fn ($id) => $id > 0)
            ->values()
            ->all();

        if (empty($reportRowIds)) {
            return $this->respondError($request, 'This report has no rows available for exclusion.');
        }

        // Look up by account in chunks and compare ids here, so neither list hits MySQL's parameter limit.
        $reportRowIdSet = array_flip($reportRowIds);
        $matchingRowIds = [];
        $matchedAccounts = [];
        foreach (array_chunk($accountNumbers, self::WRITE_CHUNK) as $accountChunk) {
            $rows = MasterDatasetRow::query()
                ->where('process_id', $report->master_dataset_process_id)
                ->whereRaw('LOWER(TRIM(region)) = ?', [$normalizedRegion])
                ->whereIn('account_num', $accountChunk)
                ->toBase()
                ->get(['id', 'account_num']);

            foreach ($rows as $row) {
                if (isset($reportRowIdSet[(int) $row->id])) {
                    $matchingRowIds[] = (int) $row->id;
                    $matchedAccounts[$this->normalizeLookupValue($row->account_num)] = true;
                }
            }
        }
        $unmatchedCount = max(0, count($accountNumbers) - count($matchedAccounts));

        if (empty($matchingRowIds)) {
            return $this->respondError($request, 'No rows in this report matched the uploaded exclusion file.');
        }

        // Get passed RTOMs for this report and region
        $passedRtoms = \App\Models\CallCenterReportRtomPass::where('call_center_report_id', $report->id)
            ->whereRaw('LOWER(TRIM(region_name)) = ?', [$normalizedRegion])
            ->pluck('rtom')
            ->map(fn($r) => strtolower(trim($r)))
            ->all();

        if (!empty($passedRtoms)) {
            // Filter out any matching row IDs that belong to a passed RTOM
            $passedRtomRowIds = MasterDatasetRow::whereIntegerInRaw('id', $matchingRowIds)
                ->whereIn(DB::raw('LOWER(TRIM(rtom))'), $passedRtoms)
                ->pluck('id')
                ->map(fn ($id) => (int) $id)
                ->all();
            
            $matchingRowIds = array_values(array_diff($matchingRowIds, $passedRtomRowIds));
        }

        if (empty($matchingRowIds)) {
            return $this->respondError($request, 'No eligible (unpassed) rows in this report matched the uploaded exclusion file.');
        }

        $this->changeDraftHiddenRows($report->id, $normalizedRegion, $matchingRowIds, []);

        $message = count($matchingRowIds) . ' row(s) excluded in draft review.';
        if ($unmatchedCount > 0) {
            $message .= ' ' . $unmatchedCount . ' account(s) in the file were not found in this report for your region.';
        }
        $message .= ' Use Pass to make it permanent.';

        if ($request->ajax() || $request->wantsJson()) {
            return response()->json([
                'message' => $message,
                'matched_rows' => count($matchingRowIds),
                'unmatched_accounts' => $unmatchedCount,
            ]);
        }

        return redirect()->route('rb.reports', ['report' => $report->id])
            ->with('status', $message);
    }

    public function submitIncludeFile(Request $request, int $reportId): RedirectResponse|JsonResponse
    {
        $sessionUser = $this->ensureRegionalBillingUser();
        $assignment = $this->normalizeAssignment($sessionUser['assignment'] ?? null);

        if (! $this->isRegionAdmin($assignment)) {
            abort(403, 'Only region admins can upload inclusion files.');
        }

        $region = $assignment;
        $normalizedRegion = $this->normalizeRegionName($region);
        $report = CallCenterReport::regionalBilling()->findOrFail($reportId);

        $gate = $this->currentRegionAdminReviewGate();
        $reviewOptIn = (bool) ($gate['opt_in'] ?? false);
        /** @var Carbon|null $reviewEnabledAt */
        $reviewEnabledAt = $gate['enabled_at'] ?? null;
        if (! $reviewOptIn) {
            return $this->respondError($request, 'Regional Review Gate is disabled.');
        }
        if (! $this->isReportEligibleForCurrentGate($report, $reviewEnabledAt)) {
            return $this->respondError($request, 'This report was generated before Regional Review Gate was enabled and cannot be reviewed.');
        }

        $reviewRecord = CallCenterReportRegionReview::where('call_center_report_id', $report->id)
            ->whereRaw('LOWER(TRIM(region_name)) = ?', [$normalizedRegion])
            ->first();
        if ($this->isReviewLocked($reviewRecord)) {
            return $this->respondError($request, 'This review is already passed and locked.', 423);
        }

        $data = $request->validate([
            'include_file' => 'required|file|mimes:xlsx|max:20480',
        ]);

        /** @var UploadedFile $file */
        $file = $data['include_file'];
        $identifiers = $this->extractIncludeIdentifiers($file);

        if (empty($identifiers)) {
            return $this->respondError($request, 'The uploaded inclusion file did not contain any usable identifiers.');
        }

        $reportRowIds = collect($report->row_ids ?? [])
            ->map(fn ($id) => (int) $id)
            ->filter(fn ($id) => $id > 0)
            ->values()
            ->all();

        if (empty($reportRowIds)) {
            return $this->respondError($request, 'This report has no rows available for inclusion.');
        }

        $reportRows = MasterDatasetRow::query()
            ->whereIntegerInRaw('id', $reportRowIds)
            ->whereRaw('LOWER(TRIM(region)) = ?', [$normalizedRegion])
            ->get(['id', 'customer_ref', 'account_num', 'product_label', 'mobile_contact_tel', 'new_arrears_value', 'region', 'rtom']);

        // Identifiers are never empty strings, so empty columns cannot match.
        $identifierSet = array_flip($identifiers);
        $matchingRows = $reportRows
            ->filter(function (MasterDatasetRow $row) use ($identifierSet) {
                return isset($identifierSet[$this->normalizeLookupValue($row->customer_ref)])
                    || isset($identifierSet[$this->normalizeLookupValue($row->account_num)])
                    || isset($identifierSet[$this->normalizeLookupValue($row->product_label)]);
            })
            ->values();

        $matchingRowIds = $matchingRows
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values()
            ->all();

        if (empty($matchingRowIds)) {
            return $this->respondError($request, 'No rows in this report matched the uploaded inclusion file.');
        }

        $regionRowIds = $reportRows->pluck('id')->map(fn ($id) => (int) $id)->all();

        // Hide everything not in the file and unhide what is; rows of passed RTOMs are left alone.
        $this->changeDraftHiddenRows(
            $report->id,
            $normalizedRegion,
            array_values(array_diff($regionRowIds, $matchingRowIds)),
            $matchingRowIds
        );

        $previewRows = $matchingRows->map(function (MasterDatasetRow $row) use ($identifierSet) {
            $matchedBy = null;
            
            $customerRefNorm = $this->normalizeLookupValue($row->customer_ref);
            $accountNumNorm = $this->normalizeLookupValue($row->account_num);
            $productLabelNorm = $this->normalizeLookupValue($row->product_label);
            
            if (isset($identifierSet[$customerRefNorm])) {
                $matchedBy = 'Customer Ref';
            } elseif (isset($identifierSet[$accountNumNorm])) {
                $matchedBy = 'Account Num';
            } elseif (isset($identifierSet[$productLabelNorm])) {
                $matchedBy = 'Product Label';
            }

            return [
                'id' => (int) $row->id,
                'account_num' => $row->account_num,
                'customer_ref' => $row->customer_ref,
                'product_label' => $row->product_label,
                'mobile_contact_tel' => $row->mobile_contact_tel,
                'new_arrears_value' => $row->new_arrears_value,
                'region' => $row->region,
                'rtom' => $row->rtom,
                'matched_by' => $matchedBy,
            ];
        })->all();

        $message = count($matchingRowIds) . ' row(s) retained by inclusion file. Use Pass to make it permanent.';

        if ($request->ajax() || $request->wantsJson()) {
            return response()->json([
                'message' => $message,
                'matched_rows' => count($matchingRowIds),
                'preview_rows' => $previewRows,
            ]);
        }

        return redirect()->route('rb.reports', ['report' => $report->id])
            ->with('status', $message)
            ->with('rb.reports.include_preview', $previewRows)
            ->with('rb.reports.include_preview_count', count($previewRows));
    }

    public function passReport(Request $request, int $reportId): RedirectResponse
    {
        $sessionUser = $this->ensureRegionalBillingUser();
        $assignment = $this->normalizeAssignment($sessionUser['assignment'] ?? null);
        
        // Only region admins can pass reports
        if (!$this->isRegionAdmin($assignment)) {
            abort(403, 'Only region admins can pass reports for regional review.');
        }

        $rtomInput = trim((string) $request->input('rtom'));
        if ($rtomInput === '') {
            return redirect()->route('rb.reports', ['report' => $reportId])
                ->withErrors(['review' => 'RTOM is required to pass records.']);
        }
        
        $region = $assignment;
        $normalizedRegion = $this->normalizeRegionName($region);
        $report = CallCenterReport::regionalBilling()->findOrFail($reportId);

        $gate = $this->currentRegionAdminReviewGate();
        $reviewOptIn = (bool) ($gate['opt_in'] ?? false);
        /** @var Carbon|null $reviewEnabledAt */
        $reviewEnabledAt = $gate['enabled_at'] ?? null;
        if (! $reviewOptIn) {
            return redirect()->route('rb.reports', ['report' => $report->id])
                ->withErrors(['review' => 'Regional Review Gate is disabled.']);
        }
        if (! $this->isReportEligibleForCurrentGate($report, $reviewEnabledAt)) {
            return redirect()->route('rb.reports', ['report' => $report->id])
                ->withErrors(['review' => 'This report was generated before Regional Review Gate was enabled and cannot be reviewed.']);
        }

        // Check if this specific RTOM has already been passed
        $existingPass = \App\Models\CallCenterReportRtomPass::where('call_center_report_id', $report->id)
            ->whereRaw('LOWER(TRIM(region_name)) = ?', [$normalizedRegion])
            ->whereRaw('LOWER(TRIM(rtom)) = ?', [strtolower($rtomInput)])
            ->first();
        if ($existingPass) {
            return redirect()->route('rb.reports', ['report' => $report->id])
                ->withErrors(['review' => "Records for RTOM {$rtomInput} have already been passed and cannot be changed."]);
        }

        $sessionUserId = (int) (session('user.id') ?? session('user')['id'] ?? 0);
        $reportRowIds = collect($report->row_ids ?? [])->map(fn ($id) => (int) $id)->filter(fn ($id) => $id > 0)->values()->all();
        
        // Find row IDs belonging to this region AND this specific RTOM
        $rtomRowIds = empty($reportRowIds)
            ? []
            : MasterDatasetRow::whereIntegerInRaw('id', $reportRowIds)
                ->whereRaw('LOWER(TRIM(region)) = ?', [$normalizedRegion])
                ->whereRaw('LOWER(TRIM(rtom)) = ?', [strtolower($rtomInput)])
                ->pluck('id')
                ->map(fn ($id) => (int) $id)
                ->values()
                ->all();

        if (empty($rtomRowIds)) {
            return redirect()->route('rb.reports', ['report' => $report->id])
                ->withErrors(['review' => "RTOM {$rtomInput} has no records in this report for your region."]);
        }

        $passed = DB::transaction(function () use ($report, $region, $normalizedRegion, $sessionUserId, $rtomRowIds, $rtomInput) {
            $this->lockReport($report->id);

            // Another click or admin may have passed it while this request was running.
            if (in_array(strtolower($rtomInput), $this->passedRtoms($report->id, $normalizedRegion), true)) {
                return false;
            }

            // Only finalize hidden rows that belong to this RTOM
            $hiddenIdsToCommit = array_values(array_intersect(
                $this->getDraftHiddenRowIds($report->id, $normalizedRegion),
                $rtomRowIds
            ));

            // Delete existing committed exclusions for this RTOM
            if (! empty($rtomRowIds)) {
                CallCenterReportHiddenRow::where('call_center_report_id', $report->id)
                    ->where('report_type', CallCenterReport::REPORT_TYPE_REGIONAL_BILLING)
                    ->whereIntegerInRaw('master_dataset_row_id', $rtomRowIds)
                    ->delete();
            }

            $now = now();
            // Commit new exclusions for this RTOM, with an audit entry for each
            foreach (array_chunk($hiddenIdsToCommit, self::WRITE_CHUNK) as $chunk) {
                $userId = $sessionUserId > 0 ? $sessionUserId : null;
                $common = [
                    'call_center_report_id' => $report->id,
                    'report_type' => CallCenterReport::REPORT_TYPE_REGIONAL_BILLING,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];

                CallCenterReportHiddenRow::insert(array_map(fn (int $rowId) => $common + [
                    'master_dataset_row_id' => $rowId,
                    'hidden_by_user_id' => $userId,
                    'hidden_at' => $now,
                ], $chunk));

                DB::table('call_center_report_row_actions')->insert(array_map(fn (int $rowId) => $common + [
                    'master_dataset_row_id' => $rowId,
                    'action' => 'hide',
                    'acted_by_user_id' => $userId,
                    'acted_at' => $now,
                ], $chunk));
            }

            // The committed rows are no longer drafts
            $this->deleteDraftHiddenRows($report->id, $rtomRowIds);

            // Create the RTOM pass record
            \App\Models\CallCenterReportRtomPass::create([
                'call_center_report_id' => $report->id,
                'region_name' => $region,
                'rtom' => $rtomInput,
                'passed_by_user_id' => $sessionUserId > 0 ? $sessionUserId : null,
                'passed_at' => $now,
            ]);

            // Create a general region review record if it doesn't exist, to keep it compatible with general queries
            $review = CallCenterReportRegionReview::firstOrCreate([
                'call_center_report_id' => $report->id,
                'region_name' => $region,
            ]);
            $review->report_type = CallCenterReport::REPORT_TYPE_REGIONAL_BILLING;
            $review->reviewed_by_user_id = $sessionUserId > 0 ? $sessionUserId : null;
            $review->reviewed_at = $now;
            $review->save();

            return true;
        });

        if (! $passed) {
            return redirect()->route('rb.reports', ['report' => $report->id])
                ->withErrors(['review' => "Records for RTOM {$rtomInput} have already been passed and cannot be changed."]);
        }

        return redirect()->route('rb.reports', ['report' => $report->id])
            ->with('status', "Records for RTOM " . strtoupper($rtomInput) . " passed successfully.");
    }

    public function unlockReview(Request $request, int $reportId): RedirectResponse|JsonResponse
    {
        $sessionUser = $this->ensureRegionalBillingUser();
        $assignment = $this->normalizeAssignment($sessionUser['assignment'] ?? null);

        if (!$this->isRegionAdmin($assignment)) {
            abort(403, 'Only region admins can unlock reviews.');
        }

        $rtomInput = trim((string) $request->input('rtom'));
        if ($rtomInput === '') {
            return redirect()->route('rb.reports', ['report' => $reportId])
                ->withErrors(['review' => 'RTOM is required to unlock records.']);
        }

        $region = $assignment;
        $normalizedRegion = $this->normalizeRegionName($region);
        $report = CallCenterReport::regionalBilling()->findOrFail($reportId);

        $gate = $this->currentRegionAdminReviewGate();
        $reviewOptIn = (bool) ($gate['opt_in'] ?? false);
        /** @var Carbon|null $reviewEnabledAt */
        $reviewEnabledAt = $gate['enabled_at'] ?? null;
        if (! $reviewOptIn) {
            return $this->respondError($request, 'Regional Review Gate is disabled.');
        }
        if (! $this->isReportEligibleForCurrentGate($report, $reviewEnabledAt)) {
            return $this->respondError($request, 'This report was generated before Regional Review Gate was enabled and cannot be reviewed.');
        }

        $reportRowIds = collect($report->row_ids ?? [])->map(fn ($id) => (int) $id)->filter(fn ($id) => $id > 0)->values()->all();
        $rtomRowIds = empty($reportRowIds)
            ? []
            : MasterDatasetRow::whereIntegerInRaw('id', $reportRowIds)
                ->whereRaw('LOWER(TRIM(region)) = ?', [$normalizedRegion])
                ->whereRaw('LOWER(TRIM(rtom)) = ?', [strtolower($rtomInput)])
                ->pluck('id')
                ->map(fn ($id) => (int) $id)
                ->values()
                ->all();

        DB::transaction(function () use ($report, $normalizedRegion, $rtomInput, $rtomRowIds) {
            $this->lockReport($report->id);

            // Delete the pass record
            \App\Models\CallCenterReportRtomPass::where('call_center_report_id', $report->id)
                ->whereRaw('LOWER(TRIM(region_name)) = ?', [$normalizedRegion])
                ->whereRaw('LOWER(TRIM(rtom)) = ?', [strtolower($rtomInput)])
                ->delete();

            $committedHiddenIds = CallCenterReportHiddenRow::where('call_center_report_id', $report->id)
                ->where('report_type', CallCenterReport::REPORT_TYPE_REGIONAL_BILLING)
                ->whereIntegerInRaw('master_dataset_row_id', $rtomRowIds)
                ->pluck('master_dataset_row_id')
                ->map(fn ($id) => (int) $id)
                ->all();

            // Move them back to draft
            $this->changeDraftHiddenRows($report->id, $normalizedRegion, $committedHiddenIds, []);

            // Delete from database committed table
            if (!empty($committedHiddenIds)) {
                CallCenterReportHiddenRow::where('call_center_report_id', $report->id)
                    ->where('report_type', CallCenterReport::REPORT_TYPE_REGIONAL_BILLING)
                    ->whereIntegerInRaw('master_dataset_row_id', $committedHiddenIds)
                    ->delete();
            }

            // Also check if any RTOMs are still passed. If none are, delete the regional review record
            $anyPassed = \App\Models\CallCenterReportRtomPass::where('call_center_report_id', $report->id)
                ->whereRaw('LOWER(TRIM(region_name)) = ?', [$normalizedRegion])
                ->exists();
            if (!$anyPassed) {
                CallCenterReportRegionReview::where('call_center_report_id', $report->id)
                    ->whereRaw('LOWER(TRIM(region_name)) = ?', [$normalizedRegion])
                    ->delete();
            }
        });

        if ($request->ajax() || $request->wantsJson()) {
            return response()->json(['message' => 'Review unlocked for RTOM ' . strtoupper($rtomInput)]);
        }

        return redirect()->route('rb.reports', ['report' => $report->id])
            ->with('status', 'Review unlocked for RTOM ' . strtoupper($rtomInput));
    }

    public function getAgentDetails(Request $request)
    {
        $this->ensureRegionalBillingUser();

        return response()->json([]);
    }

    public function download(Request $request, int $id, MasterDatasetExportService $exportService): StreamedResponse
    {
        $this->ensureRegionalBillingUser();
        $report = CallCenterReport::regionalBilling()->findOrFail($id);

        $format = strtolower((string) $request->query('format', 'xlsx'));
        if (!in_array($format, ['csv', 'xlsx'], true)) {
            abort(400, 'Invalid download format.');
        }

        $process = $report->process;
        if (!$process) {
            abort(404, 'Report dataset not found.');
        }

        $scopedRowIds = $this->scopedDownloadRowIds($report);

        $query = MasterDatasetRow::query()->whereIntegerInRaw('id', $scopedRowIds)->orderBy('id');
        $filename = 'rb_report_' . $report->id . '_' . date('Ymd_His') . ($format === 'csv' ? '.csv' : '.xlsx');

        return $exportService->streamWithSpout($process, $filename, $query, $format);
    }

    public function downloadWithResponses(int $id, MasterDatasetExportService $exportService): StreamedResponse
    {
        $this->ensureRegionalBillingUser();
        $report = CallCenterReport::regionalBilling()->findOrFail($id);

        $process = $report->process;
        if (! $process) {
            abort(404, 'Report dataset not found.');
        }

        $query = MasterDatasetRow::query()->whereIntegerInRaw('id', $this->scopedDownloadRowIds($report));
        $filename = 'rb_report_' . $report->id . '_responses_' . date('Ymd_His') . '.xlsx';

        return $exportService->streamWithResponses($process, $report, $filename, $query);
    }

    /**
     * Report rows the current admin may download, limited to their RTOM or region.
     *
     * @return array<int>
     */
    private function scopedDownloadRowIds(CallCenterReport $report): array
    {
        $sessionUser = $this->ensureRegionalBillingUser();
        $assignment = $this->normalizeAssignment($sessionUser['assignment'] ?? null);

        if ($assignment !== 'super' && ! $this->isRtomAdmin($assignment) && ! $this->isRegionAdmin($assignment)) {
            abort(403, 'Only regional billing administrators can download reports.');
        }

        $reportRowIds = collect($report->row_ids ?? [])->map(fn ($id) => (int) $id)->filter(fn ($id) => $id > 0)->values()->all();
        if (empty($reportRowIds)) {
            abort(404, 'This report has no rows available for download.');
        }

        $hiddenRowIds = DB::table('call_center_report_hidden_rows')
            ->where('call_center_report_id', $report->id)
            ->where('report_type', CallCenterReport::REPORT_TYPE_REGIONAL_BILLING)
            ->pluck('master_dataset_row_id')
            ->map(fn ($id) => (int) $id)
            ->all();

        $visibleRowIds = array_values(array_diff($reportRowIds, $hiddenRowIds));
        if (empty($visibleRowIds)) {
            abort(403, 'No visible rows available for download.');
        }

        $scopedRowIds = $visibleRowIds;

        if ($this->isRtomAdmin($assignment)) {
            $dbUser = User::find($sessionUser['id'] ?? 0);
            $region = $dbUser ? $this->getRtomAdminRegion($dbUser) : null;
            $rtomValue = $this->extractRtomValue($assignment);

            if (!$region || !$rtomValue) {
                abort(403, 'Unable to determine your RTOM or region.');
            }

            $scopedRowIds = MasterDatasetRow::query()
                ->whereIntegerInRaw('id', $visibleRowIds)
                ->whereRaw('LOWER(TRIM(rtom)) = ?', [strtolower($rtomValue)])
                ->whereRaw('LOWER(TRIM(region)) = ?', [strtolower($region)])
                ->pluck('id')
                ->map(fn ($id) => (int) $id)
                ->values()
                ->all();
        } elseif ($this->isRegionAdmin($assignment)) {
            $normalizedRegion = $this->normalizeRegionName($assignment);

            $regionRowIds = MasterDatasetRow::query()
                ->whereIntegerInRaw('id', $visibleRowIds)
                ->whereRaw('LOWER(TRIM(region)) = ?', [$normalizedRegion])
                ->pluck('id')
                ->map(fn ($id) => (int) $id)
                ->values()
                ->all();

            $draftHiddenIds = $this->getDraftHiddenRowIds($report->id, $normalizedRegion);

            $scopedRowIds = empty($draftHiddenIds)
                ? $regionRowIds
                : array_values(array_diff($regionRowIds, $draftHiddenIds));
        }

        if (empty($scopedRowIds)) {
            abort(403, 'No rows available for download within your scope.');
        }

        return $scopedRowIds;
    }

    public function distributeSupervisor(): RedirectResponse
    {
        $this->ensureRegionalBillingUser();

        return redirect()->back()->withErrors(['distribute' => 'Supervisor distribution is not yet implemented for RBC.']);
    }

    /**
     * @return array<int, int>
     */
    private function getDraftHiddenRowIds(int $reportId, string $normalizedRegion): array
    {
        return CallCenterReportDraftHiddenRow::where('call_center_report_id', $reportId)
            ->where('region_name', $normalizedRegion)
            ->pluck('master_dataset_row_id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }

    /**
     * Hide and unhide draft rows. Drafts are shared by the region's admins, so rows are added and
     * removed individually instead of rewriting the list. Rows of passed RTOMs are never changed.
     *
     * @param  array<int, int>  $hideIds
     * @param  array<int, int>  $unhideIds
     */
    private function changeDraftHiddenRows(int $reportId, string $normalizedRegion, array $hideIds, array $unhideIds): void
    {
        DB::transaction(function () use ($reportId, $normalizedRegion, $hideIds, $unhideIds) {
            $this->lockReport($reportId);

            $passedRtoms = $this->passedRtoms($reportId, $normalizedRegion);
            if (! empty($passedRtoms)) {
                $lockedIds = MasterDatasetRow::whereIntegerInRaw('id', array_merge($hideIds, $unhideIds))
                    ->whereIn(DB::raw('LOWER(TRIM(rtom))'), $passedRtoms)
                    ->pluck('id')
                    ->map(fn ($id) => (int) $id)
                    ->all();
                $hideIds = array_diff($hideIds, $lockedIds);
                $unhideIds = array_diff($unhideIds, $lockedIds);
            }

            $this->deleteDraftHiddenRows($reportId, $unhideIds);

            $sessionUserId = (int) (session('user.id') ?? session('user')['id'] ?? 0);
            $now = now();
            foreach (array_chunk($hideIds, self::WRITE_CHUNK) as $chunk) {
                CallCenterReportDraftHiddenRow::insertOrIgnore(array_map(fn (int $rowId) => [
                    'call_center_report_id' => $reportId,
                    'region_name' => $normalizedRegion,
                    'master_dataset_row_id' => $rowId,
                    'hidden_by_user_id' => $sessionUserId > 0 ? $sessionUserId : null,
                    'created_at' => $now,
                    'updated_at' => $now,
                ], $chunk));
            }
        });
    }

    private function deleteDraftHiddenRows(int $reportId, array $rowIds): void
    {
        foreach (array_chunk($rowIds, self::WRITE_CHUNK) as $chunk) {
            CallCenterReportDraftHiddenRow::where('call_center_report_id', $reportId)
                ->whereIntegerInRaw('master_dataset_row_id', $chunk)
                ->delete();
        }
    }

    /** Serialise draft, pass and unlock changes for one report. Call inside a transaction. */
    private function lockReport(int $reportId): void
    {
        CallCenterReport::whereKey($reportId)->lockForUpdate()->value('id');
    }

    /**
     * @return array<int, string> lower-cased RTOM names already passed
     */
    private function passedRtoms(int $reportId, string $normalizedRegion): array
    {
        return \App\Models\CallCenterReportRtomPass::where('call_center_report_id', $reportId)
            ->whereRaw('LOWER(TRIM(region_name)) = ?', [$normalizedRegion])
            ->pluck('rtom')
            ->map(fn ($rtom) => strtolower(trim($rtom)))
            ->all();
    }

    /**
     * Yield [sheet title, row number, cells by column] for every row that has data.
     */
    private function workbookRows(UploadedFile $file, string $field): \Generator
    {
        // Workbooks up to 20 MB are read in this request.
        if (ini_get('memory_limit') !== '-1') {
            ini_set('memory_limit', '1536M');
        }

        try {
            $reader = IOFactory::createReader('Xlsx');
            $reader->setReadDataOnly(true);
            $spreadsheet = $reader->load($file->getRealPath());
        } catch (Throwable $exception) {
            report($exception);

            throw ValidationException::withMessages([
                $field => 'The uploaded workbook could not be read. Open it in Excel, save it again as .xlsx and retry.',
            ]);
        }

        try {
            foreach ($spreadsheet->getAllSheets() as $sheet) {
                foreach ($sheet->getRowIterator(1, $sheet->getHighestDataRow()) as $row) {
                    $cells = [];
                    $cellIterator = $row->getCellIterator();
                    $cellIterator->setIterateOnlyExistingCells(false);

                    foreach ($cellIterator as $cell) {
                        $cells[$cell->getColumn()] = trim((string) $cell->getFormattedValue());
                    }

                    if (implode('', $cells) !== '') {
                        yield [$sheet->getTitle(), (int) $row->getRowIndex(), $cells];
                    }
                }
            }
        } finally {
            $spreadsheet->disconnectWorksheets();
        }
    }

    /**
     * @return array<int, string>
     */
    private function extractExcludeAccountNumbers(UploadedFile $file): array
    {
        $accounts = [];
        $accountColumns = [];
        $blankRows = [];

        foreach ($this->workbookRows($file, 'exclude_file') as [$sheet, $rowIndex, $cells]) {
            if (! isset($accountColumns[$sheet])) {
                foreach ($rowIndex === 1 ? $cells : [] as $column => $value) {
                    if ($this->normalizeHeaderLabel($value) === 'ACCOUNTNUM') {
                        $accountColumns[$sheet] = $column;
                        break;
                    }
                }

                if (! isset($accountColumns[$sheet])) {
                    throw ValidationException::withMessages([
                        'exclude_file' => "Worksheet {$sheet} must have an ACCOUNT_NUM column in its first row.",
                    ]);
                }

                continue;
            }

            $account = $cells[$accountColumns[$sheet]] ?? '';
            if ($account === '') {
                $blankRows[] = "{$sheet} row {$rowIndex}";
            } else {
                $accounts[] = $account;
            }
        }

        if (! empty($blankRows)) {
            $listed = implode(', ', array_slice($blankRows, 0, self::MAX_REPORTED_ROWS));
            $more = count($blankRows) - self::MAX_REPORTED_ROWS;

            throw ValidationException::withMessages([
                'exclude_file' => 'ACCOUNT_NUM is missing in: ' . $listed . ($more > 0 ? " and {$more} more" : '') . '. Nothing was excluded.',
            ]);
        }

        return array_values(array_unique($accounts));
    }

    /**
     * @return array<int, string>
     */
    private function extractIncludeIdentifiers(UploadedFile $file): array
    {
        $identifiers = [];
        $headerColumns = [];
        // Match the normalized header format used below: uppercase alphanumeric only.
        $allowedHeaders = ['CUSTOMERREF', 'ACCOUNTNUM', 'PRODUCTLABEL'];

        foreach ($this->workbookRows($file, 'include_file') as [$sheet, $rowIndex, $cells]) {
            if (! isset($headerColumns[$sheet])) {
                $columns = array_keys(array_filter(
                    $rowIndex === 1 ? $cells : [],
                    fn (string $value) => in_array($this->normalizeHeaderLabel($value), $allowedHeaders, true)
                ));

                if (empty($columns)) {
                    throw ValidationException::withMessages([
                        'include_file' => "Worksheet {$sheet} must have at least one of CUSTOMER_REF, ACCOUNT_NUM, or PRODUCT_LABEL in its first row.",
                    ]);
                }

                $headerColumns[$sheet] = $columns;

                continue;
            }

            foreach ($headerColumns[$sheet] as $column) {
                $value = $this->normalizeLookupValue($cells[$column] ?? '');
                if ($value !== '') {
                    $identifiers[$value] = true;
                }
            }
        }

        // Numeric strings become integer keys, so convert them back.
        return array_map('strval', array_keys($identifiers));
    }

    private function normalizeLookupValue(?string $value): string
    {
        return Str::lower(trim((string) $value));
    }

    private function normalizeHeaderLabel(string $value): string
    {
        return Str::upper(preg_replace('/[^A-Za-z0-9]+/', '', trim($value)) ?: '');
    }

    private function normalizeRegionName(?string $value): string
    {
        $normalized = Str::lower(trim((string) $value));
        $normalized = preg_replace('/\s+/', ' ', $normalized) ?: '';

        return $normalized;
    }

    private function currentRegionAdminReviewGate(): array
    {
        $sessionUserId = (int) (session('user.id') ?? session('user')['id'] ?? 0);
        if ($sessionUserId <= 0) {
            return ['opt_in' => false, 'enabled_at' => null];
        }

        $user = User::select('enable_regional_review', 'enable_regional_review_enabled_at')
            ->where('id', $sessionUserId)
            ->first();

        return [
            'opt_in' => (bool) ($user?->enable_regional_review ?? false),
            'enabled_at' => $user?->enable_regional_review_enabled_at,
        ];
    }

    private function isReportEligibleForCurrentGate(CallCenterReport $report, ?Carbon $enabledAt): bool
    {
        if (! $enabledAt || ! $report->created_at) {
            return false;
        }

        return $report->created_at->greaterThanOrEqualTo($enabledAt);
    }
}
