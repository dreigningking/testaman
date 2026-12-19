<?php

namespace App\Http\Controllers;

use App\Models\Page;
use App\Models\Section;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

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

    public function bulkStore(Request $request, Page $page): RedirectResponse
    {
        $this->projectEditor($request, $page);

        $validated = $request->validate([
            'sections' => ['required', 'array', 'min:1', 'max:30'],
            'sections.*.title' => ['required', 'string', 'max:255'],
            'sections.*.description' => ['nullable', 'string', 'max:1000'],
            'sections.*.features' => ['nullable', 'string', 'max:2000'],
        ]);

        $createdCount = DB::transaction(function () use ($page, $validated): int {
            $existingTitles = Section::where('page_id', $page->id)
                ->pluck('title')
                ->map(fn (string $title): string => mb_strtolower(trim($title)))
                ->flip()
                ->all();

            $maxOrder = (int) (Section::where('page_id', $page->id)->max('display_order') ?? 0);
            $created = 0;

            foreach ($validated['sections'] as $item) {
                $title = trim($item['title']);
                $normalized = mb_strtolower($title);
                if ($title === '' || isset($existingTitles[$normalized])) {
                    continue;
                }

                $existingTitles[$normalized] = true;
                $maxOrder++;

                Section::create([
                    'page_id' => $page->id,
                    'title' => $title,
                    'description' => $item['description'] ?? null,
                    'features' => $item['features'] ?? null,
                    'display_order' => $maxOrder,
                ]);
                $created++;
            }

            return $created;
        });

        if ($createdCount === 0) {
            return redirect()->back()->with('status', 'All selected sections already exist on this page.');
        }

        return redirect()->back()->with('success', "Added {$createdCount} section(s) to {$page->title}.");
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

    private function projectEditor(Request $request, Page $page): string
    {
        $role = $page->project->effectiveRoleFor($request->user());
        if ($role === null) {
            abort(404);
        }

        if (! in_array($role, ['ADMIN', 'DEVELOPER'], true)) {
            abort(403, 'Only project admins and developers can manage page sections.');
        }

        return $role;
    }
}
