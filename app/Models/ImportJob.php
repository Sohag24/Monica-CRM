<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property int $id
 * @property string $account_id
 * @property string $user_id
 * @property string $vault_id
 * @property string $filename
 * @property string $file_path
 * @property string|null $file_hash
 * @property int $total_rows
 * @property int $processed_rows
 * @property int $failed_rows
 * @property string $status
 * @property array|null $errors
 * @property string|null $batch_id
 * @property int $total_batches
 * @property \Illuminate\Support\Carbon|null $started_at
 * @property \Illuminate\Support\Carbon|null $completed_at
 */
class ImportJob extends Model
{
    use HasFactory;

    public const STATUS_PENDING = 'pending';

    public const STATUS_PROCESSING = 'processing';

    public const STATUS_COMPLETED = 'completed';

    public const STATUS_FAILED = 'failed';

    public const STATUS_CANCELLED = 'cancelled';

    /** Statuses for which no further work will happen. */
    public const TERMINAL_STATUSES = [
        self::STATUS_COMPLETED,
        self::STATUS_FAILED,
        self::STATUS_CANCELLED,
    ];

    protected $table = 'import_jobs';

    protected $guarded = [];

    protected $casts = [
        'total_rows' => 'integer',
        'processed_rows' => 'integer',
        'failed_rows' => 'integer',
        'total_batches' => 'integer',
        'errors' => 'array',
        'started_at' => 'datetime',
        'completed_at' => 'datetime',
    ];

    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function vault(): BelongsTo
    {
        return $this->belongsTo(Vault::class);
    }

    public function importErrors(): HasMany
    {
        return $this->hasMany(ImportJobError::class);
    }

    public function isTerminal(): bool
    {
        return in_array($this->status, self::TERMINAL_STATUSES, true);
    }

    public function isCancelled(): bool
    {
        return $this->status === self::STATUS_CANCELLED;
    }

    /**
     * Progress percentage based only on the counters held on this row — never
     * queries the contacts table, keeping the progress endpoint fast.
     */
    public function progressPct(): int
    {
        if ($this->total_rows <= 0) {
            return $this->isTerminal() ? 100 : 0;
        }

        $done = min($this->processed_rows + $this->failed_rows, $this->total_rows);

        return (int) floor(($done / $this->total_rows) * 100);
    }

    /**
     * Rough estimate of remaining seconds based on the processing rate so far.
     * Null when not processing or no measurable progress yet.
     */
    public function estimatedRemainingSeconds(): ?int
    {
        if ($this->status !== self::STATUS_PROCESSING || $this->started_at === null) {
            return null;
        }

        $done = $this->processed_rows + $this->failed_rows;
        if ($done <= 0) {
            return null;
        }

        $elapsed = max(1, now()->getTimestamp() - $this->started_at->getTimestamp());
        $ratePerSecond = $done / $elapsed;
        if ($ratePerSecond <= 0) {
            return null;
        }

        $remaining = max(0, $this->total_rows - $done);

        return (int) ceil($remaining / $ratePerSecond);
    }
}
