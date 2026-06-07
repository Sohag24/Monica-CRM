<?php

namespace App\Domains\Contact\ImportContacts\Support;

use RuntimeException;

/**
 * Thrown for a single bad row. Caught per-row by the batch job so one bad
 * record never aborts the rest of the batch (error isolation).
 */
class RowValidationException extends RuntimeException
{
}
