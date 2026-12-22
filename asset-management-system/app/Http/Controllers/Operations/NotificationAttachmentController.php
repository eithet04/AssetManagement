<?php

namespace App\Http\Controllers\Operations;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Operations\Concerns\InteractsWithAssetOperations;
use App\Models\MaintenanceRecord;
use App\Models\PurchaseMaster;
use App\Models\SupportConversation;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class NotificationAttachmentController extends Controller
{
    use InteractsWithAssetOperations;

    public function index(Request $request): View
    {
        $this->authorizeSection($request->user(), 'notifications');

        return view('operations.index', [
            'section' => 'notifications',
            'pageTitle' => 'Notifications',
            'reportType' => 'assets',
            'maintenanceStatus' => null,
            'supportConversations' => $request->user()->role?->slug === User::ROLE_ADMIN
                ? SupportConversation::query()->with('messages')->latest('updated_at')->limit(5)->get()
                : collect(),
            'openSupportCount' => $request->user()->role?->slug === User::ROLE_ADMIN
                ? SupportConversation::query()->where('status', 'open')->count()
                : 0,
            'notifications' => $request->user()->notifications()->latest()->paginate(20),
            'unreadNotificationCount' => $request->user()->unreadNotifications()->count(),
        ]);
    }

    public function markRead(Request $request, string $notification): RedirectResponse
    {
        $record = $request->user()->notifications()->whereKey($notification)->firstOrFail();
        $record->markAsRead();

        return back()->with('status', 'Notification marked as read.');
    }

    public function markAllRead(Request $request): RedirectResponse
    {
        $request->user()->unreadNotifications->markAsRead();

        return back()->with('status', 'All notifications marked as read.');
    }

    public function destroyOwn(Request $request, string $notification): RedirectResponse
    {
        $request->user()->notifications()->whereKey($notification)->firstOrFail()->delete();

        return back()->with('status', 'Notification permanently deleted.');
    }

    public function downloadAttachment(Request $request, string $type, int $id): BinaryFileResponse
    {
        $role = $request->user()->role?->slug;
        if ($type === 'invoice') {
            abort_unless(in_array($role, [User::ROLE_ADMIN, User::ROLE_ASSET_CONTROLLER, User::ROLE_FINANCE_OFFICER], true), 403);
        } elseif ($type !== 'maintenance') {
            abort_unless(in_array($role, [User::ROLE_ADMIN, User::ROLE_ASSET_CONTROLLER], true), 403);
        }
        $path = match ($type) {
            'invoice' => PurchaseMaster::query()->findOrFail($id)->invoice_path,
            'maintenance' => $this->maintenanceAttachmentPath($request, $id),
            default => abort(404),
        };
        abort_unless($path && Storage::disk('local')->exists($path), 404);

        return response()->download(Storage::disk('local')->path($path), basename($path));
    }

    private function maintenanceAttachmentPath(Request $request, int $id): ?string
    {
        $record = MaintenanceRecord::query()->findOrFail($id);
        if ($request->user()->role?->slug === User::ROLE_IT_TECHNICIAN) {
            abort_unless($record->assigned_to_user_id === $request->user()->id, 403);
        } elseif (in_array($request->user()->role?->slug, [User::ROLE_EMPLOYEE, User::ROLE_MANAGER, User::ROLE_HR_ADMIN_STAFF, User::ROLE_FINANCE_OFFICER], true)) {
            abort_unless($record->created_by_user_id === $request->user()->id, 403);
        } else {
            abort_unless(in_array($request->user()->role?->slug, [
                User::ROLE_ADMIN,
                User::ROLE_ASSET_CONTROLLER,
            ], true), 403);
        }

        return $record->attachment_path;
    }
}
