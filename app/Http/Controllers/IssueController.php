<?php

namespace App\Http\Controllers;

use App\Models\ActivityLog;
use App\Models\Issue;
use App\Models\IssueAttachment;
use App\Models\IssueHistory;
use App\Models\Notification;
use App\Models\Project;
use App\Models\ProjectMember;
use App\Models\TestSubmission;
use App\Models\TestSubmissionAttachment;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use RuntimeException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Throwable;

class IssueController extends Controller
{
    public function index(Request $request, Project $project): Response
    {
        $user = $request->user();
        $userRole = $this->authorizeIssueAccess($request, $project);

        $query = Issue::with([
            'reportedBy',
            'assignedTo',
            'page',
            'section',
            'testProfile',
            'testSubmission:id,tag,user_id',
            'testSubmission.user:id,name',
            'attachments',
        ])->where('project_id', $project->id);

        if ($request->filled('status')) {
            $query->where('status', $request->input('status'));
        }

        if ($request->filled('page_id')) {
            $query->where('page_id', $request->input('page_id'));
        }

        if ($request->filled('assigned_to_id')) {
            $query->where('assigned_to_id', $request->input('assigned_to_id'));
        }

        if ($request->filled('search')) {
            $search = $request->input('search');
            $query->where(function ($q) use ($search): void {
                $q->where('title', 'like', "%{$search}%")
                    ->orWhere('description', 'like', "%{$search}%")
                    ->orWhere('issue_code', 'like', "%{$search}%");
            });
        }

        $myAssignedOnly = $userRole === 'DEVELOPER' && $request->boolean('my_assigned_only', true);
        if ($myAssignedOnly) {
            $query->where('assigned_to_id', $user->id);
        }

        $issues = $query->latest()->paginate(20)->withQueryString();
        $issues->getCollection()->each(fn (Issue $issue) => $this->attachSecureMediaUrls($issue));

        $developers = ProjectMember::with('user')
            ->where('project_id', $project->id)
            ->where('role', 'DEVELOPER')
            ->get()
            ->pluck('user')
            ->filter()
            ->values();

        $pages = $project->pages;

        return Inertia::render('Issues/Index', [
            'project' => $project,
            'issues' => $issues,
            'developers' => $developers,
            'pages' => $pages,
            'userRole' => $userRole,
            'currentUserId' => $user->id,
            'myAssignedOnly' => $myAssignedOnly,
            'filters' => $request->only(['status', 'page_id', 'assigned_to_id', 'search']),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'test_submission_id' => ['required', 'integer'],
            'title' => ['required', 'string', 'max:255'],
            'description' => ['required', 'string', 'max:10000'],
            'assigned_to_id' => ['nullable', 'integer'],
            'attachments' => ['nullable', 'array', 'max:'.config('platform.test_submissions.max_attachments')],
            'attachments.*' => [
                'file',
                'mimes:jpg,jpeg,png,webp,mp4,webm,mov,mkv',
                'max:'.config('platform.test_submissions.max_attachment_size_kb'),
            ],
        ]);

        $submission = TestSubmission::with(['project.organization'])
            ->find($validated['test_submission_id']);
        if (! $submission) {
            abort(404);
        }

        $project = $submission->project;
        $userRole = $this->authorizeIssueAccess($request, $project);

        if ($project->organization && ! $project->organization->hasActiveSubscription()) {
            return redirect()->route('organizations.subscription.show', $project->organization_id)
                ->with('error', 'This organization subscription is inactive. Renew it to raise issues.');
        }

        if ($submission->processing_status !== 'READY') {
            return redirect()->back()->withErrors([
                'test_submission_id' => 'Wait for this submission’s media to finish processing before raising an issue.',
            ]);
        }

        $assignedToId = null;
        if (! empty($validated['assigned_to_id'])) {
            if ($userRole !== 'ADMIN') {
                abort(403, 'Only project admins can assign issues.');
            }

            $request->validate([
                'assigned_to_id' => [
                    'integer',
                    Rule::exists('project_members', 'user_id')
                        ->where('project_id', $project->id)
                        ->where('role', 'DEVELOPER'),
                ],
            ]);

            $assignedToId = (int) $validated['assigned_to_id'];
        }

        $issueCode = 'ISS-'.Str::upper(Str::random(8));
        $storedPaths = [];

        try {
            $issue = DB::transaction(function () use ($validated, $request, $project, $submission, $assignedToId, $issueCode, &$storedPaths): Issue {
                $lockedSubmission = TestSubmission::whereKey($submission->id)->lockForUpdate()->firstOrFail();
                $status = $assignedToId !== null ? 'ASSIGNED' : 'PENDING';

                $issue = Issue::create([
                    'issue_code' => $issueCode,
                    'project_id' => $project->id,
                    'test_session_id' => $lockedSubmission->test_session_id,
                    'test_submission_id' => $lockedSubmission->id,
                    'reported_by_id' => $request->user()->id,
                    'assigned_to_id' => $assignedToId,
                    'page_id' => $lockedSubmission->page_id,
                    'section_id' => $lockedSubmission->section_id,
                    'test_profile_id' => $lockedSubmission->test_profile_id,
                    'title' => $validated['title'],
                    'description' => $validated['description'],
                    'status' => $status,
                ]);

                foreach ($validated['attachments'] ?? [] as $file) {
                    $path = $file->store("issue-attachments/{$project->id}", 'local');
                    if ($path === false) {
                        throw new RuntimeException('An issue attachment could not be stored.');
                    }

                    $storedPaths[] = $path;
                    $originalName = $file->getClientOriginalName();
                    $mimeType = $file->getMimeType() ?: 'application/octet-stream';
                    if ($mimeType === 'video/x-matroska' && str_ends_with(mb_strtolower($originalName), '.webm')) {
                        $mimeType = 'video/webm';
                    }

                    IssueAttachment::create([
                        'issue_id' => $issue->id,
                        'file_type' => $mimeType,
                        'file_url' => $path,
                        'file_name' => $originalName,
                        'file_size' => $file->getSize(),
                    ]);
                }

                $lockedSubmission->update([
                    'review_status' => 'ISSUE_RAISED',
                    'reviewed_by_id' => $request->user()->id,
                    'reviewed_at' => now(),
                ]);

                IssueHistory::create([
                    'issue_id' => $issue->id,
                    'user_id' => $request->user()->id,
                    'action' => 'CREATED',
                    'old_value' => null,
                    'new_value' => $status,
                ]);

                if ($assignedToId !== null) {
                    $issue->load('assignedTo');
                    IssueHistory::create([
                        'issue_id' => $issue->id,
                        'user_id' => $request->user()->id,
                        'action' => 'ASSIGNED',
                        'old_value' => 'Unassigned',
                        'new_value' => $issue->assignedTo->name,
                    ]);

                    Notification::create([
                        'user_id' => $assignedToId,
                        'title' => 'Issue Assigned',
                        'message' => "Issue {$issue->issue_code} has been assigned to you.",
                        'link' => route('issues.show', $issue->id),
                    ]);
                }

                ActivityLog::create([
                    'project_id' => $project->id,
                    'user_id' => $request->user()->id,
                    'message' => "Raised issue {$issueCode} from submission #{$submission->id}: {$issue->title}",
                ]);

                return $issue;
            });
        } catch (Throwable $exception) {
            Storage::disk('local')->delete($storedPaths);

            throw $exception;
        }

        return redirect()->back()->with('success', "Issue {$issue->issue_code} raised successfully!");
    }

