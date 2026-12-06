<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Validates PUT /api/profile/timezone — the sidebar clock's one-field save.
 *
 * It exists next to UpdateProfileRequest for the same reason
 * UpdateLocaleRequest does: that one requires every profile field, and a
 * clock in the navigation has no business re-sending the user's name,
 * language and notification flag just to change the zone. The zone is
 * checked against the real IANA identifier list, not "any string".
 */
class UpdateTimezoneRequest extends FormRequest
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
            'timezone' => ['required', 'string', 'timezone:all'],
        ];
    }
}
