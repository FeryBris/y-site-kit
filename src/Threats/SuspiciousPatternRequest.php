<?php

namespace YSiteKit\Threats;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** Systém > Hrozby - one address fragment that marks a visit as an attack probe. */
class SuspiciousPatternRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $this->merge(['pattern' => trim((string) $this->input('pattern'))]);
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            // Short fragments ("a", "/") would mark nearly every visit.
            'pattern' => [
                'required', 'string', 'min:3', 'max:255',
                Rule::unique('suspicious_patterns', 'pattern')->ignore($this->route('suspiciousPattern')),
            ],
            'note' => ['nullable', 'string', 'max:255'],
            'is_active' => ['boolean'],
        ];
    }

    /** @return array<string, string> */
    public function attributes(): array
    {
        return (array) __('y-site-kit::threats.attributes');
    }
}
