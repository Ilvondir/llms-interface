<?php

namespace App\Http\Requests\Chat;

use App\Rules\Chat\MessageContentRule;
use App\Support\Chat\ChatContentLimits;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class StorePromptRequest extends FormRequest
{
    public const MAX_TEXT_CHARS = ChatContentLimits::MAX_TEXT_CHARS;

    public const MAX_CONTENT_CHARS = ChatContentLimits::MAX_CONTENT_CHARS;

    public const MAX_ERROR_CHARS = 10_000;

    public const MAX_JSON_BYTES = ChatContentLimits::MAX_JSON_BYTES;

    public function authorize(): bool
    {
        return $this->user()?->can('update', $this->route('conversation')) ?? false;
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'role' => ['required', 'string', Rule::in(['user', 'assistant', 'tool'])],
            'content' => [
                Rule::requiredIf(fn () => ! in_array($this->input('role'), ['assistant', 'tool'], true)),
                'nullable',
                new MessageContentRule,
            ],
            'tool_calls' => ['sometimes', 'nullable', 'array'],
            'tool_call_id' => [
                Rule::requiredIf(fn () => $this->input('role') === 'tool'),
                'nullable',
                'string',
                'max:255',
            ],
            'reasoning' => ['nullable', 'string', 'max:'.self::MAX_TEXT_CHARS],
            'stats' => ['nullable', 'array'],
            'error' => ['nullable', 'string', 'max:'.self::MAX_ERROR_CHARS],
            'model' => ['nullable', 'string', 'max:255'],
            'params' => ['nullable', 'array'],
            'params.temperature' => ['nullable', 'numeric', 'min:0', 'max:2'],
            'params.max_tokens' => ['nullable', 'integer', 'min:1'],
            'params.top_p' => ['nullable', 'numeric', 'min:0', 'max:1'],
            'sent_at' => ['nullable', 'integer', 'min:0'],
            'received_at' => ['nullable', 'integer', 'min:0'],
            'request_payload' => ['nullable', 'array'],
        ];
    }

    /**
     * @return array<int, callable(Validator): void>
     */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                $this->rejectOversizedJson($validator, 'stats');
                $this->rejectOversizedJson($validator, 'request_payload');
                $this->rejectRawImageBytes($validator, 'request_payload');
            },
        ];
    }

    private function rejectOversizedJson(Validator $validator, string $field): void
    {
        if (! $this->exists($field) || $this->input($field) === null) {
            return;
        }

        $encoded = json_encode($this->input($field));

        if ($encoded !== false && strlen($encoded) > self::MAX_JSON_BYTES) {
            $validator->errors()->add($field, "The {$field} field must not exceed ".self::MAX_JSON_BYTES.' bytes when encoded as JSON.');
        }
    }

    /**
     * The client strips image bytes before storing the request mirror; the size limit alone
     * no longer catches a raw data URL, so reject it explicitly.
     */
    private function rejectRawImageBytes(Validator $validator, string $field): void
    {
        if (! $this->exists($field) || $this->input($field) === null) {
            return;
        }

        $encoded = json_encode($this->input($field), JSON_UNESCAPED_SLASHES);

        if ($encoded !== false && preg_match('#data:image/[a-z+.-]+;base64,#i', $encoded) === 1) {
            $validator->errors()->add($field, "The {$field} field must not contain raw image data.");
        }
    }
}
