<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Enums\AiProvider;
use App\Models\AiModel;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<AiModel> */
final class AiModelFactory extends Factory
{
    protected $model = AiModel::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'name' => 'Test Model',
            'provider' => AiProvider::Anthropic,
            'model_id' => 'claude-test-1',
            'api_key' => 'sk-test-'.fake()->uuid(),
            'is_active' => true,
            'is_default' => false,
        ];
    }
}
