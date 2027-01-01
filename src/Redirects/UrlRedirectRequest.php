<?php

namespace YSiteKit\Redirects;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Lang;
use Illuminate\Validation\Rule;

/**
 * Systém > Presmerovania - one old address and where it leads. The messages
 * and the fields' names are the site's (admin.php > redirects.messages,
 * redirects.attributes).
 */
class UrlRedirectRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $from = trim((string) $this->input('from_path'));
        // A whole old address pasted in: only its path counts.
        if (preg_match('#^https?://#i', $from)) {
            $from = (string) parse_url($from, PHP_URL_PATH);
        }
        $wildcard = str_ends_with($from, '*');

        $this->merge([
            'from_path' => $from === '' ? '' : UrlRedirect::normalize(rtrim($from, '*')).($wildcard ? '/*' : ''),
            'to_url' => trim((string) $this->input('to_url')),
        ]);
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'from_path' => [
                'required', 'string', 'max:255', 'not_in:/,/*',
                Rule::unique('url_redirects', 'from_path')->ignore($this->route('urlRedirect')),
            ],
            // A path on this site ("/o-nas#tim-pti") or a whole address elsewhere.
            'to_url' => ['required', 'string', 'max:500', 'regex:#^(/|https?://)#i', 'different:from_path'],
            'note' => ['nullable', 'string', 'max:255'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return self::texts('admin.redirects.messages');
    }

    /** @return array<string, string> */
    public function attributes(): array
    {
        return self::texts('admin.redirects.attributes');
    }

    /** @return array<string, string> */
    private static function texts(string $key): array
    {
        return Lang::has($key) ? (array) __($key) : [];
    }
}
