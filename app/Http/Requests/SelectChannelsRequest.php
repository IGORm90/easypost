<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Validates POST /api/integrations/{provider}/select. Only the shape is
 * checked here; whether each value was actually offered, and whether the
 * caller owns the selection, is decided against the stored selection by
 * `IntegrationController::select()` — nothing in this request can tell.
 *
 * Authorization is deliberately trivial for the same reason as
 * ConnectIntegrationRequest: the real decision binds to what was stored
 * server side when the sign-in finished.
 */
class SelectChannelsRequest extends FormRequest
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
            'selection_id' => ['required', 'string'],
            'values' => ['required', 'array', 'min:1'],
            'values.*' => ['required', 'string', 'distinct'],
        ];
    }
}