    public function show(Request $request, Issue $issue): Response
    {
        $issue->load([
            'project',
            'page',
            'section',
            'testProfile',
            'testSession',
            'testSubmission.user:id,name',
            'testSubmission.attachments',
            'reportedBy',
            'assignedTo',
            'attachments',
            'history.user',
        ]);

        $userRole = $this->authorizeIssueAccess($request, $issue->project);
        $this->attachSecureMediaUrls($issue);

        if ($issue->testSubmission) {
            $issue->testSubmission->attachments->each(function (TestSubmissionAttachment $attachment): void {
                $attachment->setAttribute('url', route('test-submissions.attachments.show', $attachment->id));
            });
        }

        $developers = ProjectMember::with('user')
            ->where('project_id', $issue->project_id)
            ->where('role', 'DEVELOPER')
            ->get()
            ->pluck('user')
            ->filter()
            ->values();

        return Inertia::render('Issues/Show', [
            'issue' => $issue,
            'developers' => $developers,
            'userRole' => $userRole,
            'currentUserId' => $request->user()->id,
        ]);
    }

    public function assign(Request $request, Issue $issue): RedirectResponse
    {
        $userRole = $this->authorizeIssueAccess($request, $issue->project);
        if ($userRole !== 'ADMIN') {
            abort(403, 'Only project admins can assign issues.');
        }

        $validated = $request->validate([
            'assigned_to_id' => [
                'required',
                'integer',
                Rule::exists('project_members', 'user_id')
                    ->where('project_id', $issue->project_id)
                    ->where('role', 'DEVELOPER'),
            ],
        ]);

        $oldAssigned = $issue->assignedTo ? $issue->assignedTo->name : 'Unassigned';
        $issue->assigned_to_id = $validated['assigned_to_id'];
        $issue->status = 'ASSIGNED';
        $issue->resolved_at = null;
        $issue->save();

        $issue->load('assignedTo');

        IssueHistory::create([
            'issue_id' => $issue->id,
            'user_id' => $request->user()->id,
            'action' => 'ASSIGNED',
            'old_value' => $oldAssigned,
            'new_value' => $issue->assignedTo->name,
        ]);

        Notification::create([
            'user_id' => $validated['assigned_to_id'],
            'title' => 'Issue Assigned',
            'message' => "Issue {$issue->issue_code} has been assigned to you.",
            'link' => route('issues.show', $issue->id),
        ]);

        ActivityLog::create([
            'project_id' => $issue->project_id,
            'user_id' => $request->user()->id,
            'message' => "Assigned issue {$issue->issue_code} to {$issue->assignedTo->name}",
        ]);

        return redirect()->back()->with('success', 'Issue assigned successfully.');
    }

