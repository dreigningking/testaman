<?php

namespace App\Http\Controllers;

use App\Models\ActivityLog;
use App\Models\Issue;
use App\Models\Project;
use App\Models\ProjectMember;
use App\Models\TestPath;
use App\Models\TestSession;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class TestSessionController extends Controller
{
    public function start(Request $request, Project $project): RedirectResponse
    {
        $member = ProjectMember::where('project_id', $project->id)
            ->where('user_id', $request->user()->id)
            ->firstOrFail();

        if (! in_array($member->role, ['ADMIN', 'TESTER'], true)) {
            abort(403, 'Only project admins and testers can start a test session.');
        }

        $validated = $request->validate([
            'test_profile_id' => [
                'required',
                'integer',
                Rule::exists('test_profiles', 'id')->where('project_id', $project->id),
            ],
            'test_path_id' => [
                'required',
                'integer',
                Rule::exists('test_paths', 'id')->where('project_id', $project->id),
            ],
        ]);

        $path = TestPath::with('pages')
            ->where('project_id', $project->id)
            ->findOrFail($validated['test_path_id']);
        $firstPage = $path->pages->first();

        if (! $firstPage) {
            return redirect()->back()->withErrors(['error' => 'Add at least one page to this testing path before starting.']);
        }

        $sessionCode = 'SES-'.Str::upper(Str::random(8));

        $session = TestSession::create([
            'session_code' => $sessionCode,
            'project_id' => $project->id,
            'test_path_id' => $path->id,
            'user_id' => $request->user()->id,
            'test_profile_id' => $validated['test_profile_id'],
            'current_page_id' => $firstPage->id,
            'status' => 'IN_PROGRESS',
            'started_at' => now(),
            'last_activity_at' => now(),
        ]);

        ActivityLog::create([
            'project_id' => $project->id,
            'user_id' => $request->user()->id,
            'message' => "Started test session {$sessionCode}",
        ]);

        return redirect()->route('test-sessions.runner', $session->id);
    }

    public function runner(Request $request, TestSession $session): Response|RedirectResponse
    {
        $user = $request->user();
        $this->authorizeActiveSession($session, $user->id);

        $project = Project::findOrFail($session->project_id);
        $member = ProjectMember::where('project_id', $project->id)
            ->where('user_id', $user->id)
            ->firstOrFail();

        $pages = $session->test_path_id
            ? $session->testPath()->with('pages')->firstOrFail()->pages
            : $project->pages()->orderBy('display_order', 'asc')->get();
        if ($pages->isEmpty()) {
            abort(404, 'No pages are available in this test path.');
        }

        $currentPage = $pages->firstWhere('id', $session->current_page_id);
        if (! $currentPage) {
            $currentPage = $pages->first();
            $session->update(['current_page_id' => $currentPage->id]);
        }
        $currentPage->load('sections');

        // Determine page index and total pages
        $pageIds = $pages->pluck('id')->toArray();
        $currentIndex = array_search($currentPage->id, $pageIds);
        if ($currentIndex === false) {
            $currentIndex = 0;
        }

        $previousPageId = $currentIndex > 0 ? $pageIds[$currentIndex - 1] : null;
        $nextPageId = $currentIndex < count($pageIds) - 1 ? $pageIds[$currentIndex + 1] : null;

        // Fetch issues for this page in this session
        $issues = Issue::with(['reportedBy', 'assignedTo', 'section', 'attachments'])
            ->where('page_id', $currentPage->id)
            ->where('test_session_id', $session->id)
            ->latest()
            ->get();

        $session->update(['last_activity_at' => now()]);

        return Inertia::render('TestSessions/Runner', [
            'session' => $session->load('testProfile'),
            'project' => $project,
            'userRole' => $member->role,
            'submissionLimits' => [
                'max_attachments' => config('platform.test_submissions.max_attachments'),
                'max_attachment_size_mb' => (int) (config('platform.test_submissions.max_attachment_size_kb') / 1024),
            ],
            'currentPage' => $currentPage,
            'issues' => $issues,
            'pageProgress' => [
                'current_index' => $currentIndex + 1,
                'total_pages' => count($pageIds),
                'previous_page_id' => $previousPageId,
                'next_page_id' => $nextPageId,
                'is_first' => $currentIndex === 0,
                'is_last' => $currentIndex === count($pageIds) - 1,
            ],
        ]);
    }

    public function navigate(Request $request, TestSession $session): RedirectResponse
    {
        $this->authorizeActiveSession($session, $request->user()->id);
        ProjectMember::where('project_id', $session->project_id)
            ->where('user_id', $request->user()->id)
            ->firstOrFail();

        $validated = $request->validate([
            'page_id' => [
                'required',
                'integer',
                Rule::exists('pages', 'id')->where('project_id', $session->project_id),
            ],
        ]);

        $pageIds = $session->test_path_id
            ? $session->testPath()->firstOrFail()->pages()->pluck('pages.id')
            : Project::findOrFail($session->project_id)->pages()->pluck('pages.id');

        if (! $pageIds->contains((int) $validated['page_id'])) {
            abort(404, 'The selected page is not part of this test session.');
        }

        $session->update([
            'current_page_id' => $validated['page_id'],
            'last_activity_at' => now(),
        ]);

        return redirect()->route('test-sessions.runner', $session->id);
    }

    public function complete(Request $request, TestSession $session): RedirectResponse
    {
        $this->authorizeActiveSession($session, $request->user()->id);
        ProjectMember::where('project_id', $session->project_id)
            ->where('user_id', $request->user()->id)
            ->firstOrFail();

        $session->update([
            'status' => 'COMPLETED',
            'completed_at' => now(),
        ]);

        ActivityLog::create([
            'project_id' => $session->project_id,
            'user_id' => $request->user()->id,
            'message' => "Completed test session {$session->session_code}",
        ]);

        return redirect()->route('projects.show', $session->project_id)
            ->with('success', 'Test session completed successfully!');
    }

    private function authorizeActiveSession(TestSession $session, int $userId): void
    {
        if ($session->user_id !== $userId) {
            abort(403, 'Unauthorized access to this test session.');
        }

        if ($session->status !== 'IN_PROGRESS') {
            abort(404, 'This test session is no longer active.');
        }
    }
}
