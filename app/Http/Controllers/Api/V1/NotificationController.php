<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Http\Resources\NotificationResource;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Notifications\DatabaseNotification;

/**
 * The account's inbox.
 *
 * Account-level rather than student-level, because a notification is delivered to
 * a person holding a phone, not to a child record: a parent with three children
 * wants one inbox. Which child each entry concerns is in the payload, and
 * `?student_id=` narrows to one of them.
 *
 * @group Devices and notifications
 */
final class NotificationController extends BaseController
{
    public function index(Request $request): JsonResponse
    {
        $request->validate([
            'student_id' => ['nullable', 'integer'],
            'unread' => ['nullable', 'boolean'],
        ]);

        $notifications = $this->query($request)
            ->when($request->boolean('unread'), fn ($q) => $q->whereNull('read_at'))
            // Unread first, then newest: the thing a student has not seen is the
            // thing they opened the screen for.
            ->orderByRaw('read_at IS NOT NULL')
            ->orderByDesc('created_at')
            ->paginate(perPage: min($request->integer('per_page', 20), 50));

        return $this->paginated($notifications, NotificationResource::class);
    }

    /** The badge on the bell icon - cheap enough to poll. */
    public function unreadCount(Request $request): JsonResponse
    {
        return $this->ok([
            'unread_count' => $this->query($request)->whereNull('read_at')->count(),
        ]);
    }

    public function markRead(Request $request, string $notification): JsonResponse
    {
        $record = $this->query($request)->findOrFail($notification);

        // Not touched again once read, so "read 3 days ago" stays true.
        if ($record->read_at === null) {
            $record->markAsRead();
        }

        return $this->ok(new NotificationResource($record), 'Marked as read.');
    }

    public function markAllRead(Request $request): JsonResponse
    {
        $this->query($request)->whereNull('read_at')->update(['read_at' => now()]);

        return $this->ok(null, 'All caught up.');
    }

    /**
     * Always scoped to the caller's own notifications - there is no path here that
     * can reach another account's inbox.
     *
     * @return \Illuminate\Database\Eloquent\Builder<DatabaseNotification>
     */
    private function query(Request $request): \Illuminate\Database\Eloquent\Builder
    {
        $user = $request->user();

        return DatabaseNotification::query()
            ->where('notifiable_type', $user->getMorphClass())
            ->where('notifiable_id', $user->getKey())
            ->when(
                $request->integer('student_id'),
                fn ($q, int $id) => $q->where('data->student_id', $id),
            );
    }
}
