<?php

namespace App\Http\Controllers;

use App\Models\ActivityLog;
use App\Models\Page;
use App\Models\Project;
use App\Models\ProjectMember;
use App\Models\Section;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class PageController extends Controller
{
    public function index(Request $request, Project $project): Response
    {
        $pages = Page::with(['sections', 'issues'])
            ->where('project_id', $project->id)
            ->orderBy('display_order', 'asc')
            ->get()
            ->map(function ($page) {
                $page->issue_counts = [
                    'total' => $page->issues->count(),
                    'pending' => $page->issues->where('status', 'PENDING')->count(),
                    'assigned' => $page->issues->where('status', 'ASSIGNED')->count(),
                    'in_progress' => $page->issues->where('status', 'IN_PROGRESS')->count(),
                    'resolved' => $page->issues->where('status', 'RESOLVED')->count(),
                ];

                return $page;
            });

        $currentUserMember = ProjectMember::where('project_id', $project->id)
            ->where('user_id', $request->user()->id)
            ->firstOrFail();

        return Inertia::render('Projects/Pages', [
            'project' => $project,
            'pages' => $pages,
            'userRole' => $currentUserMember->role,
        ]);
    }

    public function store(Request $request, Project $project): RedirectResponse
    {
        $this->projectEditor($request, $project);

        $validated = $request->validate([
            'title' => 'required|string|max:255',
            'description' => 'nullable|string',
            'url' => 'nullable|url|max:255',
            'image' => 'nullable|string',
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

        return redirect()->back()->with('success', 'Page created successfully.');
    }

    public function update(Request $request, Project $project, Page $page): RedirectResponse
    {
        $this->projectEditor($request, $project);
        $this->ensurePageBelongsToProject($page, $project);

        $validated = $request->validate([
            'title' => 'required|string|max:255',
            'description' => 'nullable|string',
            'url' => 'nullable|url|max:255',
            'image' => 'nullable|string',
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
        $page->delete();

        ActivityLog::create([
            'project_id' => $project->id,
            'user_id' => $request->user()->id,
            'message' => "Deleted page: {$title}",
        ]);

        return redirect()->back()->with('success', 'Page deleted.');
    }

    private function projectEditor(Request $request, Project $project): ProjectMember
    {
        $member = ProjectMember::where('project_id', $project->id)
            ->where('user_id', $request->user()->id)
            ->firstOrFail();

        if (! in_array($member->role, ['ADMIN', 'DEVELOPER'], true)) {
            abort(403, 'Only project admins and developers can manage project pages.');
        }

        return $member;
    }

    private function ensurePageBelongsToProject(Page $page, Project $project): void
    {
        if ($page->project_id !== $project->id) {
            abort(404);
        }
    }
}
