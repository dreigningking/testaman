<?php

namespace App\Http\Controllers;

use App\Models\ActivityLog;
use App\Models\IssueAttachment;
use App\Models\OrganizationMember;
use App\Models\Page;
use App\Models\Project;
use App\Models\ProjectMember;
use App\Models\Section;
use App\Models\TestSubmissionAttachment;
use App\Notifications\InAppDatabaseNotification;
use App\Notifications\NewProjectPageAdded;
use App\Notifications\ProjectPagesImported;
use App\Services\SitePageDiscoveryService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use InvalidArgumentException;

class PageController extends Controller
{
    public function index(Request $request, Project $project): Response
    {
        $userRole = $this->projectEditor($request, $project);

        $pages = Page::with('sections')
            ->withCount([
                'issues as total_issues_count',
                'issues as pending_issues_count' => fn ($query) => $query->where('status', 'PENDING'),
                'issues as assigned_issues_count' => fn ($query) => $query->where('status', 'ASSIGNED'),
                'issues as in_progress_issues_count' => fn ($query) => $query->where('status', 'IN_PROGRESS'),
                'issues as resolved_issues_count' => fn ($query) => $query->where('status', 'RESOLVED'),
            ])
            ->where('project_id', $project->id)
            ->orderBy('display_order', 'asc')
            ->get()
            ->map(function (Page $page): Page {
                $page->issue_counts = [
                    'total' => $page->total_issues_count,
                    'pending' => $page->pending_issues_count,
                    'assigned' => $page->assigned_issues_count,
                    'in_progress' => $page->in_progress_issues_count,
                    'resolved' => $page->resolved_issues_count,
                ];

                return $page;
            });

        return Inertia::render('Projects/Pages', [
            'project' => $project,
            'pages' => $pages,
            'userRole' => $userRole,
        ]);
    }

    public function discover(
        Request $request,
        Project $project,
        SitePageDiscoveryService $discoveryService,
    ): JsonResponse {
        $this->projectEditor($request, $project);

        $mode = $request->input('mode', 'crawl');

        try {
            if ($mode === 'urls') {
                $validated = $request->validate([
                    'urls' => ['required', 'array', 'min:1', 'max:100'],
                    'urls.*' => ['required', 'string', 'max:2048'],
                    'fetch_metadata' => ['sometimes', 'boolean'],
                ]);

                $pages = $discoveryService->inspectUrls(
                    $project,
                    $validated['urls'],
                    (bool) ($validated['fetch_metadata'] ?? true),
                );

                return response()->json([
                    'crawl_id' => null,
                    'pages' => $pages,
                    'total_scanned' => count($pages),
                    'max_pages' => 100,
                    'remaining_queued' => 0,
                    'has_more' => false,
                ]);
            }

            if ($request->filled('crawl_id')) {
                $validated = $request->validate([
                    'crawl_id' => ['required', 'string', 'max:64'],
                    'batch_size' => ['sometimes', 'integer', 'min:5', 'max:30'],
                ]);

                $result = $discoveryService->continueScan(
                    $request->user()->id,
                    $project,
                    $validated['crawl_id'],
                    isset($validated['batch_size']) ? (int) $validated['batch_size'] : null,
                );

                return response()->json($result);
            }

            $validated = $request->validate([
                'url' => ['required', 'string', 'max:2048'],
                'batch_size' => ['sometimes', 'integer', 'min:5', 'max:30'],
                'max_pages' => ['sometimes', 'integer', 'min:10', 'max:100'],
            ]);

            $result = $discoveryService->startScan(
                $request->user()->id,
                $project,
                $validated['url'],
                (int) ($validated['batch_size'] ?? 25),
                (int) ($validated['max_pages'] ?? 100),
            );

            return response()->json($result);
        } catch (InvalidArgumentException $exception) {
            return response()->json([
                'message' => $exception->getMessage(),
                'errors' => ['url' => [$exception->getMessage()]],
            ], 422);
        }
    }

