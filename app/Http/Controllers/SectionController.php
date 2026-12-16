<?php

namespace App\Http\Controllers;

use App\Models\Page;
use App\Models\ProjectMember;
use App\Models\Section;
use Illuminate\Support\Facades\DB;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class SectionController extends Controller
{
    public function store(Request $request, Page $page): RedirectResponse
    {
        $this->projectEditor($request, $page);

        $validated = $request->validate([
            'title' => 'required|string|max:255',
            'description' => 'nullable|string',
            'features' => 'nullable|string',
        ]);

        $maxOrder = Section::where('page_id', $page->id)->max('display_order') ?? 0;

        Section::create([
            'page_id' => $page->id,
            'title' => $validated['title'],
            'description' => $validated['description'] ?? null,
            'features' => $validated['features'] ?? null,
            'display_order' => $maxOrder + 1,
        ]);

        return redirect()->back()->with('success', 'Section created successfully.');
    }

    public function update(Request $request, Section $section): RedirectResponse
    {
        $this->projectEditor($request, $section->page);

        $validated = $request->validate([
            'title' => 'required|string|max:255',
            'description' => 'nullable|string',
            'features' => 'nullable|string',
        ]);

        $section->update($validated);

        return redirect()->back()->with('success', 'Section updated.');
    }

    public function duplicate(Request $request, Section $section): RedirectResponse
    {
        $this->projectEditor($request, $section->page);

        DB::transaction(function () use ($section): void {
            $maxOrder = Section::where('page_id', $section->page_id)->max('display_order') ?? 0;

            Section::create([
                'page_id' => $section->page_id,
                'title' => $section->title.' (Copy)',
                'description' => $section->description,
                'features' => $section->features,
                'display_order' => $maxOrder + 1,
            ]);
        });

        return redirect()->back()->with('success', 'Section duplicated.');
    }

    public function destroy(Request $request, Section $section): RedirectResponse
    {
        $this->projectEditor($request, $section->page);

        $section->delete();

        return redirect()->back()->with('success', 'Section deleted.');
    }

    private function projectEditor(Request $request, Page $page): ProjectMember
    {
        $member = ProjectMember::where('project_id', $page->project_id)
            ->where('user_id', $request->user()->id)
            ->firstOrFail();

        if (! in_array($member->role, ['ADMIN', 'DEVELOPER'], true)) {
            abort(403, 'Only project admins and developers can manage page sections.');
        }

        return $member;
    }
}
