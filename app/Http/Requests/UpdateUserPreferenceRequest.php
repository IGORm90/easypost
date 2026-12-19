<?php

namespace App\Http\Requests;

use App\Enums\PreferenceKey;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

/**
 * Validates PUT /api/me/preferences/{key}. The rules belong to the key
 * (`PreferenceKey::rules()`), so a new key never needs a change here.
 *
 * An unknown key is a 422 on `key`, not a 404: the route accepts any string,
 * and the answer should tell the client which part of its request was wrong.
 */
class UpdateUserPreferenceRequest extends FormRequest
{
    /** A value this large is not a preference. Every current key stays far below it. */
    private const MAX_BYTES = 4096;

    public function authorize(): bool
    {
        return true;
    }

    public function preferenceKey(): ?PreferenceKey
    {
        return PreferenceKey::tryFrom((string) $this->route('key'));
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $key = $this->preferenceKey();

        if ($key === null) {
            return [];
        }

        $rules = [];
        foreach ($key->rules() as $path => $rule) {
            $rules[$path === '' ? 'value' : "value.{$path}"] = $rule;
        }

        return $rules;
    }

    /**
     * @return list<\Closure(Validator): void>
     */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                if ($this->preferenceKey() === null) {
                    $validator->errors()->add('key', __('validation.in', ['attribute' => 'key']));

                    return;
                }

                if (strlen((string) json_encode($this->input('value'))) > self::MAX_BYTES) {
                    $validator->errors()->add('value', __('validation.max.string', ['attribute' => 'value', 'max' => self::MAX_BYTES]));
                }
            },
        ];
    }
}
