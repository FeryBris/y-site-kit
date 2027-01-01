<?php

namespace YSiteKit\Passwords;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** Systém > Slabé heslá - one password to add to the list, in small letters (WeakPassword::normalize). */
class WeakPasswordRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $this->merge(['password' => WeakPassword::normalize((string) $this->input('password'))]);
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'password' => ['required', 'string', 'max:255', Rule::unique('weak_passwords', 'password')],
        ];
    }

    /** @return array<string, string> */
    public function attributes(): array
    {
        return ['password' => __('y-site-kit::passwords.attribute')];
    }
}
