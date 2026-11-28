<?php

namespace App\Http\Requests;

use App\Http\Middleware\SetLocale;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Validates PUT /api/profile/locale — the language switcher's one-field save.
 *
 * It exists next to UpdateProfileRequest because that one requires every
 * profile field: a switcher in the page header has no business re-sending
 * the user's name, timezone and notification flag just to change language.
 * The allowed set is SetLocale::SUPPORTED, the same list the middleware and
 * the SPA's i18n module ship messages for.
 */
class UpdateLocaleRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'locale' => ['required', 'string', Rule::in(SetLocale::SUPPORTED)],
        ];
    }
}
