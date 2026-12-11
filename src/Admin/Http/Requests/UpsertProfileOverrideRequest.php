<?php

declare(strict_types=1);

namespace TasteLab\Admin\Http\Requests;

use App\Models\Taste\Project;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class UpsertProfileOverrideRequest extends FormRequest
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
            'feature' => ['required', 'string', 'max:128'],
            'direction' => ['required', 'string', Rule::in(['like', 'neutral', 'dislike'])],
            'strength' => ['nullable', 'numeric', 'min:0', 'max:5'],
        ];
    }
}
