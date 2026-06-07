<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property int $import_job_id
 * @property int $row_number
 * @property string $error_message
 * @property array|null $row_data
 */
class ImportJobError extends Model
{
    use HasFactory;

    public const UPDATED_AT = null;

    protected $table = 'import_job_errors';

    protected $guarded = [];

    protected $casts = [
        'row_number' => 'integer',
        'row_data' => 'array',
        'created_at' => 'datetime',
    ];

    public function importJob(): BelongsTo
    {
        return $this->belongsTo(ImportJob::class);
    }
}
