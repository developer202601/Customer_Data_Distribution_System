<?php

namespace Tests\Unit;

use App\Models\CallCenterPtpRecord;
use App\Models\CallCenterReport;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class CallCenterPtpRecordTest extends TestCase
{
    public function test_append_round_records_up_to_five_rounds_without_overwriting_previous_columns(): void
    {
        Carbon::setTestNow('2026-12-01 10:00:00');

        $record = new class extends CallCenterPtpRecord {
            public function save(array $options = []): bool
            {
                return true;
            }

            public function getDateFormat(): string
            {
                return 'Y-m-d H:i:s';
            }
        };

        $record->assignment_id = 42;
        $record->agent_id = 7;
        $record->account_number = '0112345678';
        $record->report_type = CallCenterReport::REPORT_TYPE_REGIONAL_BILLING;

        for ($round = 1; $round <= 5; $round++) {
            $saved = $record->appendRound(
                "2026-12-0{$round}",
                "reason_{$round}",
                "Additional note for round {$round}",
                500 + $round,
                7
            );

            $this->assertTrue($saved);
            $this->assertSame($round, $record->current_round);
            $this->assertSame(CallCenterPtpRecord::STATUS_PENDING, $record->status);
        }

        // Round 6 must not overwrite Round 5 and must mark the record expired.
        $sixthSaved = $record->appendRound('2026-12-10', 'reason_6', 'Should not overwrite', 506, 7);
        $this->assertFalse($sixthSaved);
        $this->assertSame(CallCenterPtpRecord::STATUS_EXPIRED, $record->status);

        for ($round = 1; $round <= 5; $round++) {
            $this->assertSame("2026-12-0{$round}", $record->{"ptp_date_{$round}"}->toDateString());
            $this->assertSame("reason_{$round}", $record->{"ptp_reason_{$round}"});
            $this->assertSame("Additional note for round {$round}", $record->{"ptp_note_{$round}"});
            $this->assertSame(500 + $round, $record->{"ptp_interaction_id_{$round}"});
        }

        $rounds = $record->rounds();
        $this->assertCount(5, $rounds);
        $this->assertSame('Reason 1', $rounds[0]['reason_label']);
        $this->assertSame('2026-12-05', $record->getActiveDateString());

        Carbon::setTestNow();
    }

}
