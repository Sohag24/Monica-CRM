<?php

namespace Tests\Feature\ImportContacts;

use App\Domains\Contact\ImportContacts\Jobs\ProcessImport;
use App\Domains\Contact\ImportContacts\Jobs\ProcessImportBatch;
use App\Models\Contact;
use App\Models\ImportJob;
use App\Models\ImportJobError;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class ImportContactsTest extends TestCase
{
    use InteractsWithImports;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        config(['import.disk' => 'local']);
    }

    private function upload(string $content, string $name = 'contacts.csv'): \Illuminate\Testing\TestResponse
    {
        $file = UploadedFile::fake()->createWithContent($name, $content);

        return $this->postJson('/api/import', ['file' => $file]);
    }

    /** Import initiation: fast accept, pending row, job dispatched. */
    public function test_upload_creates_pending_import_and_dispatches_job(): void
    {
        $this->signInWithVault();
        Bus::fake();

        $csv = "first_name,last_name,email\nJohn,Doe,john@example.com\nJane,Roe,jane@example.com\n";
        $response = $this->upload($csv);

        $response->assertStatus(201)
            ->assertJsonPath('data.status', ImportJob::STATUS_PENDING)
            ->assertJsonPath('data.total_rows', 2)
            ->assertJsonPath('data.processed_rows', 0)
            ->assertJsonPath('data.filename', 'contacts.csv');

        $this->assertDatabaseHas('import_jobs', [
            'user_id' => $this->user->id,
            'status' => ImportJob::STATUS_PENDING,
            'total_rows' => 2,
        ]);

        Bus::assertDispatched(ProcessImport::class);
    }

    /** End-to-end: sync queue runs the whole pipeline, contacts created. */
    public function test_full_pipeline_creates_contacts_and_completes(): void
    {
        $this->signInWithVault();

        $csv = "first_name,last_name,email\nJohn,Doe,john@example.com\nJane,Roe,jane@example.com\nSam,Fox,sam@example.com\n";
        $this->upload($csv)->assertStatus(201);

        $import = ImportJob::firstOrFail();
        $this->assertSame(ImportJob::STATUS_COMPLETED, $import->status);
        $this->assertSame(3, $import->processed_rows);
        $this->assertSame(0, $import->failed_rows);
        $this->assertNotNull($import->completed_at);

        $this->assertSame(3, Contact::where('vault_id', $this->vault->id)
            ->whereIn('first_name', ['John', 'Jane', 'Sam'])->count());
    }

    /** Per-row error isolation: bad rows skipped + recorded, good rows imported. */
    public function test_per_row_errors_are_isolated_and_recorded(): void
    {
        $this->signInWithVault();

        $csv = "name,email\n"
            ."John Doe,john@example.com\n"     // ok
            ."Bad Email,not-an-email\n"        // invalid email
            .",missing@name.com\n"             // missing name
            ."Jane Roe,jane@example.com\n";    // ok

        $this->upload($csv)->assertStatus(201);

        $import = ImportJob::firstOrFail();
        $this->assertSame(ImportJob::STATUS_COMPLETED, $import->status);
        $this->assertSame(2, $import->processed_rows);
        $this->assertSame(2, $import->failed_rows);

        $this->assertDatabaseCount('import_job_errors', 2);
        $this->assertSame(2, ImportJobError::where('import_job_id', $import->id)
            ->whereIn('error_message', ["Invalid email: 'not-an-email'", 'Missing required field: name'])
            ->count());

        // Inline capped errors present for the fast progress endpoint.
        $this->assertCount(2, $import->errors);
    }

    /** Every row failing => import marked failed (not completed). */
    public function test_all_rows_failing_marks_import_failed(): void
    {
        $this->signInWithVault();

        $csv = "name,email\n,a@b.com\n,c@d.com\n";
        $this->upload($csv)->assertStatus(201);

        $import = ImportJob::firstOrFail();
        $this->assertSame(ImportJob::STATUS_FAILED, $import->status);
        $this->assertSame(0, $import->processed_rows);
        $this->assertSame(2, $import->failed_rows);
    }

    /** Multiple batches: small batch size, all rows still processed once. */
    public function test_rows_are_processed_across_multiple_batches(): void
    {
        $this->signInWithVault();
        config(['import.batch_size' => 2]);

        $rows = collect(range(1, 7))
            ->map(fn ($i) => "First{$i},Last{$i},u{$i}@example.com")
            ->implode("\n");
        $csv = "first_name,last_name,email\n{$rows}\n";

        $this->upload($csv)->assertStatus(201);

        $import = ImportJob::firstOrFail();
        $this->assertSame(ImportJob::STATUS_COMPLETED, $import->status);
        $this->assertSame(7, $import->processed_rows);
        $this->assertSame(4, $import->total_batches); // ceil(7/2)
        $this->assertSame(7, Contact::where('vault_id', $this->vault->id)
            ->where('first_name', 'like', 'First%')->count());
    }

    /** Cancel endpoint flips status to cancelled. */
    public function test_cancel_endpoint_marks_import_cancelled(): void
    {
        $this->signInWithVault();
        $import = ImportJob::factory()->processing()->create([
            'account_id' => $this->account->id,
            'user_id' => $this->user->id,
            'vault_id' => $this->vault->id,
        ]);

        $this->postJson("/api/import/{$import->id}/cancel")
            ->assertOk()
            ->assertJsonPath('data.status', ImportJob::STATUS_CANCELLED);

        $this->assertSame(ImportJob::STATUS_CANCELLED, $import->refresh()->status);
        $this->assertNotNull($import->completed_at);
    }

    /** A cancelled/terminal import is skipped by any still-queued batch. */
    public function test_cancelled_import_is_skipped_by_batch(): void
    {
        $this->signInWithVault();
        Storage::disk('local')->put('imports/c.csv', "name,email\nJohn,john@example.com\n");

        $import = ImportJob::factory()->create([
            'account_id' => $this->account->id,
            'user_id' => $this->user->id,
            'vault_id' => $this->vault->id,
            'file_path' => 'imports/c.csv',
            'status' => ImportJob::STATUS_CANCELLED,
            'total_rows' => 1,
        ]);

        (new ProcessImportBatch($import->id, 0, 50))->handle(app(\App\Domains\Contact\ImportContacts\Support\ContactRowMapper::class));

        $this->assertSame(0, Contact::where('vault_id', $this->vault->id)
            ->where('first_name', 'John')->count());
        $this->assertSame(0, $import->refresh()->processed_rows);
    }

    /** Cannot cancel an already-completed import. */
    public function test_cannot_cancel_terminal_import(): void
    {
        $this->signInWithVault();
        $import = ImportJob::factory()->completed()->create([
            'account_id' => $this->account->id,
            'user_id' => $this->user->id,
            'vault_id' => $this->vault->id,
        ]);

        $this->postJson("/api/import/{$import->id}/cancel")->assertStatus(422);
    }

    /** Setup failure (missing file) => import failed, not stuck. */
    public function test_missing_file_marks_import_failed(): void
    {
        $this->signInWithVault();
        $import = ImportJob::factory()->create([
            'account_id' => $this->account->id,
            'user_id' => $this->user->id,
            'vault_id' => $this->vault->id,
            'file_path' => 'imports/does-not-exist.csv',
            'status' => ImportJob::STATUS_PENDING,
        ]);

        (new ProcessImport($import->id))->handle();

        $this->assertSame(ImportJob::STATUS_FAILED, $import->refresh()->status);
    }

    /** Error CSV reconstructs original columns + appends an error column. */
    public function test_errors_csv_contains_original_rows_plus_error(): void
    {
        $this->signInWithVault();

        $csv = "name,email,phone\n"
            ."John Doe,not-an-email,\n"   // invalid email
            .",,555\n";                    // missing name
        $this->upload($csv)->assertStatus(201);

        $import = ImportJob::firstOrFail();

        $response = $this->get("/api/import/{$import->id}/errors.csv");
        $response->assertOk();
        $response->assertHeader('content-type', 'text/csv; charset=UTF-8');

        $body = $response->streamedContent();
        $this->assertStringContainsString('name,email,phone,error', $body);
        $this->assertStringContainsString("Invalid email: 'not-an-email'", $body);
        $this->assertStringContainsString('Missing required field: name', $body);
    }

    /** Paginated per-row errors endpoint. */
    public function test_errors_endpoint_is_paginated(): void
    {
        $this->signInWithVault();
        $import = ImportJob::factory()->create([
            'account_id' => $this->account->id,
            'user_id' => $this->user->id,
            'vault_id' => $this->vault->id,
        ]);
        ImportJobError::factory()->count(3)->create(['import_job_id' => $import->id]);

        $this->getJson("/api/import/{$import->id}/errors?per_page=2")
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonStructure(['data' => [['row', 'message']], 'meta' => ['total']]);
    }

    /** Progress endpoint returns computed progress from counters only. */
    public function test_show_returns_progress(): void
    {
        $this->signInWithVault();
        $import = ImportJob::factory()->processing()->create([
            'account_id' => $this->account->id,
            'user_id' => $this->user->id,
            'vault_id' => $this->vault->id,
            'total_rows' => 100,
            'processed_rows' => 64,
            'failed_rows' => 0,
        ]);

        $this->getJson("/api/import/{$import->id}")
            ->assertOk()
            ->assertJsonPath('data.progress_pct', 64)
            ->assertJsonPath('data.status', ImportJob::STATUS_PROCESSING);
    }

    /** show() is cached and self-invalidates when updated_at changes. */
    public function test_show_is_cached_and_invalidates_on_update(): void
    {
        $this->signInWithVault();
        $import = ImportJob::factory()->processing()->create([
            'account_id' => $this->account->id,
            'user_id' => $this->user->id,
            'vault_id' => $this->vault->id,
            'total_rows' => 100,
            'processed_rows' => 10,
        ]);

        $this->getJson("/api/import/{$import->id}")->assertJsonPath('data.progress_pct', 10);

        // Change counters WITHOUT touching updated_at: cached value is served.
        DB::table('import_jobs')->where('id', $import->id)->update(['processed_rows' => 50]);
        $this->getJson("/api/import/{$import->id}")->assertJsonPath('data.progress_pct', 10);

        // Touch updated_at: cache key changes, fresh value is served.
        DB::table('import_jobs')->where('id', $import->id)
            ->update(['processed_rows' => 50, 'updated_at' => now()->addSeconds(5)]);
        $this->getJson("/api/import/{$import->id}")->assertJsonPath('data.progress_pct', 50);
    }

    /** List endpoint returns only the user's imports, paginated. */
    public function test_index_lists_user_imports_paginated(): void
    {
        $this->signInWithVault();
        ImportJob::factory()->count(3)->create([
            'account_id' => $this->account->id,
            'user_id' => $this->user->id,
            'vault_id' => $this->vault->id,
        ]);

        $this->getJson('/api/import?per_page=2')
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonStructure(['data' => [['id', 'status', 'progress_pct']], 'meta' => ['total', 'current_page']]);
    }

    /** Duplicate content upload is detected (idempotency). */
    public function test_duplicate_upload_is_detected(): void
    {
        $this->signInWithVault();
        Bus::fake();

        $csv = "first_name,email\nJohn,john@example.com\n";
        $this->upload($csv)->assertStatus(201);
        $this->upload($csv)->assertStatus(409);

        $this->assertSame(1, ImportJob::count());
    }

    /** Imports are scoped: another account cannot read them. */
    public function test_imports_are_account_scoped(): void
    {
        $this->signInWithVault();
        $import = ImportJob::factory()->create([
            'account_id' => $this->account->id,
            'user_id' => $this->user->id,
            'vault_id' => $this->vault->id,
        ]);

        // Re-authenticate as a brand new, unrelated user.
        $this->signInWithVault();

        $this->getJson("/api/import/{$import->id}")->assertNotFound();
    }
}
