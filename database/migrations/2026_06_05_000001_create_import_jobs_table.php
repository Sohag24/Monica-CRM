<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('import_jobs', function (Blueprint $table) {
            // Integer PK (matches the public API sample `"id": 1`). The rows
            // are account-scoped, never globally addressed, so a uuid is not
            // required here.
            $table->id();

            // account_id => scoping / sharding key. Indexed because every
            // list query filters by account.
            $table->uuid('account_id');
            // user_id => who initiated the import.
            $table->uuid('user_id');
            // vault_id => ADDITIONAL: Monica contacts always belong to a vault,
            // so the import target vault must be persisted for the batch jobs.
            $table->uuid('vault_id');

            $table->string('filename');
            // file_path => ADDITIONAL: location of the stored upload on the
            // configured disk. Batch jobs re-read the file by row offset, and
            // the error CSV needs the original rows, so we must keep the file.
            $table->string('file_path');
            // file_hash => ADDITIONAL: sha256 of file content, used for
            // duplicate-upload detection (idempotency).
            $table->string('file_hash', 64)->nullable();

            $table->unsignedInteger('total_rows')->default(0);
            $table->unsignedInteger('processed_rows')->default(0);
            $table->unsignedInteger('failed_rows')->default(0);

            // pending | processing | completed | failed | cancelled
            // ADDITIONAL status `cancelled`: required by the cancel endpoint to
            // distinguish a user abort from a real failure.
            $table->string('status', 20)->default('pending');

            // errors => capped, inline JSON preview of the most recent per-row
            // errors so the fast progress endpoint never touches the errors
            // table. Full list lives in import_job_errors.
            $table->json('errors')->nullable();

            // batch_id => ADDITIONAL: Laravel Bus batch id. Lets cancel() stop
            // pending batches and powers stuck-batch recovery.
            $table->uuid('batch_id')->nullable();
            // total_batches => ADDITIONAL: number of dispatched batch jobs,
            // useful for recovery/observability.
            $table->unsignedInteger('total_batches')->default(0);

            $table->timestamp('started_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();

            $table->index(['account_id', 'created_at']);
            $table->index(['status', 'started_at']);
            // Supports duplicate detection lookups.
            $table->index(['account_id', 'file_hash']);
        });

        Schema::create('import_job_errors', function (Blueprint $table) {
            // Separate table (vs only the JSON column) so the per-row error list
            // can be paginated and the error CSV streamed without bloating the
            // import_jobs row or slowing the progress endpoint.
            $table->id();
            $table->foreignId('import_job_id')
                ->constrained('import_jobs')
                ->cascadeOnDelete();
            $table->unsignedInteger('row_number');
            $table->string('error_message');
            // row_data => the original parsed CSV row (header => value), used to
            // reconstruct the downloadable error CSV exactly as uploaded.
            $table->json('row_data')->nullable();
            $table->timestamp('created_at')->nullable();

            $table->index(['import_job_id', 'row_number']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('import_job_errors');
        Schema::dropIfExists('import_jobs');
    }
};