    public function updateStatus(Request $request, Issue $issue): RedirectResponse
    {
        $validated = $request->validate([
            'status' => 'required|in:IN_PROGRESS,RESOLVED',
        ]);

        $user = $request->user();
        $userRole = $this->authorizeIssueAccess($request, $issue->project);

        if ($userRole !== 'ADMIN'
            && ($userRole !== 'DEVELOPER' || $issue->assigned_to_id !== $user->id)) {
            abort(403, 'Only assigned developers or admins can update status.');
        }

        $oldStatus = $issue->status;
        $newStatus = $validated['status'];

        if ($oldStatus === $newStatus) {
            return redirect()->back();
        }

        $issue->status = $newStatus;
        if ($newStatus === 'RESOLVED') {
            $issue->resolved_at = now();
        } else {
            $issue->resolved_at = null;
        }
        $issue->save();

        IssueHistory::create([
            'issue_id' => $issue->id,
            'user_id' => $user->id,
            'action' => $newStatus === 'RESOLVED' ? 'RESOLVED' : 'STATUS_CHANGED',
            'old_value' => $oldStatus,
            'new_value' => $newStatus,
        ]);

        if ($newStatus === 'RESOLVED'
            && $issue->reported_by_id !== $user->id
            && $issue->reportedBy
            && in_array($issue->project->effectiveRoleFor($issue->reportedBy), ['ADMIN', 'DEVELOPER'], true)) {
            Notification::create([
                'user_id' => $issue->reported_by_id,
                'title' => 'Issue Resolved',
                'message' => "Issue {$issue->issue_code} was marked as Resolved.",
                'link' => route('issues.show', $issue->id),
            ]);
        }

        ActivityLog::create([
            'project_id' => $issue->project_id,
            'user_id' => $user->id,
            'message' => "Updated issue {$issue->issue_code} status to {$newStatus}",
        ]);

        return redirect()->back()->with('success', "Status updated to {$newStatus}.");
    }

    public function reopen(Request $request, Issue $issue): RedirectResponse
    {
        $userRole = $this->authorizeIssueAccess($request, $issue->project);
        if ($issue->reported_by_id !== $request->user()->id && $userRole !== 'ADMIN') {
            abort(403, 'Only the issue raiser or a project admin can reopen an issue.');
        }

        if ($issue->status !== 'RESOLVED') {
            return redirect()->back()->withErrors(['status' => 'Only resolved issues can be reopened.']);
        }

        $oldStatus = $issue->status;
        $issue->status = 'REOPENED';
        $issue->resolved_at = null;
        $issue->save();

        IssueHistory::create([
            'issue_id' => $issue->id,
            'user_id' => $request->user()->id,
            'action' => 'REOPENED',
            'old_value' => $oldStatus,
            'new_value' => 'REOPENED',
        ]);

        if ($issue->assigned_to_id
            && $issue->assigned_to_id !== $request->user()->id
            && $issue->assignedTo
            && in_array($issue->project->effectiveRoleFor($issue->assignedTo), ['ADMIN', 'DEVELOPER'], true)) {
            Notification::create([
                'user_id' => $issue->assigned_to_id,
                'title' => 'Issue Reopened',
                'message' => "Issue {$issue->issue_code} was reopened.",
                'link' => route('issues.show', $issue->id),
            ]);
        }

        ActivityLog::create([
            'project_id' => $issue->project_id,
            'user_id' => $request->user()->id,
            'message' => "Reopened issue {$issue->issue_code}",
        ]);

        return redirect()->back()->with('success', 'Issue reopened.');
    }

    public function showAttachment(Request $request, IssueAttachment $attachment): BinaryFileResponse
    {
        $issue = $attachment->issue;
        $role = $issue->project->effectiveRoleFor($request->user());
        if (! in_array($role, ['ADMIN', 'DEVELOPER'], true)) {
            abort(404);
        }

        $disk = Storage::disk('local');
        if (! $disk->exists($attachment->file_url)) {
            abort(404);
        }

        $contentType = $attachment->file_type;
        if ($contentType === 'video/x-matroska' && str_ends_with(mb_strtolower($attachment->file_name), '.webm')) {
            $contentType = 'video/webm';
        }

        return response()->file($disk->path($attachment->file_url), [
            'Content-Type' => $contentType,
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "default-src 'none'; sandbox",
        ]);
    }

    private function authorizeIssueAccess(Request $request, Project $project): string
    {
        $role = $project->effectiveRoleFor($request->user());
        if ($role === null) {
            abort(404);
        }

        if (! in_array($role, ['ADMIN', 'DEVELOPER'], true)) {
            abort(403, 'Only project admins and developers can access project issues.');
        }

        return $role;
    }

    private function attachSecureMediaUrls(Issue $issue): void
    {
        $issue->attachments->each(function (IssueAttachment $attachment): void {
            $attachment->setAttribute('file_url', route('issues.attachments.show', $attachment->id));
        });
    }
}
