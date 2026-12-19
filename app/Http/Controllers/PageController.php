<?php

namespace App\Http\Controllers;

use App\Models\ActivityLog;
use App\Models\IssueAttachment;
use App\Models\Notification;
use App\Models\OrganizationMember;
use App\Models\Page;
use App\Models\Project;
use App\Models\ProjectMember;
use App\Models\Section;
use App\Models\TestSubmissionAttachment;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class PageController extends Controller
{
    public function index(Request $request, Project $project): Response
    {
        $userRole = $project->effectiveRoleFor($request->user());
        if ($userRole === null) {
            abort(404);
        }

        $isReviewer = in_array($userRole, ['ADMIN', 'DEVELOPER'], true);

        $pagesQuery = Page::with('sections')
            ->where('project_id', $project->id)
            ->orderBy('display_order', 'asc');

        if ($isReviewer) {
            $pagesQuery->withCount([
                'issues as total_issues_count',
                'issues as pending_issues_count' => fn ($query) => $query->where('status', 'PENDING'),
                'issues as assigned_issues_count' => fn ($query) => $query->where('status', 'ASSIGNED'),
                'issues as in_progress_issues_count' => fn ($query) => $query->where('status', 'IN_PROGRESS'),
                'issues as resolved_issues_count' => fn ($query) => $query->where('status', 'RESOLVED'),
            ]);
        }

        $pages = $pagesQuery
            ->get()
            ->map(function (Page $page) use ($isReviewer): Page {
                if ($isReviewer) {
                    $page->issue_counts = [
                        'total' => $page->total_issues_count,
                        'pending' => $page->pending_issues_count,
                        'assigned' => $page->assigned_issues_count,
                        'in_progress' => $page->in_progress_issues_count,
                        'resolved' => $page->resolved_issues_count,
                    ];
                }

                return $page;
            });

        return Inertia::render('Projects/Pages', [
            'project' => $project,
            'pages' => $pages,
            'userRole' => $userRole,
        ]);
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
            'New Page Added',
            "{$request->user()->name} added page \"{$page->title}\" to {$project->name}.",
            route('projects.pages.index', $project->id),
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
        string $title,
        string $message,
        string $link,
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

        $now = now();
        $rows = $recipientIds->map(fn (int $userId): array => [
            'user_id' => $userId,
            'title' => $title,
            'message' => $message,
            'is_read' => false,
            'link' => $link,
            'created_at' => $now,
            'updated_at' => $now,
        ])->all();

        if ($rows !== []) {
            Notification::insert($rows);
        }
    }

    private function ensurePageBelongsToProject(Page $page, Project $project): void
    {
        if ($page->project_id !== $project->id) {
            abort(404);
        }
    }
}
