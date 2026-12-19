<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\UpdateUserPreferenceRequest;
use App\Models\User;
use App\Services\Account\UserPreferenceService;
use App\Support\OrganizationContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * What the app remembers about the signed-in person. Both routes sit behind
 * the `organization` middleware: organization-scoped keys need the current
 * organization, and the SPA only reads these once a workspace is open.
 *
 * Writing is closed to an impersonated session (route middleware) — a support
 * operator looking around must not change the real person's settings.
 */
class UserPreferenceController extends Controller
{
    public function __construct(private readonly UserPreferenceService $preferences) {}

    public function index(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        return response()->json($this->preferences->all($user, (string) OrganizationContext::id()));
    }

    public function update(UpdateUserPreferenceRequest $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $key = $request->preferenceKey();
        abort_if($key === null, 422);

        $value = $this->preferences->set($user, (string) OrganizationContext::id(), $key, $request->validated('value'));

        return response()->json(['key' => $key->value, 'value' => $value]);
    }
}
