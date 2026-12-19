<?php

namespace App\Http\Controllers;

use App\Models\Notification;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class NotificationController extends Controller
{
    public function index(Request $request): Response
    {
        $notifications = Notification::where('user_id', $request->user()->id)
            ->latest()
            ->paginate(20);

        return Inertia::render('Notifications/Index', [
            'notifications' => $notifications,
        ]);
    }

    public function markAsRead(Request $request, Notification $notification): RedirectResponse
    {
        if ($notification->user_id !== $request->user()->id) {
            abort(403, 'You are not authorized to access this notification.');
        }

        if (! $notification->is_read) {
            $notification->update(['is_read' => true]);
        }

        if ($notification->link && $this->isSafeInternalLink($request, $notification->link)) {
            return redirect($notification->link);
        }

        return redirect()->back();
    }

    private function isSafeInternalLink(Request $request, string $link): bool
    {
        if (str_starts_with($link, '/') && ! str_starts_with($link, '//') && ! str_starts_with($link, '/\\')) {
            return true;
        }

        $parsed = parse_url($link);
        if (! is_array($parsed)
            || ! isset($parsed['host'], $parsed['scheme'])
            || ! in_array(mb_strtolower($parsed['scheme']), ['http', 'https'], true)) {
            return false;
        }

        $appHost = parse_url((string) config('app.url'), PHP_URL_HOST);

        return in_array($parsed['host'], array_filter([$request->getHost(), $appHost]), true);
    }

    public function markAllAsRead(Request $request): RedirectResponse
    {
        Notification::where('user_id', $request->user()->id)
            ->where('is_read', false)
            ->update(['is_read' => true]);

        return redirect()->back()->with('success', 'All notifications marked as read.');
    }
}
