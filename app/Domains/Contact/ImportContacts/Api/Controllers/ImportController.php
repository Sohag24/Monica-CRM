<?php

namespace App\Domains\Contact\ImportContacts\Api\Controllers;

use App\Domains\Contact\ImportContacts\Api\Requests\UploadImportRequest;
use App\Domains\Contact\ImportContacts\Api\Resources\ImportJobErrorResource;
use App\Domains\Contact\ImportContacts\Api\Resources\ImportJobResource;
use App\Domains\Contact\ImportContacts\Jobs\ProcessImport;
use App\Domains\Contact\ImportContacts\Support\ContactCsvReader;
use App\Http\Controllers\Controller;
use App\Models\ImportJob;
use App\Models\Vault;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ImportController extends Controller
{
    public function __construct()
    {
        // Feature flag: when disabled the whole import surface 404s.
        $this->middleware(function (Request $request, \Closure $next) {
            abort_unless((bool) config('import.enabled'), 404);

            return $next($request);
        });
    }

    /**
     * GET /api/import — list recent imports for the user (paginated).
     */
    public function index(Request $request): JsonResponse
    {
        $perPage = min(100, max(1, (int) $request->integer('per_page', 10)));

        $imports = ImportJob::where('account_id', $request->user()->account_id)
            ->where('user_id', $request->user()->id)
            ->orderByDesc('id')
            ->paginate($perPage);

        return ImportJobResource::collection($imports)->response();
    }

    /**
     * POST /api/import — accept the file, validate it, create a pending
     * import_jobs row and dispatch the background orchestrator. Target: <500ms.
     */
    public function store(UploadImportRequest $request): JsonResponse
    {
        $user = $request->user();
        $vault = $this->resolveVault($request, $user);

        $uploaded = $request->file('file');
        $disk = config('import.disk');
        $path = $uploaded->store('imports', $disk);
        $fullPath = Storage::disk($disk)->path($path);

        $hash = hash_file('sha256', $fullPath);

        if (($duplicate = $this->findDuplicate($user->account_id, $hash)) !== null) {
            // Idempotency: same content already importing/recently imported.
            Storage::disk($disk)->delete($path);

            return (new ImportJobResource($duplicate))
                ->additional(['message' => 'Duplicate upload: an import of an identical file already exists.'])
                ->response()
                ->setStatusCode(409);
        }

        // Fast streaming row count so the POST response can report total_rows
        // immediately (see ADR: counting vs deferring).
        $totalRows = (new ContactCsvReader($fullPath))->countDataRows();

        $import = ImportJob::create([
            'account_id' => $user->account_id,
            'user_id' => $user->id,
            'vault_id' => $vault->id,
            'filename' => $uploaded->getClientOriginalName(),
            'file_path' => $path,
            'file_hash' => $hash,
            'total_rows' => $totalRows,
            'processed_rows' => 0,
            'failed_rows' => 0,
            'status' => ImportJob::STATUS_PENDING,
        ]);

        ProcessImport::dispatch($import->id)->onQueue(config('import.queue'));

        return (new ImportJobResource($import))->response()->setStatusCode(201);
    }

    /**
     * GET /api/import/{id} — detailed progress. Fast (<50ms): reads only the
     * import_jobs row (cached, keyed by updated_at so it self-invalidates).
     */
    public function show(Request $request, ImportJob $import): JsonResponse
    {
        $this->authorizeImport($request, $import);

        $key = "import.show.{$import->id}.".$import->updated_at?->getTimestamp();

        $data = Cache::remember($key, now()->addSeconds(10), fn () => (new ImportJobResource($import))->resolve($request));

        return response()->json(['data' => $data]);
    }

    /**
     * POST /api/import/{id}/cancel — stop a running import. Pending batches are
     * cancelled via the Bus batch; the running batch checks cancellation and
     * stops gracefully.
     */
    public function cancel(Request $request, ImportJob $import): JsonResponse
    {
        $this->authorizeImport($request, $import);

        if ($import->isTerminal()) {
            return response()->json([
                'message' => "Import is already {$import->status} and cannot be cancelled.",
            ], 422);
        }

        if ($import->batch_id !== null && ($batch = Bus::findBatch($import->batch_id)) !== null) {
            $batch->cancel();
        }

        $import->forceFill([
            'status' => ImportJob::STATUS_CANCELLED,
            'completed_at' => now(),
        ])->save();

        return (new ImportJobResource($import->refresh()))->response();
    }

    /**
     * GET /api/import/{id}/errors — paginated per-row errors.
     */
    public function errors(Request $request, ImportJob $import): JsonResponse
    {
        $this->authorizeImport($request, $import);

        $perPage = min(100, max(1, (int) $request->integer('per_page', 25)));

        $errors = $import->importErrors()
            ->orderBy('row_number')
            ->paginate($perPage);

        return ImportJobErrorResource::collection($errors)->response();
    }

    /**
     * GET /api/import/{id}/errors.csv — downloadable CSV of failed rows with the
     * original row data plus an `error` column.
     */
    public function errorsCsv(Request $request, ImportJob $import): StreamedResponse
    {
        $this->authorizeImport($request, $import);

        // Reconstruct the header from the original file so the CSV columns match
        // the upload exactly, then append the `error` column.
        $header = [];
        try {
            $fullPath = Storage::disk(config('import.disk'))->path($import->file_path);
            $header = (new ContactCsvReader($fullPath))->header();
        } catch (\Throwable) {
            // File gone (e.g. cleaned up): fall back to the keys stored on the
            // first error row.
            $first = $import->importErrors()->orderBy('row_number')->first();
            $header = $first !== null ? array_keys($first->row_data ?? []) : [];
        }
        $columns = array_merge($header, ['error']);

        $filename = 'import-'.$import->id.'-errors.csv';

        return response()->streamDownload(function () use ($import, $header, $columns) {
            $out = fopen('php://output', 'w');
            fputcsv($out, $columns);

            // Chunk to keep memory flat for large error sets.
            $import->importErrors()->orderBy('row_number')->chunk(500, function ($chunk) use ($out, $header) {
                foreach ($chunk as $error) {
                    $rowData = $error->row_data ?? [];
                    $line = [];
                    foreach ($header as $column) {
                        $line[] = $rowData[$column] ?? '';
                    }
                    $line[] = $error->error_message;
                    fputcsv($out, $line);
                }
            });

            fclose($out);
        }, $filename, ['Content-Type' => 'text/csv']);
    }

    /**
     * Scope route-model-bound imports to the authenticated user's account.
     */
    private function authorizeImport(Request $request, ImportJob $import): void
    {
        abort_unless($import->account_id === $request->user()->account_id, 404);
    }

    private function findDuplicate(string $accountId, string $hash): ?ImportJob
    {
        $window = (int) config('import.duplicate_window_minutes', 60);
        if ($window <= 0) {
            return null;
        }

        return ImportJob::where('account_id', $accountId)
            ->where('file_hash', $hash)
            ->where('created_at', '>=', now()->subMinutes($window))
            ->orderByDesc('id')
            ->first();
    }

    private function resolveVault(Request $request, $user): Vault
    {
        $query = $user->vaults()->wherePivot('permission', '<=', Vault::PERMISSION_EDIT);

        if ($request->filled('vault_id')) {
            $vault = $query->where('vaults.id', $request->input('vault_id'))->first();
            abort_if($vault === null, 422, 'Vault not found or you are not an editor of it.');

            return $vault;
        }

        $vault = $query->orderBy('vaults.id')->first();
        abort_if($vault === null, 422, 'You have no vault to import contacts into.');

        return $vault;
    }
}