    public function bulkImport(
        Request $request,
        Project $project,
        SitePageDiscoveryService $discoveryService,
    ): RedirectResponse {
        $this->projectEditor($request, $project);

        $validated = $request->validate([
            'capture_preference' => ['required', 'in:video,screenshots'],
            'pages' => ['required', 'array', 'min:1', 'max:100'],
            'pages.*.title' => ['required', 'string', 'max:255'],
            'pages.*.url' => ['nullable', 'url:http,https', 'max:2048'],
            'pages.*.description' => ['nullable', 'string', 'max:2000'],
            'pages.*.image' => ['nullable', 'url:http,https', 'max:2048'],
            'pages.*.features' => ['nullable', 'string', 'max:2000'],
            'pages.*.instructions' => ['nullable', 'string', 'max:5000'],
            'pages.*.suggested_sections' => ['nullable', 'array', 'max:30'],
            'pages.*.suggested_sections.*.title' => ['required', 'string', 'max:255'],
            'pages.*.suggested_sections.*.description' => ['nullable', 'string', 'max:1000'],
        ]);

        $createdCount = DB::transaction(function () use ($project, $validated, $discoveryService): int {
            $existingNormalized = [];
            foreach ($project->pages()->whereNotNull('url')->pluck('url') as $existingUrl) {
                $normalized = $discoveryService->normalizeUrl((string) $existingUrl);
                if ($normalized !== null) {
                    $existingNormalized[$normalized] = true;
                }
            }

            $maxOrder = (int) (Page::where('project_id', $project->id)->max('display_order') ?? 0);
            $created = 0;

            foreach ($validated['pages'] as $item) {
                $url = $item['url'] ?? null;
                if (is_string($url) && $url !== '') {
                    $normalized = $discoveryService->normalizeUrl($url);
                    if ($normalized !== null) {
                        if (isset($existingNormalized[$normalized])) {
                            continue;
                        }
                        $existingNormalized[$normalized] = true;
                        $url = $normalized;
                    }
                }

                $suggested = [];
                foreach ($item['suggested_sections'] ?? [] as $sec) {
                    $secTitle = trim((string) ($sec['title'] ?? ''));
                    if ($secTitle !== '') {
                        $suggested[] = [
                            'title' => $secTitle,
                            'description' => isset($sec['description']) && trim((string) $sec['description']) !== ''
                                ? trim((string) $sec['description'])
                                : null,
                        ];
                    }
                }

                $maxOrder++;
                Page::create([
                    'project_id' => $project->id,
                    'title' => trim($item['title']),
                    'url' => $url ?: null,
                    'description' => $item['description'] ?? null,
                    'image' => $item['image'] ?? null,
                    'features' => $item['features'] ?? null,
                    'instructions' => $item['instructions'] ?? null,
                    'suggested_sections' => $suggested !== [] ? $suggested : null,
                    'capture_preference' => $validated['capture_preference'],
                    'display_order' => $maxOrder,
                ]);
                $created++;
            }

            return $created;
        });

        if ($createdCount === 0) {
            return redirect()->back()->with('status', 'All selected pages were already present in this project.');
        }

        ActivityLog::create([
            'project_id' => $project->id,
            'user_id' => $request->user()->id,
            'message' => "Imported {$createdCount} page(s) into project",
        ]);

        $this->notifyProjectMembers(
            $project,
            $request->user()->id,
            new ProjectPagesImported(
                $request->user()->name,
                $createdCount,
                $project->name,
                route('projects.paths.index', $project),
            ),
        );

        return redirect()->back()->with('success', "Imported {$createdCount} page(s) successfully.");
    }

    public function store(Request $request, Project $project): RedirectResponse
    {
        $this->projectEditor($request, $project);

        $validated = $request->validate([
            'title' => 'required|string|max:255',
            'description' => 'nullable|string',
            'url' => 'nullable|url:http,https|max:2048',
            'image' => 'nullable|url:http,https|max:2048',
            'instructions' => 'nullable|string',
            'features' => 'nullable|string',
            'capture_preference' => 'required|in:video,screenshots',
        ]);

        $maxOrder = Page::where('project_id', $project->id)->max('display_order') ?? 0;

        $page = Page::create([
            'project_id' => $project->id,
            'title' => $validated['title'],
            'description' => $validated['description'] ?? null,
            'url' => $validated['url'] ?? null,
            'image' => $validated['image'] ?? null,
            'instructions' => $validated['instructions'] ?? null,
            'features' => $validated['features'] ?? null,
            'capture_preference' => $validated['capture_preference'],
            'display_order' => $maxOrder + 1,
        ]);

        ActivityLog::create([
            'project_id' => $project->id,
            'user_id' => $request->user()->id,
            'message' => "Created page: {$page->title}",
        ]);

        $this->notifyProjectMembers(
            $project,
            $request->user()->id,
            new NewProjectPageAdded(
                $request->user()->name,
                $page->title,
                $project->name,
                route('projects.pages.index', $project),
            ),
        );

        return redirect()->back()->with('success', 'Page created successfully.');
    }

