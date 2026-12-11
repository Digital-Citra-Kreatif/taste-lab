<?php

declare(strict_types=1);

namespace TasteLab\Admin\Http\Requests;

use App\Enums\Taste\ProfileStatus;
use App\Enums\Taste\SessionStartMode;
use App\Models\Taste\Project;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class ResetSessionRequest extends FormRequest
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
            'reason' => ['nullable', 'string', 'max:255'],
            'start_mode' => ['nullable', 'string', Rule::enum(SessionStartMode::class)],
            'start_from_profile_id' => [
                'nullable',
                'string',
                Rule::requiredIf(fn (): bool => $this->input('start_mode') === SessionStartMode::FromProject->value),
                Rule::exists('taste_profiles', 'id')->where('status', ProfileStatus::Confirmed->value),
            ],
        ];
    }

    protected function prepareForValidation(): void
    {
        $this->merge([
            'reason' => $this->filled('reason') ? $this->string('reason')->trim()->value() : null,
            'start_mode' => $this->filled('start_mode') ? $this->input('start_mode') : SessionStartMode::Blank->value,
            'start_from_profile_id' => $this->filled('start_from_profile_id') ? $this->string('start_from_profile_id')->trim()->value() : null,
        ]);
    }
}
