<?php

declare(strict_types=1);

namespace TasteLab\Admin\Http\Requests;

use App\Models\Taste\Project;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class UpdateMoodboardRequest extends FormRequest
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
            'design_id' => ['required', 'string', 'exists:taste_designs,id'],
            'action' => ['required', 'string', Rule::in(['pin', 'unpin', 'exclude', 'restore'])],
        ];
    }
}
