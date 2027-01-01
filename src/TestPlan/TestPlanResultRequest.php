<?php

namespace YSiteKit\TestPlan;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Nastavenia > Testovací plán - one case's outcome and note. The messages
 * and the fields' names are the site's: validation-messages.php >
 * admin.test-plan, then its own wording in site.php > validation-messages.
 */
class TestPlanResultRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'status' => ['nullable', 'string', Rule::in(TestPlanResult::STATUSES)],
            'note' => ['nullable', 'string', 'max:5000'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return self::texts('messages');
    }

    /** @return array<string, string> */
    public function attributes(): array
    {
        return self::texts('attributes');
    }

    /** @return array<string, string> */
    private static function texts(string $part): array
    {
        $key = TestPlanController::RESOURCE.".{$part}";

        return [
            ...(array) data_get((array) __('validation-messages'), $key, []),
            ...(array) data_get((array) __('site.validation-messages'), $key, []),
        ];
    }
}
