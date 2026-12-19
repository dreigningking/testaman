<?php

namespace App\Http\Controllers;

use App\Models\OrganizationMember;
use App\Models\Page;
use App\Models\Project;
use App\Models\ProjectMember;
use App\Models\TesterProfile;
use App\Models\TestPath;
use App\Models\TestProfile;
use App\Models\TestSubmission;
use App\Models\TestSubmissionAttachment;
use App\Notifications\NewTestingPathAdded;
use App\Services\TestProfileMatcher;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class TestPathController extends Controller
{
    public function index(Request $request, Project $project): Response
    {
        $user = $request->user();
        $userRole = $this->projectRole($request, $project);

        $paths = TestPath::query()
            ->where('project_id', $project->id)
            ->withCount([
                'pages',
                'submissions as user_tests_count' => fn ($query) => $query->where('user_id', $user->id),
            ])
            ->orderBy('id')
            ->get();

        return Inertia::render('Projects/Paths', [
            'project' => $project,
            'userRole' => $userRole,
            'paths' => $paths,
            'profilesCount' => TestProfile::where('project_id', $project->id)->count(),
        ]);
    }

    public function show(
        Request $request,
        Project $project,
        TestPath $path,
        TestProfileMatcher $matcher,
    ): Response {
        $user = $request->user();
        $userRole = $this->projectRole($request, $project);
        $this->ensurePathBelongsToProject($path, $project);

        $path->load('pages');

        $projectProfiles = TestProfile::where('project_id', $project->id)
            ->orderBy('device_type')
            ->get();
        $testerProfiles = TesterProfile::where('user_id', $user->id)
            ->latest()
            ->get();

        $profileMatches = [];
        foreach ($projectProfiles as $required) {
            $matchingIds = $testerProfiles
                ->filter(fn (TesterProfile $personal): bool => $matcher->matches($required, $personal))
                ->pluck('id')
                ->values()
                ->all();

            $profileMatches[$required->id] = [
                'matching_tester_profile_ids' => $matchingIds,
                'has_screen_requirement' => $matcher->hasScreenSizeRequirement($required),
            ];
        }

        $submissionStatsRows = TestSubmission::query()
            ->where('project_id', $project->id)
            ->where('test_path_id', $path->id)
            ->where('user_id', $user->id)
            ->selectRaw('test_profile_id, COUNT(*) as tests_count, COUNT(DISTINCT page_id) as pages_tested_count')
            ->groupBy('test_profile_id')
            ->get()
            ->keyBy('test_profile_id');

        $profileTestStats = [];
        foreach ($projectProfiles as $required) {
            $row = $submissionStatsRows->get($required->id);
            $profileTestStats[$required->id] = [
                'tests_count' => (int) ($row->tests_count ?? 0),
                'pages_tested_count' => (int) ($row->pages_tested_count ?? 0),
            ];
        }

        $pages = in_array($userRole, ['ADMIN', 'DEVELOPER'], true)
            ? $project->pages()->orderBy('display_order')->get(['id', 'title', 'capture_preference'])
            : collect();

        return Inertia::render('Projects/PathShow', [
            'project' => $project,
            'path' => $path,
            'userRole' => $userRole,
            'pages' => $pages,
            'profiles' => $projectProfiles,
            'testerProfiles' => $testerProfiles,
            'profileMatches' => $profileMatches,
            'profileTestStats' => $profileTestStats,
        ]);
    }

    public function workspace(
        Request $request,
        Project $project,
        TestPath $path,
        TestProfileMatcher $matcher,
    ): Response|RedirectResponse {
        $user = $request->user();
        $userRole = $this->projectRole($request, $project);
        $this->ensurePathBelongsToProject($path, $project);

        if (! in_array($userRole, ['ADMIN', 'TESTER'], true)) {
            abort(403, 'Only project admins and testers can run tests on a path.');
        }

        $pages = $path->pages()->get();
        if ($pages->isEmpty()) {
            return redirect()->route('projects.paths.show', [$project, $path])
                ->withErrors(['error' => 'Add at least one page to this testing path before opening it.']);
        }

        $testProfileId = $request->integer('test_profile_id');
        $projectProfile = TestProfile::where('project_id', $project->id)->find($testProfileId);
        if (! $projectProfile) {
            return redirect()->route('projects.paths.show', [$project, $path])
                ->withErrors(['test_profile_id' => 'Choose a valid project test profile before opening this path.']);
        }

        $testerProfileId = $request->integer('tester_profile_id') ?: null;
        $testerProfile = null;
        if ($testerProfileId !== null) {
            $testerProfile = TesterProfile::where('user_id', $user->id)->find($testerProfileId);
        }

        if ($userRole === 'TESTER' || $testerProfile !== null) {
            if (! $testerProfile) {
                return redirect()->route('projects.paths.show', [$project, $path])
                    ->withErrors(['tester_profile_id' => 'Select one of your matching device profiles before opening this path.']);
            }

            $mismatches = $matcher->mismatchReasons($projectProfile, $testerProfile);
            if ($mismatches !== []) {
                return redirect()->route('projects.paths.show', [$project, $path])
                    ->withErrors(['tester_profile_id' => implode(' ', $mismatches)]);
            }
        }

        $requestedPageId = $request->integer('page_id') ?: null;
        $currentPage = $requestedPageId ? $pages->firstWhere('id', $requestedPageId) : $pages->first();
        if (! $currentPage) {
            $currentPage = $pages->first();
        }
        $currentPage->load('sections');

        $pageIds = $pages->pluck('id')->values()->all();
        $currentIndex = array_search($currentPage->id, $pageIds, true);
        if ($currentIndex === false) {
            $currentIndex = 0;
        }

        $previousPageId = $currentIndex > 0 ? $pageIds[$currentIndex - 1] : null;
        $nextPageId = $currentIndex < count($pageIds) - 1 ? $pageIds[$currentIndex + 1] : null;

        $pageSubmissions = TestSubmission::with(['section:id,title', 'attachments'])
            ->where('project_id', $project->id)
            ->where('test_path_id', $path->id)
            ->where('test_profile_id', $projectProfile->id)
            ->where('page_id', $currentPage->id)
            ->where('user_id', $user->id)
            ->latest('submitted_at')
            ->get()
            ->each(function (TestSubmission $submission): void {
                $submission->attachments->each(function (TestSubmissionAttachment $attachment): void {
                    $attachment->setAttribute('url', route('test-submissions.attachments.show', $attachment->id));
                });
            });

        $submittedPageIds = TestSubmission::query()
            ->where('project_id', $project->id)
            ->where('test_path_id', $path->id)
            ->where('test_profile_id', $projectProfile->id)
            ->where('user_id', $user->id)
            ->distinct()
            ->pluck('page_id')
            ->values()
            ->all();

        $projectProfile->makeVisible('test_credentials');

        return Inertia::render('Projects/PathWorkspace', [
            'project' => $project,
            'path' => $path,
            'userRole' => $userRole,
            'projectProfile' => $projectProfile,
            'testerProfile' => $testerProfile,
            'pages' => $pages->map(fn (Page $p): array => [
                'id' => $p->id,
                'title' => $p->title,
                'capture_preference' => $p->capture_preference,
            ])->values(),
            'submittedPageIds' => $submittedPageIds,
            'currentPage' => $currentPage,
            'submissions' => $pageSubmissions,
            'submissionLimits' => [
                'max_attachments' => (int) config('platform.test_submissions.max_attachments'),
                'max_attachment_size_mb' => (int) (config('platform.test_submissions.max_attachment_size_kb') / 1024),
                'chunk_size_bytes' => (int) config('platform.test_submissions.chunk_size_bytes'),
            ],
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

    public function store(Request $request, Project $project): RedirectResponse
    {
        $this->projectEditor($request, $project);

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255', Rule::unique('test_paths')->where('project_id', $project->id)],
        ]);

        $path = TestPath::create([
            'project_id' => $project->id,
            'name' => $validated['name'],
        ]);

        $orgManagerIds = $project->organization_id !== null
            ? OrganizationMember::query()
                ->where('organization_id', $project->organization_id)
                ->whereIn('role', ['ADMIN', 'PROJECT_MANAGER'])
                ->pluck('user_id')
            : collect();

        $recipientIds = ProjectMember::query()
            ->where('project_id', $project->id)
            ->pluck('user_id')
            ->merge($orgManagerIds)
            ->unique()
            ->reject(fn (int $userId): bool => $userId === $request->user()->id)
            ->values();

        (new NewTestingPathAdded(
            $request->user()->name,
            $path->name,
            $project->name,
            route('projects.paths.show', [$project, $path]),
        ))->sendToMany($recipientIds);

        return redirect()->back()->with('success', 'Testing path created.');
    }

    public function update(Request $request, Project $project, TestPath $path): RedirectResponse
    {
        $this->projectEditor($request, $project);
        $this->ensurePathBelongsToProject($path, $project);

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255', Rule::unique('test_paths')->where('project_id', $project->id)->ignore($path->id)],
        ]);

        $path->update($validated);

        return redirect()->back()->with('success', 'Testing path updated.');
    }

    public function destroy(Request $request, Project $project, TestPath $path): RedirectResponse
    {
        $this->projectEditor($request, $project);
        $this->ensurePathBelongsToProject($path, $project);
        $path->delete();

        return redirect()->route('projects.paths.index', $project)->with('success', 'Testing path deleted.');
    }

    public function attachPage(Request $request, Project $project, TestPath $path): RedirectResponse
    {
        $this->projectEditor($request, $project);
        $this->ensurePathBelongsToProject($path, $project);

        if ($request->has('page_ids')) {
            $validated = $request->validate([
                'page_ids' => ['required', 'array', 'min:1', 'max:100'],
                'page_ids.*' => ['required', 'integer', 'distinct', Rule::exists('pages', 'id')->where('project_id', $project->id)],
            ]);

            $addedCount = DB::transaction(function () use ($path, $validated): int {
                $existingIds = $path->pages()->pluck('pages.id')->flip()->all();
                $maxOrder = (int) ($path->pages()->max('test_path_pages.display_order') ?? 0);
                $added = 0;

                foreach ($validated['page_ids'] as $pageId) {
                    $id = (int) $pageId;
                    if (isset($existingIds[$id])) {
                        continue;
                    }
                    $maxOrder++;
                    $path->pages()->attach($id, ['display_order' => $maxOrder]);
                    $added++;
                }

                return $added;
            });

            if ($addedCount === 0) {
                return redirect()->back()->withErrors(['page_id' => 'All selected pages are already in this path.']);
            }

            return redirect()->back()->with('success', $addedCount === 1 ? 'Page added to path.' : "{$addedCount} pages added to path.");
        }

        $validated = $request->validate([
            'page_id' => ['required', 'integer', Rule::exists('pages', 'id')->where('project_id', $project->id)],
        ]);

        $page = Page::findOrFail($validated['page_id']);

        if ($path->pages()->where('pages.id', $page->id)->exists()) {
            return redirect()->back()->withErrors(['page_id' => 'This page is already in the selected path.']);
        }

        $maxOrder = $path->pages()->max('test_path_pages.display_order') ?? 0;
        $path->pages()->attach($page->id, ['display_order' => $maxOrder + 1]);

        return redirect()->back()->with('success', 'Page added to path.');
    }

    public function detachPage(Request $request, Project $project, TestPath $path, Page $page): RedirectResponse
    {
        $this->projectEditor($request, $project);
        $this->ensurePathBelongsToProject($path, $project);

        if ($page->project_id !== $project->id) {
            abort(404);
        }

        $path->pages()->detach($page->id);

        return redirect()->back()->with('success', 'Page removed from path.');
    }

    public function reorderPages(Request $request, Project $project, TestPath $path): RedirectResponse
    {
        $this->projectEditor($request, $project);
        $this->ensurePathBelongsToProject($path, $project);

        $validated = $request->validate([
            'orders' => ['required', 'array', 'min:1'],
            'orders.*.id' => ['required', 'integer'],
        ]);

        $currentIds = $path->pages()->pluck('pages.id')->sort()->values()->all();
        $requestedIds = collect($validated['orders'])->pluck('id')->sort()->values()->all();

        if ($currentIds !== $requestedIds) {
            return redirect()->back()->withErrors(['orders' => 'The page order must include each page in this path exactly once.']);
        }

        DB::transaction(function () use ($path, $validated): void {
            $temporaryOrder = (int) ($path->pages()->max('test_path_pages.display_order') ?? 0)
                + count($validated['orders']) + 1;

            foreach ($validated['orders'] as $index => $item) {
                $path->pages()->updateExistingPivot($item['id'], ['display_order' => $temporaryOrder + $index]);
            }

            foreach ($validated['orders'] as $index => $item) {
                $path->pages()->updateExistingPivot($item['id'], ['display_order' => $index + 1]);
            }
        });

        return redirect()->back()->with('success', 'Path sequence updated.');
    }

    private function projectRole(Request $request, Project $project): string
    {
        $role = $project->effectiveRoleFor($request->user());
        if ($role === null) {
            abort(404);
        }

        return $role;
    }

    private function projectEditor(Request $request, Project $project): string
    {
        $role = $this->projectRole($request, $project);

        if (! in_array($role, ['ADMIN', 'DEVELOPER'], true)) {
            abort(403, 'Only project admins and developers can edit testing paths.');
        }

        return $role;
    }

    private function ensurePathBelongsToProject(TestPath $path, Project $project): void
    {
        if ($path->project_id !== $project->id) {
            abort(404);
        }
    }
}
