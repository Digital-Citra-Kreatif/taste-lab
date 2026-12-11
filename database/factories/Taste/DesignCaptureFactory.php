<?php

declare(strict_types=1);

namespace Database\Factories\Taste;

use App\Models\Taste\Design;
use App\Models\Taste\DesignCapture;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<DesignCapture>
 */
class DesignCaptureFactory extends Factory
{
    protected $model = DesignCapture::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $slug = Str::lower((string) Str::ulid());

        return [
            'design_id' => Design::factory(),
            'captured_at' => now()->subDays($this->faker->numberBetween(0, 30)),
            'fold_path' => "captures/{$slug}/fold.webp",
            'full_path' => "captures/{$slug}/full.webp",
            'mobile_path' => "captures/{$slug}/mobile.webp",
            'thumb_path' => "captures/{$slug}/thumb.webp",
            'blurhash' => 'L6PZfSi_.AyE_3t7t7R**0o#DgR4',
            'html_path' => "captures/{$slug}/raw.html.gz",
            'branding' => [
                'colorScheme' => $this->faker->randomElement(['light', 'dark']),
                'colors' => [
                    'background' => '#F7F4EF',
                    'primary' => '#18181B',
                    'accent' => '#B45309',
                ],
                'fonts' => [
                    ['family' => 'Instrument Serif', 'role' => 'heading'],
                    ['family' => 'Inter', 'role' => 'body'],
                ],
            ],
            'measured' => [
                'm_palette_size' => $this->faker->numberBetween(2, 5),
                'm_lightness' => $this->faker->randomFloat(2, 0.12, 0.92),
                'm_saturation' => $this->faker->randomFloat(2, 0.04, 0.68),
                'm_contrast_ratio' => $this->faker->randomFloat(2, 3.5, 16.2),
                'm_font_count' => $this->faker->numberBetween(1, 4),
                'm_serif_share' => $this->faker->randomElement([0.0, 0.5, 1.0]),
                'm_type_ratio' => $this->faker->randomFloat(2, 2.0, 6.4),
                'm_page_length' => $this->faker->numberBetween(2800, 8400),
                'm_section_count' => $this->faker->numberBetween(4, 11),
                'm_image_share' => $this->faker->randomFloat(2, 0.15, 0.78),
                'm_motion_libs' => $this->faker->randomElement([0, 1, 9]),
            ],
            'firecrawl_meta' => [
                'statusCode' => 200,
                'waitFor' => 2500,
                'viewport' => ['width' => 1440, 'height' => 900],
            ],
            'full_truncated' => false,
        ];
    }
}
