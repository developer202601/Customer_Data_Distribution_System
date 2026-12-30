<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use App\Models\CallCenterAssignment;
use App\Models\CallCenterInteraction;
use App\Models\MasterDatasetProcess;

class CallCenterReport extends Model
{
    use HasFactory;

    public const REPORT_TYPE_CALL_CENTER = 'call-center';
    public const REPORT_TYPE_REGIONAL_BILLING = 'regional-billing';

    protected $fillable = [
        'master_dataset_process_id',
        'report_type',
        'token',
        'dataset_month',
        'row_count',
        'row_ids',
    ];

    protected $casts = [
        'row_count' => 'integer',
        'row_ids' => 'array',
    ];

    public function scopeCallCenter($query)
    {
        return $query->where('report_type', self::REPORT_TYPE_CALL_CENTER);
    }

    public function scopeRegionalBilling($query)
    {
        return $query->where('report_type', self::REPORT_TYPE_REGIONAL_BILLING);
    }

    /**
     * Select everything except the row_ids JSON, which can hold hundreds of thousands of ids.
     * Sorting rows that include it makes MySQL fail with error 1038 (out of sort memory),
     * so use this on any ORDER BY query. row_ids reads as null on the resulting models;
     * call refresh() on a model to load it.
     */
    public function scopeWithoutRowIds($query)
    {
        return $query->select([
            'id',
            'master_dataset_process_id',
            'report_type',
            'token',
            'dataset_month',
            'row_count',
            'created_at',
            'updated_at',
        ]);
    }

    public function process(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(MasterDatasetProcess::class, 'master_dataset_process_id');
    }

    public function assignments(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(CallCenterAssignment::class, 'call_center_report_id');
    }

    public function hiddenRows(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(CallCenterReportHiddenRow::class, 'call_center_report_id');
    }

    public function regionReviews(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(CallCenterReportRegionReview::class, 'call_center_report_id');
    }

    public function interactions(): \Illuminate\Database\Eloquent\Relations\HasManyThrough
    {
        return $this->hasManyThrough(
            CallCenterInteraction::class,
            CallCenterAssignment::class,
            'call_center_report_id',
            'assignment_id'
        );
    }
}
