<?php

namespace App\Http\Controllers\Api\SelfService;

use App\Domain\Notification\Models\UserNotification;
use App\Http\Controllers\Controller;
use App\Http\Resources\UserNotificationResource;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** The caller's own in-app notifications. Read state is the only thing that can change. */
class NotificationController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $rows = $this->own($request)->when($request->boolean('unread'), fn ($q) => $q->whereNull('read_at'))
            ->orderByDesc('id')->paginate(min(max($request->integer('per_page', 25), 1), 100));

        return UserNotificationResource::collection($rows)->response();
    }

    public function unreadCount(Request $request): JsonResponse
    {
        return response()->json(['data' => ['unread' => $this->own($request)->whereNull('read_at')->count()]]);
    }

    public function markRead(Request $request, int $notification): JsonResponse
    {
        $row = $this->own($request)->findOrFail($notification);

        if ($row->read_at === null) {
            $row->forceFill(['read_at' => now()])->save();
        }

        return (new UserNotificationResource($row))->response();
    }

    public function markAllRead(Request $request): JsonResponse
    {
        $count = $this->own($request)->whereNull('read_at')->update(['read_at' => now()]);

        return response()->json(['data' => ['marked_read' => $count]]);
    }

    private function own(Request $request)
    {
        $user = $request->user();
        abort_unless($user !== null && $user->company_id !== null, 403, 'Notifications are only available to company users.');

        return UserNotification::withoutGlobalScopes()
            ->where('company_id', (int) $user->company_id)
            ->where('recipient_user_id', (int) $user->getAuthIdentifier());
    }
}
