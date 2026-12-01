<?php

namespace App\Http\Controllers\Admin;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/** The person's own notification centre. */
class NotificationController
{
    public function index(Request $request): View
    {
        return view('admin.notifications', ['notifications' => $request->user()->notifications()->latest()->paginate(40)]);
    }

    /** Mark one as read and follow its link (only into this site). */
    public function open(Request $request, string $id): RedirectResponse
    {
        $notification = $request->user()->notifications()->whereKey($id)->firstOrFail();
        $notification->markAsRead();
        $url = (string) ($notification->data['url'] ?? '');

        return str_starts_with($url, rtrim((string) config('app.url'), '/').'/') ? redirect()->to($url) : redirect()->route('admin.notifications');
    }

    public function readAll(Request $request): RedirectResponse
    {
        $request->user()->unreadNotifications()->update(['read_at' => now()]);

        return back()->with('message', 'All notifications marked as read.');
    }
}
