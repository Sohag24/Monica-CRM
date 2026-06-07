<?php

namespace Database\Factories;

use App\Models\ImportJob;
use App\Models\ImportJobError;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ImportJobError>
 */
class ImportJobErrorFactory extends Factory
{
    protected $model = ImportJobError::class;

    public function definition(): array
    {
        return [
            'import_job_id' => ImportJob::factory(),
            'row_number' => $this->faker->numberBetween(1, 500),
            'error_message' => 'Invalid email: '."'".$this->faker->word()."'",
            'row_data' => ['name' => $this->faker->name(), 'email' => 'bad'],
            'created_at' => now(),
        ];
    }
}
