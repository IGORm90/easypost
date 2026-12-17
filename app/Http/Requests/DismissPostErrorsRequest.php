<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Validates POST /api/posts/errors/dismiss — the "×" on the calendar's
 * failed-publication banner. It carries the ids of the groups the banner was
 * showing, not "everything up to now": a post that fails between the banner
 * being drawn and the click is an error nobody has seen, and must stay unread.
 */
class DismissPostErrorsRequest extends FormRequest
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
            'ids' => ['required', 'array', 'max:500'],
            'ids.*' => ['string', 'max:64'],
        ];
    }
}
