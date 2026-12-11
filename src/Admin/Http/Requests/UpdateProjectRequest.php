<?php

declare(strict_types=1);

namespace TasteLab\Admin\Http\Requests;

use App\Models\Taste\Project;
use App\Support\Taste\IndustryOptions;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class UpdateProjectRequest extends FormRequest
{
    public function authorize(): bool
    {
        $project = $this->route('project');

        return $project instanceof Project && ($this->user()?->can('update', $project) ?? false);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:255'],
            'client_name' => ['nullable', 'string', 'max:255'],
            'brief' => ['nullable', 'string', 'max:65535'],
            'industry' => ['nullable', 'string', Rule::in(array_keys(IndustryOptions::all()))],
        ];
    }

    protected function prepareForValidation(): void
    {
        $this->merge([
            'client_name' => $this->filled('client_name') ? $this->string('client_name')->trim()->value() : null,
            'industry' => $this->filled('industry') ? $this->string('industry')->trim()->value() : null,
        ]);
    }
}
