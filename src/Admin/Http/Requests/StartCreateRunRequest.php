<?php

declare(strict_types=1);

namespace TasteLab\Admin\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * @property-read bool|null $generate_images
 */
final class StartCreateRunRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'generate_images' => ['sometimes', 'boolean'],
        ];
    }
}
