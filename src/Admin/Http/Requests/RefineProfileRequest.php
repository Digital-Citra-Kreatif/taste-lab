<?php

declare(strict_types=1);

namespace TasteLab\Admin\Http\Requests;

use App\Models\Taste\Project;
use Illuminate\Foundation\Http\FormRequest;

final class RefineProfileRequest extends FormRequest
{
    public function authorize(): bool
    {
        $project = $this->route('project');

        return $project instanceof Project && ($this->user()?->can('manageEvaluation', $project) ?? false);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'focus' => ['nullable', 'array'],
            'focus.*' => ['string', 'max:128'],
        ];
    }
}
