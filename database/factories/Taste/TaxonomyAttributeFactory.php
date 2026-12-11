<?php

declare(strict_types=1);

namespace Database\Factories\Taste;

use App\Enums\Taste\AttributeKind;
use App\Models\Taste\TaxonomyAttribute;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<TaxonomyAttribute>
 */
class TaxonomyAttributeFactory extends Factory
{
    protected $model = TaxonomyAttribute::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $key = 'attr_'.$this->faker->unique()->slug(2, '_');

        return [
            'key' => $key,
            'version' => 1,
            'group' => 'Layout',
            'kind' => AttributeKind::Score,
            'label' => ucfirst(str_replace('_', ' ', $key)),
            'options' => null,
            'scale' => [
                'min' => 1,
                'max' => 5,
                'min_label' => 'Low',
                'max_label' => 'High',
            ],
            'jev_instructions' => 'Score the visible layout trait from 1 to 5.',
            'jev_criteria' => [
                '1' => 'Minimal presence',
                '2' => 'Slight presence',
                '3' => 'Balanced presence',
                '4' => 'Strong presence',
                '5' => 'Dominant presence',
            ],
            'in_preference_model' => true,
            'core' => false,
            'sort' => 999,
        ];
    }

    /**
     * @param  array<string, string>  $options
     */
    public function choice(array $options = ['a' => 'Option A', 'b' => 'Option B']): static
    {
        $criteria = [];
        foreach ($options as $key => $label) {
            $criteria[$key] = "Visual evidence matching {$label}.";
        }

        return $this->state(fn (): array => [
            'kind' => AttributeKind::Choice,
            'options' => $options,
            'scale' => null,
            'jev_criteria' => $criteria,
        ]);
    }
}