    public function update(Request $request, Project $project, Page $page): RedirectResponse
    {
        $this->projectEditor($request, $project);
        $this->ensurePageBelongsToProject($page, $project);

        $validated = $request->validate([
            'title' => 'required|string|max:255',
            'description' => 'nullable|string',
            'url' => 'nullable|url:http,https|max:2048',
            'image' => 'nullable|url:http,https|max:2048',
            'instructions' => 'nullable|string',
            'features' => 'nullable|string',
            'capture_preference' => 'required|in:video,screenshots',
        ]);

        $page->update($validated);

        ActivityLog::create([
            'project_id' => $project->id,
            'user_id' => $request->user()->id,
            'message' => "Updated page: {$page->title}",
        ]);

        return redirect()->back()->with('success', 'Page updated.');
    }

    public function reorder(Request $request, Project $project): RedirectResponse
    {
        $this->projectEditor($request, $project);

        $validated = $request->validate([
            'orders' => 'required|array',
            'orders.*.id' => ['required', 'integer', Rule::exists('pages', 'id')->where('project_id', $project->id)],
            'orders.*.display_order' => 'required|integer|min:1',
        ]);

        foreach ($validated['orders'] as $item) {
            Page::where('id', $item['id'])
                ->where('project_id', $project->id)
                ->update(['display_order' => $item['display_order']]);
        }

        return redirect()->back()->with('success', 'Page display order updated.');
    }

    public function duplicate(Request $request, Project $project, Page $page): RedirectResponse
    {
        $this->projectEditor($request, $project);
        $this->ensurePageBelongsToProject($page, $project);

        DB::transaction(function () use ($page, $project): void {
            $maxOrder = Page::where('project_id', $project->id)->max('display_order') ?? 0;
            $copy = Page::create([
                'project_id' => $project->id,
                'title' => $page->title.' (Copy)',
                'description' => $page->description,
                'url' => $page->url,
                'image' => $page->image,
                'instructions' => $page->instructions,
                'features' => $page->features,
                'capture_preference' => $page->capture_preference ?? 'video',
                'display_order' => $maxOrder + 1,
            ]);

            foreach ($page->sections as $section) {
                Section::create([
                    'page_id' => $copy->id,
                    'title' => $section->title,
                    'description' => $section->description,
                    'features' => $section->features,
                    'display_order' => $section->display_order,
                ]);
            }
        });

        return redirect()->back()->with('success', 'Page and its sections duplicated.');
    }

    public function destroy(Request $request, Project $project, Page $page): RedirectResponse
    {
        $this->projectEditor($request, $project);
        $this->ensurePageBelongsToProject($page, $project);

        $title = $page->title;

        DB::transaction(function () use ($page, $project, $request, $title): void {
            $submissionPaths = TestSubmissionAttachment::query()
                ->whereHas('submission', fn ($query) => $query->where('page_id', $page->id))
                ->pluck('file_path')
                ->all();

            $issuePaths = IssueAttachment::query()
                ->whereHas('issue', fn ($query) => $query->where('page_id', $page->id))
                ->pluck('file_url')
                ->all();

            $paths = array_values(array_filter([...$submissionPaths, ...$issuePaths]));

            $page->delete();

            ActivityLog::create([
                'project_id' => $project->id,
                'user_id' => $request->user()->id,
                'message' => "Deleted page: {$title}",
            ]);

            if ($paths !== []) {
                DB::afterCommit(function () use ($paths): void {
                    Storage::disk('local')->delete($paths);
                });
            }
        });

        return redirect()->back()->with('success', 'Page deleted.');
    }

    private function projectEditor(Request $request, Project $project): string
    {
        $role = $project->effectiveRoleFor($request->user());
        if ($role === null) {
            abort(404);
        }

        if (! in_array($role, ['ADMIN', 'DEVELOPER'], true)) {
            abort(403, 'Only project admins and developers can manage project pages.');
        }

        return $role;
    }

    private function notifyProjectMembers(
        Project $project,
        int $actorId,
        InAppDatabaseNotification $notification,
    ): void {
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
            ->reject(fn (int $userId): bool => $userId === $actorId)
            ->values();

        $notification->sendToMany($recipientIds);
    }

    private function ensurePageBelongsToProject(Page $page, Project $project): void
    {
        if ($page->project_id !== $project->id) {
            abort(404);
        }
    }
}
