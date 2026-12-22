<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\SubmitFeedbackRequest;
use App\Models\Organization;
use App\Models\User;
use App\Services\Feedback\FeedbackService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * POST /api/feedback — a signed-in person writes to the platform operator.
 *
 * Not organization-scoped, on purpose: the route has no `organization`
 * middleware, so a person with no workspace (or one whose plan is used up)
 * can still write. The workspace the request came from is read from
 * `X-Organization` only as context for the operator, and only when the
 * sender really belongs to it — a header naming someone else's workspace,
 * or garbage, is ignored rather than refused, because the message matters
 * more than its context.
 */
class FeedbackController extends Controller
{
    public function __construct(private readonly FeedbackService $feedback) {}

    public function store(SubmitFeedbackRequest $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        $feedback = $this->feedback->submit(
            $user,
            $this->contextOrganization($request, $user),
            (string) $request->validated('body'),
            $request->attachmentFiles(),
        );

        return response()->json(['data' => ['id' => $feedback->id]], 201);
    }

    private function contextOrganization(Request $request, User $user): ?Organization
    {
        $id = $request->header('X-Organization');

        if (! is_string($id) || ! Str::isUlid($id)) {
            return null;
        }

        return $user->organizations()->whereKey($id)->first();
    }
}
