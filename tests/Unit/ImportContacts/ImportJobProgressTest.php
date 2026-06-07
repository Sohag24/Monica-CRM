<?php

namespace Tests\Unit\ImportContacts;

use App\Models\ImportJob;
use PHPUnit\Framework\TestCase;

class ImportJobProgressTest extends TestCase
{
    public function test_progress_pct_from_counters(): void
    {
        $job = new ImportJob([
            'total_rows' => 200,
            'processed_rows' => 40,
            'failed_rows' => 10,
            'status' => ImportJob::STATUS_PROCESSING,
        ]);

        // (40 + 10) / 200 = 25%
        $this->assertSame(25, $job->progressPct());
    }

    public function test_progress_pct_is_zero_when_pending_and_no_total(): void
    {
        $job = new ImportJob(['total_rows' => 0, 'status' => ImportJob::STATUS_PENDING]);
        $this->assertSame(0, $job->progressPct());
    }

    public function test_progress_pct_is_100_when_completed_with_no_rows(): void
    {
        $job = new ImportJob(['total_rows' => 0, 'status' => ImportJob::STATUS_COMPLETED]);
        $this->assertSame(100, $job->progressPct());
    }

    public function test_estimated_remaining_is_null_when_not_processing(): void
    {
        $job = new ImportJob(['status' => ImportJob::STATUS_PENDING]);
        $this->assertNull($job->estimatedRemainingSeconds());
    }

    public function test_terminal_detection(): void
    {
        $this->assertTrue((new ImportJob(['status' => ImportJob::STATUS_COMPLETED]))->isTerminal());
        $this->assertTrue((new ImportJob(['status' => ImportJob::STATUS_CANCELLED]))->isTerminal());
        $this->assertFalse((new ImportJob(['status' => ImportJob::STATUS_PROCESSING]))->isTerminal());
    }
}
