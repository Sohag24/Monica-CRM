<?php

namespace Database\Factories;

use App\Models\Account;
use App\Models\ImportJob;
use App\Models\User;
use App\Models\Vault;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ImportJob>
 */
class ImportJobFactory extends Factory
{
    protected $model = ImportJob::class;

    public function definition(): array
    {
        return [
            'account_id' => Account::factory(),
            'user_id' => User::factory(),
            'vault_id' => Vault::factory(),
            'filename' => 'contacts.csv',
            'file_path' => 'imports/contacts.csv',
            'file_hash' => hash('sha256', $this->faker->uuid()),
            'total_rows' => 0,
            'processed_rows' => 0,
            'failed_rows' => 0,
            'status' => ImportJob::STATUS_PENDING,
            'errors' => [],
            'total_batches' => 0,
        ];
    }

    public function processing(): static
    {
        return $this->state(fn () => [
            'status' => ImportJob::STATUS_PROCESSING,
            'started_at' => now(),
        ]);
    }

    public function completed(): static
    {
        return $this->state(fn () => [
            'status' => ImportJob::STATUS_COMPLETED,
            'started_at' => now()->subMinute(),
            'completed_at' => now(),
        ]);
    }
}
