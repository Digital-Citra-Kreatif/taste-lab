<?php

declare(strict_types=1);

namespace TasteLab\Admin\Http\Requests;

use App\Enums\Taste\SwipeVerdict;
use App\Enums\Taste\SwipeWhyChip;
use App\Models\Taste\EvaluationSession;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

final class StoreSwipeRequest extends FormRequest
{
    public function authorize(): bool
    {
        $session = $this->route('session');
        if (! $session instanceof EvaluationSession) {
            return false;
        }

        return Gate::allows('manageEvaluation', $session->project);
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'design_id' => ['required', 'string', 'exists:taste_designs,id'],
            'verdict' => ['required', 'string', Rule::enum(SwipeVerdict::class)],
            'chips' => ['nullable', 'array', 'max:11'],
            'chips.*' => ['required', 'string', 'distinct', Rule::enum(SwipeWhyChip::class)],
            'comment' => ['nullable', 'string', 'max:2000'],
            'dwell_ms' => ['nullable', 'integer', 'min:0', 'max:3600000'],
            'expanded' => ['nullable', 'boolean'],
            'viewed_mobile' => ['nullable', 'boolean'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            $session = $this->route('session');
            if (! $session instanceof EvaluationSession) {
                return;
            }

            $headerKey = $this->header('Idempotency-Key');
            if ($headerKey === null || $headerKey === '') {
                return;
            }

            $designId = $this->input('design_id');
            if (! is_string($designId) || $designId === '') {
                return;
            }

            $expected = "{$session->id}:{$designId}";
            if ($headerKey !== $expected) {
                $validator->errors()->add('idempotency_key', 'Idempotency-Key header must match session_id:design_id.');
            }
        });
    }
}
