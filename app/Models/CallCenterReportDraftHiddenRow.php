<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * A row a region admin has hidden but not yet passed. Shared by all admins of the region.
 */
class CallCenterReportDraftHiddenRow extends Model
{
    protected $fillable = [
        'call_center_report_id',
        'region_name',
        'master_dataset_row_id',
        'hidden_by_user_id',
    ];
}
