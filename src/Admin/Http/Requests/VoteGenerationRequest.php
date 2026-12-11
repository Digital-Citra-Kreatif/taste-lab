<?php

declare(strict_types=1);

namespace TasteLab\Admin\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * @property-read string $verdict
 */
final class VoteGenerationRequest extends FormRequest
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
            'verdict' => ['required', 'in:like,dislike'],
        ];
    }
}
