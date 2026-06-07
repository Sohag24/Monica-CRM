<?php

namespace App\Console\Commands;

use App\Models\ImportJob;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Bus;

/**
 * Detects imports stuck in `processing` past the configured threshold (a batch
 * worker crashed mid-way, so the batch never completed) and recovers them.
 *
 * Recovery strategy: if the Bus batch still exists and has unfinished, retryable
 * work, we leave it to the queue; otherwise the import is marked failed so the
 * user is not left staring at a perpetual spinner. Run on a schedule.
 */
class RecoverStuckImports extends Command
{
    protected $signature = 'import:recover-stuck
                            {--minutes= : Override the stuck threshold in minutes}
                            {--dry-run : Report stuck imports without changing them}';

    protected $description = 'Detect and recover imports stuck in processing.';

    public function handle(): int
    {
        $minutes = (int) ($this->option('minutes') ?: config('import.stuck_after_minutes', 30));
        $threshold = now()->subMinutes($minutes);

        $stuck = ImportJob::where('status', ImportJob::STATUS_PROCESSING)
            ->where('started_at', '<=', $threshold)
            ->get();

        if ($stuck->isEmpty()) {
            $this->info('No stuck imports found.');

            return self::SUCCESS;
        }

        foreach ($stuck as $import) {
            $this->warn("Import #{$import->id} stuck since {$import->started_at} ({$import->processed_rows}/{$import->total_rows}).");

            if ($this->option('dry-run')) {
                continue;
            }

            $batch = $import->batch_id !== null ? Bus::findBatch($import->batch_id) : null;

            if ($batch !== null && ! $batch->finished() && $batch->pendingJobs > 0 && $batch->failedJobs === 0) {
                // Batch still has retryable pending work — leave it to the queue
                // worker / batch retry rather than killing it.
                $this->line("  → batch {$batch->id} still has {$batch->pendingJobs} pending job(s); skipping.");

                continue;
            }

            $import->forceFill([
                'status' => ImportJob::STATUS_FAILED,
                'completed_at' => now(),
            ])->save();

            $this->line("  → marked import #{$import->id} as failed.");
        }

        return self::SUCCESS;
    }
}
