<?php

namespace App\Domains\Contact\ImportContacts\Jobs;

use App\Domains\Contact\ImportContacts\Support\ContactCsvReader;
use App\Domains\Contact\ImportContacts\Support\ContactRowMapper;
use App\Domains\Contact\ImportContacts\Support\RowValidationException;
use App\Domains\Contact\ManageContact\Services\CreateContact;
use App\Domains\Contact\ManageContactInformation\Services\CreateContactInformation;
use App\Models\ImportJob;
use App\Models\ImportJobError;
use Illuminate\Bus\Batchable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Storage;
use Throwable;

/**
 * Processes one batch (window) of contact rows for an import.
 *
 * - Per-row errors (validation) are isolated: the bad row is skipped, recorded,
 *   and the rest of the batch continues.
 * - An unexpected failure (e.g. the source file vanished, DB outage) lets the
 *   exception bubble up so the Bus batch is marked failed; remaining batches are
 *   then cancelled and the import is marked failed by the orchestrator.
 */
class ProcessImportBatch implements ShouldQueue
{
    use Batchable;
    use Queueable;

    public int $tries = 3;

    public function __construct(
        public int $importJobId,
        public int $offset,
        public int $limit,
    ) {
    }

    public function handle(ContactRowMapper $mapper): void
    {
        // Stop if the user cancelled (batch cancelled) or the import is no
        // longer running.
        if ($this->batch()?->cancelled()) {
            return;
        }

        $job = ImportJob::find($this->importJobId);
        if ($job === null || $job->isTerminal()) {
            return;
        }

        $path = Storage::disk(config('import.disk'))->path($job->file_path);
        $reader = new ContactCsvReader($path);
        $rows = $reader->readWindow($this->offset, $this->limit);

        foreach ($rows as $row) {
            // Re-check cancellation between rows so a cancel during a long batch
            // stops promptly.
            if ($this->batch()?->cancelled()) {
                return;
            }

            try {
                $mapped = $mapper->map($row['data']);
                $this->createContact($job, $mapped);
                $this->markRowProcessed($job->id);
            } catch (RowValidationException|ValidationException $e) {
                $this->markRowFailed($job, $row['row_number'], $this->message($e), $row['data']);
            }
        }
    }

    /**
     * @param  array{first_name:?string,last_name:?string,email:?string,phone:?string}  $mapped
     */
    private function createContact(ImportJob $job, array $mapped): void
    {
        $contact = (new CreateContact)->execute([
            'account_id' => $job->account_id,
            'vault_id' => $job->vault_id,
            'author_id' => $job->user_id,
            'first_name' => $mapped['first_name'],
            'last_name' => $mapped['last_name'],
            'listed' => true,
        ]);

        // Best-effort: attach email / phone if the account has those contact
        // information types. Never fails the row.
        $this->attachInformation($job, $contact->id, 'email', $mapped['email']);
        $this->attachInformation($job, $contact->id, 'phone', $mapped['phone']);
    }

    private function attachInformation(ImportJob $job, string $contactId, string $type, ?string $value): void
    {
        if ($value === null || $value === '') {
            return;
        }

        try {
            $infoType = $job->account->contactInformationTypes()
                ->where('type', $type)
                ->first();

            if ($infoType === null) {
                return;
            }

            (new CreateContactInformation)->execute([
                'account_id' => $job->account_id,
                'vault_id' => $job->vault_id,
                'author_id' => $job->user_id,
                'contact_id' => $contactId,
                'contact_information_type_id' => $infoType->id,
                'data' => $value,
            ]);
        } catch (Throwable) {
            // Non-fatal: the contact itself was created.
        }
    }

    private function markRowProcessed(int $jobId): void
    {
        ImportJob::whereKey($jobId)->increment('processed_rows');
    }

    /**
     * @param  array<string,string>  $rowData
     */
    private function markRowFailed(ImportJob $job, int $rowNumber, string $message, array $rowData): void
    {
        DB::transaction(function () use ($job, $rowNumber, $message, $rowData) {
            ImportJobError::create([
                'import_job_id' => $job->id,
                'row_number' => $rowNumber,
                'error_message' => $message,
                'row_data' => $rowData,
                'created_at' => now(),
            ]);

            // Atomically bump failed_rows and refresh the capped inline preview.
            $locked = ImportJob::whereKey($job->id)->lockForUpdate()->first();
            if ($locked === null) {
                return;
            }

            $limit = (int) config('import.inline_errors_limit', 10);
            $inline = $locked->errors ?? [];
            $inline[] = ['row' => $rowNumber, 'message' => $message];
            if (count($inline) > $limit) {
                $inline = array_slice($inline, -$limit);
            }

            $locked->failed_rows = $locked->failed_rows + 1;
            $locked->errors = $inline;
            $locked->save();
        });
    }

    private function message(Throwable $e): string
    {
        if ($e instanceof ValidationException) {
            return implode(' ', $e->validator->errors()->all());
        }

        return $e->getMessage();
    }
}
