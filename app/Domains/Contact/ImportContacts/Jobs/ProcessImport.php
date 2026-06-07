<?php

namespace App\Domains\Contact\ImportContacts\Jobs;

use App\Domains\Contact\ImportContacts\Support\ContactCsvReader;
use App\Models\ImportJob;
use Illuminate\Bus\Batch;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Bus;
use Storage;
use Throwable;

/**
 * Orchestrator job: parses the uploaded file, splits it into fixed-size batch
 * jobs and dispatches them as a single Laravel Bus batch.
 *
 * The HTTP request only creates the import_jobs row and dispatches THIS job, so
 * the request stays well under 500ms even for large files — all parsing and
 * fan-out happens here in the background.
 */
class ProcessImport implements ShouldQueue
{
    use Queueable;

    public function __construct(public int $importJobId)
    {
    }

    public function handle(): void
    {
        $job = ImportJob::find($this->importJobId);
        if ($job === null || $job->isTerminal()) {
            return;
        }

        $job->forceFill([
            'status' => ImportJob::STATUS_PROCESSING,
            'started_at' => $job->started_at ?? now(),
        ])->save();

        try {
            $this->buildAndDispatch($job);
        } catch (Throwable $e) {
            // Setup failure (unreadable/missing file, parse blow-up): fail the
            // import rather than leaving it stuck in processing.
            $job->forceFill([
                'status' => ImportJob::STATUS_FAILED,
                'completed_at' => now(),
            ])->save();

            report($e);
        }
    }

    private function buildAndDispatch(ImportJob $job): void
    {
        $path = Storage::disk(config('import.disk'))->path($job->file_path);
        $reader = new ContactCsvReader($path);

        $total = $reader->countDataRows();
        $batchSize = max(1, (int) config('import.batch_size', 50));
        $totalBatches = (int) ceil($total / $batchSize);

        $job->forceFill([
            'total_rows' => $total,
            'total_batches' => $totalBatches,
        ])->save();

        // Empty file: nothing to do, complete immediately.
        if ($total === 0) {
            $this->finalize($this->importJobId);

            return;
        }

        $jobs = [];
        for ($offset = 0; $offset < $total; $offset += $batchSize) {
            $jobs[] = new ProcessImportBatch($this->importJobId, $offset, $batchSize);
        }

        $importJobId = $this->importJobId;

        // No allowFailures(): the first failed batch cancels the batch, so
        // remaining batches do not start (requirement), and `catch` marks the
        // import failed.
        $batch = Bus::batch($jobs)
            ->name("import:{$importJobId}")
            ->onQueue(config('import.queue'))
            ->catch(function (Batch $batch, Throwable $e) use ($importJobId) {
                ImportJob::whereKey($importJobId)
                    ->whereNotIn('status', ImportJob::TERMINAL_STATUSES)
                    ->update([
                        'status' => ImportJob::STATUS_FAILED,
                        'completed_at' => now(),
                    ]);
            })
            ->finally(function (Batch $batch) use ($importJobId) {
                if ($batch->cancelled()) {
                    // Either user cancellation or a failed batch already handled
                    // by catch(). Mark a still-open job as cancelled.
                    ImportJob::whereKey($importJobId)
                        ->whereNotIn('status', ImportJob::TERMINAL_STATUSES)
                        ->update([
                            'status' => ImportJob::STATUS_CANCELLED,
                            'completed_at' => now(),
                        ]);

                    return;
                }

                (new self($importJobId))->finalize($importJobId);
            })
            ->dispatch();

        $job->forceFill(['batch_id' => $batch->id])->save();
    }

    /**
     * Decide the terminal status once all batches have run. Completed even if
     * some rows failed — unless EVERY row failed.
     */
    public function finalize(int $importJobId): void
    {
        $job = ImportJob::find($importJobId);
        if ($job === null || $job->isTerminal()) {
            return;
        }

        $allFailed = $job->total_rows > 0
            && $job->failed_rows >= $job->total_rows
            && $job->processed_rows === 0;

        $job->forceFill([
            'status' => $allFailed ? ImportJob::STATUS_FAILED : ImportJob::STATUS_COMPLETED,
            'completed_at' => now(),
        ])->save();
    }
}
