<?php

namespace App\Http\Requests;

use App\Support\OrganizationContext;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Validates GET /api/posts/find-slot. `integration_id` is checked for
 * bare existence only (matches ANY tenant) — same split as
 * ValidatesPostChains: whether it belongs to the CURRENT organization is
 * an authorization decision made by SlotFinderService (403, not 422),
 * not a structural validation rule.
 */
class FindSlotRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * `integration_id` is one channel (the original form) or `integration_id[]`
     * for a post going to several. Normalised to a list so the rules and the
     * controller deal with one shape.
     */
    protected function prepareForValidation(): void
    {
        $id = $this->input('integration_id');

        if (is_string($id)) {
            $this->merge(['integration_id' => [$id]]);
        }
    }

    /**
     * @return list<string>
     */
    public function integrationIds(): array
    {
        /** @var list<string> */
        return array_values($this->validated('integration_id'));
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'integration_id' => ['required', 'array', 'min:1', 'max:20'],
            'integration_id.*' => ['required', 'string', Rule::exists('integrations', 'id')->where('organization_id', OrganizationContext::id())->whereNull('deleted_at')],
            // How many free slots to list (the «Кобальт» composer shows a
            // row of them). Capped: each one is a query per candidate.
            'count' => ['sometimes', 'integer', 'min:1', 'max:8'],
        ];
    }
}
