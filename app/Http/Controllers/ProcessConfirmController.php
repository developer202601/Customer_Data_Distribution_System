<?php

namespace App\Http\Controllers;

use App\Jobs\ProcessAssignmentJob;
use App\Models\MasterDatasetProcess;
use App\Models\MasterDatasetRow;
use App\Support\MasterDatasetAssignmentConfiguration;
use App\Support\MasterDatasetProcessStatus;
use App\Support\SessionUserResolver;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\View\View;

class ProcessConfirmController extends Controller
{
    private function computeMediumCount(int $processId, string $medium): int
    {
        $query = MasterDatasetRow::query()
            ->where('process_id', $processId)
            ->where('excluded', false)
            ->where(function ($q) {
                $q->whereRaw('LOWER(slt_gl_sub_segment) IN (?, ?, ?)', ['retail', 'micro business', 'microbusiness'])
                  ->orWhereIn('customer_segment', ['11', '35'])
                  ->orWhereRaw('LOWER(customer_segment) IN (?, ?, ?)', ['retail', 'micro business', 'microbusiness']);
            });

        if (strtolower($medium) === 'ftth') {
            $query->whereRaw('LOWER(medium) IN (?, ?)', ['ftth', 'fiber']);
        } else {
            $query->whereRaw('LOWER(medium) = ?', [strtolower($medium)]);
        }

        return $query->count();
    }

    public function create(
        Request $request,
        MasterDatasetAssignmentConfiguration $configuration
    ): View|RedirectResponse
    {
        $process = $this->resolveProcessForConfirmation($request);

        if (! $process) {
            return redirect()->route('master.upload.create');
        }

        // Refresh to ensure we have the very latest status from DB
        $process->refresh();

        if ($process->status === MasterDatasetProcessStatus::READY) {
            return redirect()->route('process.assignments.index');
        }

        if ($process->status === MasterDatasetProcessStatus::FAILED) {
            return redirect()->route('master.upload.create')->withErrors([
                'upload' => $process->failure_reason ?: 'Dataset processing failed. Please upload again.',
            ]);
        }

        // Exclusions have not been submitted yet, or the last attempt failed and can be retried.
        if ($process->status === MasterDatasetProcessStatus::AWAITING_EXCLUSIONS) {
            return redirect()->route('process.exclusions.create');
        }

        // If the user already confirmed and processing resumed, show the running page instead of looping on wait.
        $postConfirmStatuses = [
            MasterDatasetProcessStatus::VIP_CHECKING,
            MasterDatasetProcessStatus::VIP_READY,
            MasterDatasetProcessStatus::RETAIL_MICRO_CHECKING,
            MasterDatasetProcessStatus::RETAIL_MICRO_READY,
            MasterDatasetProcessStatus::EXPORTS_PENDING,
        ];

        if (in_array($process->status, $postConfirmStatuses, true)) {
            return redirect()->route('process.running.show');
        }

        $validConfirmationStatuses = [
            MasterDatasetProcessStatus::WAITING_CONFIRMATION,
            'waiting_confirmation',
            'awaiting_confirmation',
            'staged',
            'records_inserted',
            'exclusions_applied',
        ];

        if (! in_array($process->status, $validConfirmationStatuses, true)) {
            // While the exclusions job is still running, show an HTML waiting page.
            return view('process.confirm-wait', [
                'process' => $process,
            ]);
        }

        $ftthCount = $this->computeMediumCount($process->id, 'ftth');
        $copperCount = $this->computeMediumCount($process->id, 'copper');
        $lteCount = $this->computeMediumCount($process->id, 'lte');

        // Fetch configurations for mediums
        $mediumConfigs = \App\Models\Configurations::whereIn('config_name', ['medium_ftth', 'medium_copper', 'medium_lte'])
            ->get()
            ->keyBy('config_name');

        $activeMediums = [];
        if (isset($mediumConfigs['medium_ftth']) ? $mediumConfigs['medium_ftth']->value == 1 : true) {
            $activeMediums[] = 'FTTH';
        }
        if (isset($mediumConfigs['medium_copper']) ? $mediumConfigs['medium_copper']->value == 1 : false) {
            $activeMediums[] = 'COPPER';
        }
        if (isset($mediumConfigs['medium_lte']) ? $mediumConfigs['medium_lte']->value == 1 : false) {
            $activeMediums[] = 'LTE';
        }

        return view('process.confirm', [
            'process' => $process,
            'ftthCount' => $ftthCount,
            'copperCount' => $copperCount,
            'lteCount' => $lteCount,
            'assignmentConfig' => $configuration->toArray(),
            'activeMediums' => $activeMediums,
        ]);
    }

