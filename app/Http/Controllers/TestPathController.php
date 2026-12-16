<?php

namespace App\Http\Controllers;

use App\Models\Page;
use App\Models\Project;
use App\Models\ProjectMember;
use App\Models\TestPath;
use App\Models\TestProfile;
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
        $this->projectMember($request, $project);

        return Inertia::render('Projects/Paths', [
            'project' => $project,
            'userRole' => $this->projectMember($request, $project)->role,
            'paths' => TestPath::with('pages')
                ->where('project_id', $project->id)
                ->orderBy('id')
                ->get(),
            'pages' => $project->pages()->orderBy('display_order')->get(),
            'profiles' => TestProfile::where('project_id', $project->id)->orderBy('device_type')->get(),
        ]);
    }

    public function store(Request $request, Project $project): RedirectResponse
    {
        $this->projectEditor($request, $project);

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255', Rule::unique('test_paths')->where('project_id', $project->id)],
        ]);

        TestPath::create([
            'project_id' => $project->id,
            'name' => $validated['name'],
        ]);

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

        return redirect()->back()->with('success', 'Testing path deleted.');
    }

    public function attachPage(Request $request, Project $project, TestPath $path): RedirectResponse
    {
        $this->projectEditor($request, $project);
        $this->ensurePathBelongsToProject($path, $project);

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

    private function projectMember(Request $request, Project $project): ProjectMember
    {
        return ProjectMember::where('project_id', $project->id)
            ->where('user_id', $request->user()->id)
            ->firstOrFail();
    }

    private function projectEditor(Request $request, Project $project): ProjectMember
    {
        $member = $this->projectMember($request, $project);

        if (! in_array($member->role, ['ADMIN', 'DEVELOPER'], true)) {
            abort(403, 'Only project admins and developers can edit testing paths.');
        }

        return $member;
    }

    private function ensurePathBelongsToProject(TestPath $path, Project $project): void
    {
        if ($path->project_id !== $project->id) {
            abort(404);
        }
    }
}
