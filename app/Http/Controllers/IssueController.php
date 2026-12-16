<?php

namespace App\Http\Controllers;

use App\Models\ActivityLog;
use App\Models\Issue;
use App\Models\IssueAttachment;
use App\Models\IssueHistory;
use App\Models\Notification;
use App\Models\Page;
use App\Models\Project;
use App\Models\ProjectMember;
use App\Models\Section;
use App\Models\TestProfile;
use App\Models\TestSession;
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
        $member = ProjectMember::where('project_id', $project->id)
            ->where('user_id', $user->id)
            ->firstOrFail();

        $query = Issue::with(['reportedBy', 'assignedTo', 'page', 'section', 'testProfile', 'attachments'])
            ->where('project_id', $project->id);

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
            $query->where(function ($q) use ($search) {
                $q->where('title', 'like', "%{$search}%")
                    ->orWhere('description', 'like', "%{$search}%")
                    ->orWhere('issue_code', 'like', "%{$search}%");
            });
        }

        // Developer view filter: option to toggle "My Assigned Issues"
        if ($member->role === 'DEVELOPER' && $request->boolean('my_assigned_only', true)) {
            $query->where('assigned_to_id', $user->id);
        }

        $issues = $query->latest()->paginate(20)->withQueryString();
        $issues->getCollection()->each(fn (Issue $issue) => $this->attachSecureMediaUrls($issue));

        $developers = ProjectMember::with('user')
            ->where('project_id', $project->id)
            ->where('role', 'DEVELOPER')
            ->get()
            ->pluck('user');

        $pages = $project->pages;

        return Inertia::render('Issues/Index', [
            'project' => $project,
            'issues' => $issues,
            'developers' => $developers,
            'pages' => $pages,
            'userRole' => $member->role,
            'filters' => $request->only(['status', 'page_id', 'assigned_to_id', 'search', 'my_assigned_only']),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'project_id' => ['required', 'integer', Rule::exists('projects', 'id')],
            'page_id' => ['required', 'integer'],
            'section_id' => ['nullable', 'integer'],
            'test_session_id' => ['nullable', 'integer'],
            'test_profile_id' => ['required', 'integer'],
            'title' => ['required', 'string', 'max:255'],
            'description' => ['required', 'string', 'max:10000'],
            'attachments' => ['nullable', 'array', 'max:'.config('platform.test_submissions.max_attachments')],
            'attachments.*' => [
                'file',
                'mimes:jpg,jpeg,png,webp,mp4,webm,mov',
                'max:'.config('platform.test_submissions.max_attachment_size_kb'),
            ],
        ]);

        $project = Project::findOrFail($validated['project_id']);
        if ($project->organization && ! $project->organization->hasActiveSubscription()) {
            return redirect()->route('organizations.subscription.show', $project->organization_id)
                ->with('error', 'This organization subscription is inactive. Renew it to report issues.');
        }

        $member = ProjectMember::where('project_id', $project->id)
            ->where('user_id', $request->user()->id)
            ->firstOrFail();
        if (! in_array($member->role, ['ADMIN', 'TESTER'], true)) {
            abort(403, 'Only project admins and testers can report issues.');
        }

        $page = Page::where('project_id', $project->id)->findOrFail($validated['page_id']);
        if (! empty($validated['section_id'])) {
            Section::where('page_id', $page->id)->findOrFail($validated['section_id']);
        }

        $profile = TestProfile::where('project_id', $project->id)->findOrFail($validated['test_profile_id']);
        $session = null;
        if (! empty($validated['test_session_id'])) {
            $session = TestSession::whereKey($validated['test_session_id'])
                ->where('project_id', $project->id)
                ->where('user_id', $request->user()->id)
                ->where('status', 'IN_PROGRESS')
                ->firstOrFail();

            if ($session->test_profile_id !== $profile->id) {
                return redirect()->back()->withErrors(['test_profile_id' => 'The selected profile does not match this test session.']);
            }

            if ($session->test_path_id
                && ! $session->testPath()->firstOrFail()->pages()->where('pages.id', $page->id)->exists()) {
                abort(404);
            }
        }

        $issueCode = 'ISS-'.Str::upper(Str::random(8));

        $storedPaths = [];
        try {
            DB::transaction(function () use ($validated, $request, $project, $session, $page, $profile, $issueCode, &$storedPaths): void {
                $issue = Issue::create([
                    'issue_code' => $issueCode,
                    'project_id' => $project->id,
                    'test_session_id' => $session?->id,
                    'reported_by_id' => $request->user()->id,
                    'page_id' => $page->id,
                    'section_id' => $validated['section_id'] ?? null,
                    'test_profile_id' => $profile->id,
                    'title' => $validated['title'],
                    'description' => $validated['description'],
                    'status' => 'PENDING',
                ]);

                foreach ($validated['attachments'] ?? [] as $file) {
                    $path = $file->store("issue-attachments/{$project->id}", 'local');
                    if ($path === false) {
                        throw new RuntimeException('An issue attachment could not be stored.');
                    }

                    $storedPaths[] = $path;
                    IssueAttachment::create([
                        'issue_id' => $issue->id,
                        'file_type' => $file->getMimeType(),
                        'file_url' => $path,
                        'file_name' => $file->getClientOriginalName(),
                        'file_size' => $file->getSize(),
                    ]);
                }

                IssueHistory::create([
                    'issue_id' => $issue->id,
                    'user_id' => $request->user()->id,
                    'action' => 'CREATED',
                    'old_value' => null,
                    'new_value' => 'PENDING',
                ]);

                ActivityLog::create([
                    'project_id' => $project->id,
                    'user_id' => $request->user()->id,
                    'message' => "Reported issue {$issueCode}: {$issue->title}",
                ]);
            });
        } catch (Throwable $exception) {
            Storage::disk('local')->delete($storedPaths);

            throw $exception;
        }

        return redirect()->back()->with('success', "Issue {$issueCode} reported successfully!");
    }

    public function show(Request $request, Issue $issue): Response
    {
        $issue->load([
            'project',
            'page',
            'section',
            'testProfile',
            'testSession',
            'reportedBy',
            'assignedTo',
            'attachments',
            'history.user',
        ]);

        $member = ProjectMember::where('project_id', $issue->project_id)
            ->where('user_id', $request->user()->id)
            ->firstOrFail();
        $this->attachSecureMediaUrls($issue);

        $developers = ProjectMember::with('user')
            ->where('project_id', $issue->project_id)
            ->where('role', 'DEVELOPER')
            ->get()
            ->pluck('user');

        return Inertia::render('Issues/Show', [
            'issue' => $issue,
            'developers' => $developers,
            'userRole' => $member->role,
        ]);
    }

    public function assign(Request $request, Issue $issue): RedirectResponse
    {
        $member = ProjectMember::where('project_id', $issue->project_id)
            ->where('user_id', $request->user()->id)
            ->firstOrFail();
        if ($member->role !== 'ADMIN') {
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
        $oldStatus = $issue->status;
        $issue->status = 'ASSIGNED';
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
        $member = ProjectMember::where('project_id', $issue->project_id)
            ->where('user_id', $user->id)
            ->firstOrFail();

        if ($member->role !== 'ADMIN'
            && ($member->role !== 'DEVELOPER' || $issue->assigned_to_id !== $user->id)) {
            abort(403, 'Only assigned developers or admins can update status.');
        }

        $oldStatus = $issue->status;
        $newStatus = $validated['status'];

        $issue->status = $newStatus;
        if ($newStatus === 'RESOLVED') {
            $issue->resolved_at = now();
        }
        $issue->save();

        IssueHistory::create([
            'issue_id' => $issue->id,
            'user_id' => $user->id,
            'action' => $newStatus === 'RESOLVED' ? 'RESOLVED' : 'STATUS_CHANGED',
            'old_value' => $oldStatus,
            'new_value' => $newStatus,
        ]);

        // Notify reporter when issue is resolved
        if ($newStatus === 'RESOLVED' && $issue->reported_by_id !== $user->id) {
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
        $member = ProjectMember::where('project_id', $issue->project_id)
            ->where('user_id', $request->user()->id)
            ->firstOrFail();
        if ($issue->reported_by_id !== $request->user()->id && $member->role !== 'ADMIN') {
            abort(403, 'Only the issue reporter or a project admin can reopen an issue.');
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

        if ($issue->assigned_to_id) {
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
        if ($issue->reported_by_id !== $request->user()->id) {
            $member = ProjectMember::where('project_id', $issue->project_id)
                ->where('user_id', $request->user()->id)
                ->firstOrFail();

            if (! in_array($member->role, ['ADMIN', 'DEVELOPER'], true)) {
                abort(404);
            }
        }

        $disk = Storage::disk('local');
        if (! $disk->exists($attachment->file_url)) {
            abort(404);
        }

        return response()->file($disk->path($attachment->file_url), [
            'Content-Type' => $attachment->file_type,
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "default-src 'none'; sandbox",
        ]);
    }

    private function attachSecureMediaUrls(Issue $issue): void
    {
        $issue->attachments->each(function (IssueAttachment $attachment): void {
            $attachment->setAttribute('file_url', route('issues.attachments.show', $attachment->id));
        });
    }
}
