<?php

namespace App\Http\Controllers;

use App\Models\ActivityLog;
use App\Models\Project;
use App\Models\TesterProfile;
use App\Models\TestPath;
use App\Models\TestProfile;
use App\Models\TestSession;
use App\Models\TestSubmission;
use App\Models\TestSubmissionAttachment;
use App\Services\TestProfileMatcher;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class TestSessionController extends Controller
{
    public function start(Request $request, Project $project, TestProfileMatcher $matcher): RedirectResponse
    {
        $role = $project->effectiveRoleFor($request->user());
        if ($role === null) {
            abort(404);
        }

        if (! in_array($role, ['ADMIN', 'TESTER'], true)) {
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
            'tester_profile_id' => [
                $role === 'TESTER' ? 'required' : 'nullable',
                'integer',
                Rule::exists('tester_profiles', 'id')
                    ->where('user_id', $request->user()->id),
            ],
            'detected_screen_width' => ['nullable', 'integer', 'min:100', 'max:10000'],
            'detected_screen_height' => ['nullable', 'integer', 'min:100', 'max:10000'],
        ]);

        $projectProfile = TestProfile::where('project_id', $project->id)
            ->findOrFail($validated['test_profile_id']);
        $detectedWidth = isset($validated['detected_screen_width']) ? (int) $validated['detected_screen_width'] : null;
        $detectedHeight = isset($validated['detected_screen_height']) ? (int) $validated['detected_screen_height'] : null;

        $testerProfile = null;
        if (! empty($validated['tester_profile_id'])) {
            $testerProfile = TesterProfile::where('user_id', $request->user()->id)
                ->findOrFail($validated['tester_profile_id']);
        }

        if ($role === 'TESTER' || $testerProfile !== null) {
            if (! $testerProfile) {
                return redirect()->back()->withErrors([
                    'tester_profile_id' => 'Select one of your matching device profiles before starting a test.',
                ]);
            }

            $mismatches = $matcher->mismatchReasons(
                $projectProfile,
                $testerProfile,
                $detectedWidth,
                $detectedHeight,
                $matcher->hasScreenSizeRequirement($projectProfile),
            );

            if ($mismatches !== []) {
                return redirect()->back()->withErrors([
                    'tester_profile_id' => implode(' ', $mismatches),
                ]);
            }
        }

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
            'test_profile_id' => $projectProfile->id,
            'tester_profile_id' => $testerProfile?->id,
            'detected_screen_width' => $detectedWidth,
            'detected_screen_height' => $detectedHeight,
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
        $userRole = $project->effectiveRoleFor($user);
        if ($userRole === null) {
            abort(404);
        }

        if (! in_array($userRole, ['ADMIN', 'TESTER'], true)) {
            abort(403, 'Only project admins and testers can operate a test session.');
        }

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

        $pageIds = $pages->pluck('id')->toArray();
        $currentIndex = array_search($currentPage->id, $pageIds);
        if ($currentIndex === false) {
            $currentIndex = 0;
        }

        $previousPageId = $currentIndex > 0 ? $pageIds[$currentIndex - 1] : null;
        $nextPageId = $currentIndex < count($pageIds) - 1 ? $pageIds[$currentIndex + 1] : null;

        $pageSubmissions = TestSubmission::with(['section:id,title', 'attachments'])
            ->where('test_session_id', $session->id)
            ->where('page_id', $currentPage->id)
            ->where('user_id', $user->id)
            ->latest('submitted_at')
            ->get()
            ->each(function (TestSubmission $submission): void {
                $submission->attachments->each(function (TestSubmissionAttachment $attachment): void {
                    $attachment->setAttribute('url', route('test-submissions.attachments.show', $attachment->id));
                });
            });

        $session->update(['last_activity_at' => now()]);
        $session->load(['testProfile', 'testerProfile']);
        $session->testProfile?->makeVisible('test_credentials');

        return Inertia::render('TestSessions/Runner', [
            'session' => $session,
            'project' => $project,
            'userRole' => $userRole,
            'submissionLimits' => [
                'max_attachments' => config('platform.test_submissions.max_attachments'),
                'max_attachment_size_mb' => (int) (config('platform.test_submissions.max_attachment_size_kb') / 1024),
            ],
            'currentPage' => $currentPage,
            'submissions' => $pageSubmissions,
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
        $project = Project::findOrFail($session->project_id);
        $role = $project->effectiveRoleFor($request->user());
        if ($role === null) {
            abort(404);
        }
        if (! in_array($role, ['ADMIN', 'TESTER'], true)) {
            abort(403, 'Only project admins and testers can operate a test session.');
        }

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
        $project = Project::findOrFail($session->project_id);
        $role = $project->effectiveRoleFor($request->user());
        if ($role === null) {
            abort(404);
        }
        if (! in_array($role, ['ADMIN', 'TESTER'], true)) {
            abort(403, 'Only project admins and testers can operate a test session.');
        }

        $session->update([
            'status' => 'COMPLETED',
            'completed_at' => now(),
        ]);

        ActivityLog::create([
            'project_id' => $session->project_id,
            'user_id' => $request->user()->id,
            'message' => "Completed test session {$session->session_code}",
        ]);

        return redirect()->route('projects.paths.index', $session->project_id)
            ->with('success', 'Test session completed successfully! Choose another path to test.');
    }

    public function abandon(Request $request, TestSession $session): RedirectResponse
    {
        $this->authorizeActiveSession($session, $request->user()->id);
        $project = Project::findOrFail($session->project_id);
        $role = $project->effectiveRoleFor($request->user());
        if ($role === null) {
            abort(404);
        }
        if (! in_array($role, ['ADMIN', 'TESTER'], true)) {
            abort(403, 'Only project admins and testers can operate a test session.');
        }

        $session->update([
            'status' => 'ABANDONED',
            'last_activity_at' => now(),
        ]);

        ActivityLog::create([
            'project_id' => $session->project_id,
            'user_id' => $request->user()->id,
            'message' => "Discarded test session {$session->session_code}",
        ]);

        return redirect()->route('projects.paths.index', $session->project_id)
            ->with('success', 'Test session discarded.');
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
