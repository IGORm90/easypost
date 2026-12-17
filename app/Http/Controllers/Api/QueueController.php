<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\QueueRequest;
use App\Services\Posts\QueueOverviewService;
use Illuminate\Http\JsonResponse;

class QueueController extends Controller
{
    public function __construct(private readonly QueueOverviewService $queue) {}

    /**
     * GET /api/queue — every channel with its upcoming slots, free or holding
     * a post. Read-only, same bar as GET /api/calendar: it is a view of the
     * organization's own posts.
     */
    public function index(QueueRequest $request): JsonResponse
    {
        return response()->json($this->queue->overview($request->weeks()));
    }
}