    private function resolveProcessForConfirmation(Request $request): ?MasterDatasetProcess
    {
        $sessionProcessId = (int) $request->session()->get('master.dataset.process_id');
        $sessionProcess = $sessionProcessId > 0
            ? MasterDatasetProcess::find($sessionProcessId)
            : null;

        // Keep the dataset the user explicitly opened, even if they own a newer one.
        if ($sessionProcess) {
            return $sessionProcess;
        }

        $sessionUserId = (int) data_get($request->session()->get('user'), 'id', 0);
        if ($sessionUserId <= 0) {
            return null;
        }

        $latest = MasterDatasetProcess::query()
            ->where('user_id', $sessionUserId)
            ->orderByDesc('id')
            ->first();

        if ($latest) {
            $request->session()->put('master.dataset.process_id', $latest->id);
        }

        return $latest;
    }

    public function store(
        Request $request,
        SessionUserResolver $resolver,
        MasterDatasetAssignmentConfiguration $configuration
    ): RedirectResponse
    {
        $processId = $request->session()->get('master.dataset.process_id');
        $process = MasterDatasetProcess::find($processId);

        $validConfirmationStatuses = [
            MasterDatasetProcessStatus::WAITING_CONFIRMATION,
            'waiting_confirmation',
            'awaiting_confirmation',
            'staged',
            'records_inserted',
            'exclusions_applied',
        ];

        if (! $process || ! in_array($process->status, $validConfirmationStatuses, true)) {
            return redirect()->route('master.upload.create');
        }

        $validated = $request->validate([
            'upper_range' => 'required|integer|min:0',
            'lower_range' => 'required|integer|min:0|lte:upper_range',
            'call_center_staff_quota' => 'required|integer|min:0',
            'call_center_quota' => 'required|integer|min:0',
            'staff_quota' => 'required|integer|min:0',
            'mediums' => 'sometimes|array',
            'mediums.*' => 'string|in:FTTH,COPPER,LTE',
        ]);
        
        $userContext = $resolver->resolve($request);

        // Fetch configurations for mediums
        $mediumConfigs = \App\Models\Configurations::whereIn('config_name', ['medium_ftth', 'medium_copper', 'medium_lte'])
            ->get()
            ->keyBy('config_name');

        $activeMediums = [];
        if (isset($mediumConfigs['medium_ftth']) ? $mediumConfigs['medium_ftth']->value == 1 : true) {
            $activeMediums[] = 'FTTH';
        }
        if (isset($mediumConfigs['medium_copper']) ? $mediumConfigs['medium_copper']->value == 1 : false) {
            $activeMediums[] = 'COPPER';
        }
        if (isset($mediumConfigs['medium_lte']) ? $mediumConfigs['medium_lte']->value == 1 : false) {
            $activeMediums[] = 'LTE';
        }

        // Default to FTTH if somehow all are off in database
        if (empty($activeMediums)) {
            $activeMediums = ['FTTH'];
        }

        $submittedMediums = $request->input('mediums');
        if (is_array($submittedMediums) && ! empty($submittedMediums)) {
            $validated['mediums'] = $submittedMediums;
        } else {
            $validated['mediums'] = $activeMediums;
        }
        /*
        $validated['mediums'] = $activeMediums;
        */

        $defaults = $configuration->toArray();
        $normalize = static function (array $values): array {
            return [
                'upper_range' => (int) ($values['upper_range'] ?? 0),
                'lower_range' => (int) ($values['lower_range'] ?? 0),
                'call_center_staff_quota' => (int) ($values['call_center_staff_quota'] ?? 0),
                'call_center_quota' => (int) ($values['call_center_quota'] ?? 0),
                'staff_quota' => (int) ($values['staff_quota'] ?? 0),
                'mediums' => $values['mediums'] ?? ['FTTH', 'COPPER', 'LTE'],
            ];
        };

        $validatedNormalized = $normalize($validated);
        $defaultsNormalized = $normalize($defaults);
        // Add default mediums to default snapshot for comparison
        $defaultsNormalized['mediums'] = ['FTTH', 'COPPER', 'LTE'];

        $source = $validatedNormalized === $defaultsNormalized ? 'default' : 'manual';

        // Sum counts of all selected mediums
        $totalSelectedCount = 0;
        foreach ($validatedNormalized['mediums'] as $m) {
            $totalSelectedCount += $this->computeMediumCount($process->id, $m);
        }

        $process->update([
            'assignment_config_source' => $source,
            'assignment_config_overrides' => $validatedNormalized,
            'assignment_config_default_snapshot' => $defaultsNormalized,
            'assignment_config_ftth_count' => $totalSelectedCount,
            'assignment_config_set_by_user_id' => $userContext['id'] ?? null,
            'assignment_config_set_at' => now(),
        ]);

        // Change status to indicate processing has started (prevents redirect loop back to confirm page)
        MasterDatasetProcessStatus::set($process, MasterDatasetProcessStatus::VIP_CHECKING);

        Log::info('Process confirmation submitted; dispatching assignment job.', [
            'process_id' => $process->id,
            'overrides' => $validatedNormalized,
            'source' => $source,
            'user_id' => $userContext['id'] ?? null,
            'user_name' => $userContext['name'] ?? null,
        ]);

        ProcessAssignmentJob::dispatch($process->id, $validatedNormalized, $userContext)
            ->onQueue('exports');

        return redirect()->route('process.running.show');
    }
}
