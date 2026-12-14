<?php

namespace App\Support;

use App\Models\MasterDatasetProcess;
use App\Models\MasterDatasetRow;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class MasterDatasetAssignmentService
{
    private const RETAIL_SEGMENTS = ['retail', 'micro business', 'microbusiness'];

    private const MICRO_SEGMENTS = ['micro business', 'microbusiness'];

    private const MICRO_BUSINESS_LABEL = 'micro business';

    private const REGION_LABEL = 'regional billing center';

    private const CALL_CENTER_STAFF_LABEL = 'call center staff';

    private const CALL_CENTER_LABEL = 'call center';

    private const STAFF_LABEL = 'staff';

    private const ENTERPRISE_LABEL = 'enterprise + wholesale';

    private const SME_LABEL = 'sme';

    private const VIP_LABEL = 'VIP';

    private const EXCLUDED_LABEL = 'Excluded';

    private const NO_CALL_LABEL = 'No Call';

    private const CALL_REMINDER_VALUE = 'CALL';

    private const ARREARS_EXPANSION_STEP = 1000;

    private MasterDatasetAssignmentConfiguration $configuration;

    public function __construct(MasterDatasetAssignmentConfiguration $configuration)
    {
        $this->configuration = $configuration;
    }

    public function assign(MasterDatasetProcess $process, ?array $configOverrides = null): array
    {
        return DB::transaction(function () use ($process, $configOverrides) {
            $this->resetAssignableRows($process);
            $this->flagNonCallRows($process);

            $selectedMediums = $configOverrides['mediums'] ?? ['FTTH', 'COPPER', 'LTE'];
            $this->excludeUnselectedMediums($process, $selectedMediums);

            $this->excludeLowBillNonRetail($process);
            // 2026 flow: Micro Business goes to its own sheet, outside the Retail bill/arrears split.
            $this->assignMicroBusiness($process);
            $this->assignRetailHighBillToRegion($process);
            $this->assignRetailArrearsBands($process, $configOverrides);
            $this->assignNonRetailHighBill($process);
            $this->assignRemainderToRegion($process);

            $statistics = $this->collectStatistics($process);

            $process->fill($statistics);
            $process->save();

            return [
                'statistics' => $statistics,
            ];
        });
    }

    private function excludeUnselectedMediums(MasterDatasetProcess $process, array $selectedMediums): void
    {
        $selectedLower = array_map('strtolower', $selectedMediums);

        // Normalize fiber/ftth matching
        if (in_array('ftth', $selectedLower, true) && ! in_array('fiber', $selectedLower, true)) {
            $selectedLower[] = 'fiber';
        }

        $query = MasterDatasetRow::query()
            ->where('process_id', $process->id)
            ->where('excluded', false)
            ->whereNull('assigned_to');

        $query = $this->applyRetailOrMicroFilter($query)
            ->where(function ($q) use ($selectedLower) {
                $q->whereNull('medium')
                    ->orWhereRaw('TRIM(medium) = ?', [''])
                    ->orWhereNotIn(DB::raw('LOWER(TRIM(medium))'), $selectedLower);
            });

        $query->update([
            'excluded' => true,
            'assigned_to' => self::EXCLUDED_LABEL,
            'exclusion_reason' => 'Medium is excluded by user configuration',
            'exclusion_priority' => 5,
        ]);
    }

    private function excludeLowBillNonRetail(MasterDatasetProcess $process): void
    {
        $query = MasterDatasetRow::query()
            ->where('process_id', $process->id)
            ->where('excluded', false)
            ->whereNull('assigned_to')
            ->where('latest_bill_mny', '<', 5000);

        $query = $this->applyNonRetailOrMicroFilter($query);

        $query->update([
            'excluded' => true,
            'assigned_to' => self::EXCLUDED_LABEL,
            'exclusion_reason' => 'Non-Retail with bill value under 5000',
            'exclusion_priority' => 5,
        ]);
    }

    private function resetAssignableRows(MasterDatasetProcess $process): void
    {
        MasterDatasetRow::query()
            ->where('process_id', $process->id)
            ->where('excluded', false)
            ->whereNotIn('assigned_to', [self::VIP_LABEL, self::EXCLUDED_LABEL])
            ->update(['assigned_to' => null]);
    }

    private function flagNonCallRows(MasterDatasetProcess $process): void
    {
        MasterDatasetRow::query()
            ->where('process_id', $process->id)
            ->where('excluded', false)
            ->where(function (Builder $query) {
                $query->whereNull('call_reminder')
                    ->orWhereRaw('UPPER(TRIM(call_reminder)) <> ?', [self::CALL_REMINDER_VALUE]);
            })
            ->update(['assigned_to' => self::NO_CALL_LABEL]);
    }

    private function assignMicroBusiness(MasterDatasetProcess $process): void
    {
        MasterDatasetRow::query()
            ->where('process_id', $process->id)
            ->where('excluded', false)
            ->whereNull('assigned_to')
            ->whereIn(DB::raw('LOWER(TRIM(COALESCE(slt_gl_sub_segment, \'\')))'), self::MICRO_SEGMENTS)
            ->update(['assigned_to' => self::MICRO_BUSINESS_LABEL]);
    }

    private function assignRetailHighBillToRegion(MasterDatasetProcess $process): void
    {
        $query = MasterDatasetRow::query()
            ->where('process_id', $process->id)
            ->where('excluded', false)
            ->whereNull('assigned_to')
            ->where('latest_bill_mny', '>=', 5000);

        $query = $this->applyRetailOrMicroFilter($query);

        $query->update(['assigned_to' => self::REGION_LABEL]);
    }

    private function assignRetailArrearsBands(MasterDatasetProcess $process, ?array $configOverrides = null): void
    {
        $callCenterStaffQuota = $configOverrides['call_center_staff_quota'] ?? $this->configuration->getCallCenterStaffQuota();
        $callCenterQuota = $configOverrides['call_center_quota'] ?? $this->configuration->getCallCenterQuota();
        $staffQuota = $configOverrides['staff_quota'] ?? $this->configuration->getStaffQuota();

        $desiredTotal = $callCenterStaffQuota + $callCenterQuota + $staffQuota;

        $retailMin = $configOverrides['lower_range'] ?? $this->configuration->getRetailLowerBound();
        $retailMax = $configOverrides['upper_range'] ?? $this->configuration->getRetailUpperBound();

        $candidates = MasterDatasetRow::query()
            ->where('process_id', $process->id)
            ->where('excluded', false)
            ->whereNull('assigned_to')
            ->where('latest_bill_mny', '<', 5000)
            ->whereNotNull('new_arrears_value')
            ->where('new_arrears_value', '>', $retailMin)
            ->orderBy('new_arrears_value')
            ->get(['id', 'new_arrears_value', 'slt_gl_sub_segment']);

        $candidates = $this->filterRetailOrMicroCollection($candidates);

        if ($candidates->isEmpty()) {
            return;
        }

        $upperBound = $retailMax;
        $maxArrears = (float) $candidates->max('new_arrears_value');

        while ($upperBound < $maxArrears && $this->countBelowThreshold($candidates, $upperBound) < $desiredTotal) {
            $upperBound += self::ARREARS_EXPANSION_STEP;
        }

        $filtered = $candidates->filter(function ($row) use ($upperBound, $retailMin) {
            $value = (float) $row->new_arrears_value;

            return $value > $retailMin && $value < $upperBound;
        })->values();

        if ($filtered->isEmpty()) {
            return;
        }

        $sliceSize = min($desiredTotal, $filtered->count());
        $start = max(0, intdiv($filtered->count() - $sliceSize, 2));
        $selection = $filtered->slice($start, $sliceSize)->values();

        $callCenterStaffIds = $selection->slice(0, $callCenterStaffQuota)->pluck('id')->all();
        $offset = count($callCenterStaffIds);

        $callCenterIds = $selection->slice($offset, $callCenterQuota)->pluck('id')->all();
        $offset += count($callCenterIds);

        $staffIds = $selection->slice($offset, $staffQuota)->pluck('id')->all();

        if (! empty($callCenterStaffIds)) {
            foreach (array_chunk($callCenterStaffIds, 1000) as $chunk) {
                MasterDatasetRow::query()
                    ->whereIn('id', $chunk)
                    ->update(['assigned_to' => self::CALL_CENTER_STAFF_LABEL]);
            }
        }

        if (! empty($callCenterIds)) {
            foreach (array_chunk($callCenterIds, 1000) as $chunk) {
                MasterDatasetRow::query()
                    ->whereIn('id', $chunk)
                    ->update(['assigned_to' => self::CALL_CENTER_LABEL]);
            }
        }

        if (! empty($staffIds)) {
            foreach (array_chunk($staffIds, 1000) as $chunk) {
                MasterDatasetRow::query()
                    ->whereIn('id', $chunk)
                    ->update(['assigned_to' => self::STAFF_LABEL]);
            }
        }
    }

    private function assignNonRetailHighBill(MasterDatasetProcess $process): void
    {
        $rows = MasterDatasetRow::query()
            ->where('process_id', $process->id)
            ->where('excluded', false)
            ->whereNull('assigned_to')
            ->where('latest_bill_mny', '>=', 5000)
            ->get(['id', 'slt_gl_sub_segment']);

        if ($rows->isEmpty()) {
            return;
        }

        $enterpriseIds = [];
        $smeIds = [];

        foreach ($rows as $row) {
            $segment = strtolower((string) $row->slt_gl_sub_segment);

            if (str_contains($segment, 'sme')) {
                $smeIds[] = $row->id;
            } elseif (str_contains($segment, 'enterprise') || str_contains($segment, 'wholesale') || ! $this->isRetailOrMicroSegment($segment)) {
                $enterpriseIds[] = $row->id;
            }
        }

        if (! empty($enterpriseIds)) {
            foreach (array_chunk($enterpriseIds, 1000) as $chunk) {
                MasterDatasetRow::query()
                    ->whereIn('id', $chunk)
                    ->update(['assigned_to' => self::ENTERPRISE_LABEL]);
            }
        }

        if (! empty($smeIds)) {
            foreach (array_chunk($smeIds, 1000) as $chunk) {
                MasterDatasetRow::query()
                    ->whereIn('id', $chunk)
                    ->update(['assigned_to' => self::SME_LABEL]);
            }
        }
    }

    private function assignRemainderToRegion(MasterDatasetProcess $process): void
    {
        MasterDatasetRow::query()
            ->where('process_id', $process->id)
            ->where('excluded', false)
            ->whereNull('assigned_to')
            ->update(['assigned_to' => self::REGION_LABEL]);
    }

    private function collectStatistics(MasterDatasetProcess $process): array
    {
        $baseQuery = MasterDatasetRow::query()->where('process_id', $process->id);

        return [
            'row_count' => (clone $baseQuery)->count(),
            'excluded_count' => (clone $baseQuery)->where('excluded', true)->count(),
            'call_center_staff_count' => (clone $baseQuery)->where('assigned_to', self::CALL_CENTER_STAFF_LABEL)->count(),
            'call_center_count' => (clone $baseQuery)->where('assigned_to', self::CALL_CENTER_LABEL)->count(),
            'staff_count' => (clone $baseQuery)->where('assigned_to', self::STAFF_LABEL)->count(),
            'region_billing_count' => (clone $baseQuery)->where('assigned_to', self::REGION_LABEL)->count(),
            'vip_count' => (clone $baseQuery)->where('assigned_to', self::VIP_LABEL)->count(),
        ];
    }

    private function applyRetailOrMicroFilter(Builder $query): Builder
    {
        return $query->where(function (Builder $subQuery) {
            $first = true;
            foreach (self::RETAIL_SEGMENTS as $segment) {
                if ($first) {
                    $subQuery->whereRaw('LOWER(COALESCE(slt_gl_sub_segment, "")) = ?', [$segment]);
                    $first = false;
                } else {
                    $subQuery->orWhereRaw('LOWER(COALESCE(slt_gl_sub_segment, "")) = ?', [$segment]);
                }
            }
        });
    }

    private function applyNonRetailOrMicroFilter(Builder $query): Builder
    {
        return $query->where(function (Builder $subQuery) {
            foreach (self::RETAIL_SEGMENTS as $segment) {
                $subQuery->whereRaw('LOWER(COALESCE(slt_gl_sub_segment, "")) != ?', [$segment]);
            }
        });
    }

    private function filterRetailOrMicroCollection(Collection $rows): Collection
    {
        return $rows->filter(function ($row) {
            $segment = strtolower((string) $row->slt_gl_sub_segment);

            return $this->isRetailOrMicroSegment($segment);
        })->values();
    }

    private function isRetailOrMicroSegment(string $segment): bool
    {
        return in_array($segment, self::RETAIL_SEGMENTS, true);
    }

    private function countBelowThreshold(Collection $rows, float $threshold): int
    {
        return $rows->where('new_arrears_value', '<', $threshold)->count();
    }
}
