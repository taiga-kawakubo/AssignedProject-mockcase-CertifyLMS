<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Enums\AnnouncementTargetType;
use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Http\Requests\Announcement\StoreRequest;
use App\Models\Announcement;
use App\Models\Certification;
use App\Models\User;
use App\Jobs\DispatchAnnouncementJob;
use App\Notifications\Auth\AnnouncementNotification;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Illuminate\View\View;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Symfony\Component\Mime\Exception\RfcComplianceException;

class AnnouncementManagementController extends Controller
{
    public function index(): View
    {
        $this->authorize('viewAny', Announcement::class);

        $announcements = Announcement::query()
            ->with([
                'targetCertification',
                'targetUser',
                'createdBy',
            ])
            ->latest('dispatched_at')
            ->paginate(10);

        return view('announcement.management.index', ['announcements' => $announcements]);
    }

    public function create(): View
    {
        $this->authorize('create', Announcement::class);

        $certifications = Certification::query()
            ->orderBy('name')
            ->get();

        $students = User::query()
            ->where('role', UserRole::Student->value)
            ->where('status', UserStatus::InProgress->value)
            ->orderBy('name')
            ->get();

        return view('announcement.management.create', [
            'certifications' => $certifications,
            'students' => $students,
        ]);
    }

    public function store(StoreRequest $request): RedirectResponse
    {
        $this->authorize('create', Announcement::class);

        $validated = $request->validated();

        $announcement = Announcement::create([
            'title' => $validated['title'],
            'body' => $validated['body'],
            'target_type' => $validated['target_type'],
            'target_certification_id' => $validated['target_certification_id'] ?? null,
            'target_user_id' => $validated['target_user_id'] ?? null,
            'created_by_user_id' => $request->user()->id,
        ]);

        DispatchAnnouncementJob::dispatch($announcement);

        return redirect()
            ->route('admin.announcements.index')
            ->with('success', '通知を作成しました。');
    }

    public function show(Announcement $announcement): View
    {
        $this->authorize('view', $announcement);

        $announcement->load([
            'targetCertification',
            'targetUser',
            'createdBy',
        ]);

        return view('announcement.management.show', ['announcement' => $announcement]);
    }
}
