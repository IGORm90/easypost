<?php

namespace App\Http\Controllers\Api;

use App\Enums\FeedbackStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\UpdateFeedbackRequest;
use App\Http\Resources\AdminFeedbackDetailResource;
use App\Http\Resources\AdminFeedbackResource;
use App\Models\Feedback;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * The platform operator's view of feedback (list, read, mark handled).
 *
 * Instance-wide like AdminUserController: no `organization` middleware and
 * no tenant scope, because a message belongs to the platform rather than to
 * the workspace it came from. `superadmin` (EnsureSuperadmin, the global
 * `users.is_superadmin` flag — never the per-tenant SUPERADMIN role) is the
 * entire gate.
 */
class AdminFeedbackController extends Controller
{
    /**
     * GET /api/admin/feedback?page=&status= — newest first, 25 per page.
     * No `status` means everything.
     */
    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'status' => ['sometimes', 'nullable', Rule::enum(FeedbackStatus::class)],
        ]);

        $query = Feedback::query()
            ->with('organization')
            ->withCount('attachments')
            // `id` breaks ties between rows created in the same second so
            // a page boundary never shows a row twice or skips one.
            ->orderByDesc('created_at')
            ->orderByDesc('id');

        if (! empty($validated['status'])) {
            $query->where('status', $validated['status']);
        }

        return AdminFeedbackResource::collection($query->paginate(25)->withQueryString())->response();
    }

    /**
     * GET /api/admin/feedback/{feedback}
     */
    public function show(Feedback $feedback): AdminFeedbackDetailResource
    {
        return new AdminFeedbackDetailResource($feedback->load(['organization', 'attachments']));
    }

    /**
     * PATCH /api/admin/feedback/{feedback} — the status is the only thing
     * that can change.
     */
    public function update(UpdateFeedbackRequest $request, Feedback $feedback): AdminFeedbackDetailResource
    {
        $feedback->update(['status' => $request->validated('status')]);

        return new AdminFeedbackDetailResource($feedback->load(['organization', 'attachments']));
    }
}
