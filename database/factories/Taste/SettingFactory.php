<?php

declare(strict_types=1);

namespace Database\Factories\Taste;

use App\Models\Taste\Setting;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Setting>
 */
class SettingFactory extends Factory
{
    protected $model = Setting::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'key' => 'taste.'.$this->faker->unique()->slug(2, '_'),
            'value' => ['enabled' => true],
        ];
    }
}
