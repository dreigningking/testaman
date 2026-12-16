<?php

namespace App\Http\Controllers;

use App\Models\Project;
use App\Models\ProjectMember;
use App\Models\TestProfile;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class TestProfileController extends Controller
{
    public function projectIndex(Request $request, Project $project): Response
    {
        $member = ProjectMember::where('project_id', $project->id)
            ->where('user_id', $request->user()->id)
            ->firstOrFail();

        return Inertia::render('TestProfiles/Index', [
            'project' => $project,
            'userRole' => $member->role,
            'profiles' => TestProfile::with(['sessions' => function ($query) use ($request): void {
                $query->where('user_id', $request->user()->id)
                    ->with(['project', 'currentPage']);
            }])
                ->where('project_id', $project->id)
                ->latest()
                ->get()
                ->map(fn (TestProfile $profile) => $this->withLastSession($profile)),
        ]);
    }

    public function index(Request $request): Response
    {
        $profiles = TestProfile::with(['sessions' => function ($query) use ($request): void {
            $query->where('user_id', $request->user()->id)
                ->whereHas('project', fn ($projectQuery) => $projectQuery
                    ->whereNull('organization_id')
                    ->orWhereHas('organization.currentSubscription', fn ($subscriptionQuery) => $subscriptionQuery
                        ->where(fn ($periodQuery) => $periodQuery
                            ->whereNull('current_period_end')
                            ->orWhere('current_period_end', '>', now()))))
                ->with(['project', 'currentPage']);
        }])
            ->where('user_id', $request->user()->id)
            ->whereNull('project_id')
            ->latest()
            ->get()
            ->map(function ($profile) {
                $lastSession = $profile->sessions->sortByDesc('updated_at')->first();
                $profile->last_session = $lastSession ? [
                    'id' => $lastSession->id,
                    'project_name' => $lastSession->project->name ?? 'Unknown Project',
                    'current_page_title' => $lastSession->currentPage->title ?? 'First Page',
                    'status' => $lastSession->status,
                    'updated_at' => $lastSession->updated_at->diffForHumans(),
                ] : null;

                return $profile;
            });

        return Inertia::render('TestProfiles/Index', [
            'profiles' => $profiles,
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'device_type' => 'required|string|max:100',
            'operating_system' => 'required|string|max:100',
            'browser' => 'nullable|string|max:100',
            'language' => 'required|string|max:50',
            'currency' => 'required|string|max:50',
            'additional_information' => 'nullable|string',
        ]);

        TestProfile::create([
            'user_id' => $request->user()->id,
            'device_type' => $validated['device_type'],
            'operating_system' => $validated['operating_system'],
            'browser' => $validated['browser'] ?? null,
            'language' => $validated['language'],
            'currency' => $validated['currency'],
            'additional_information' => $validated['additional_information'] ?? null,
        ]);

        return redirect()->back()->with('success', 'Test profile created.');
    }

    public function storeForProject(Request $request, Project $project): RedirectResponse
    {
        $this->projectEditor($request, $project);

        $validated = $request->validate([
            'device_type' => 'required|string|max:100',
            'operating_system' => 'required|string|max:100',
            'browser' => 'nullable|string|max:100',
            'language' => 'required|string|max:50',
            'currency' => 'required|string|max:50',
            'additional_information' => 'nullable|string',
        ]);

        $project->testProfiles()->create([
            ...$validated,
            'user_id' => $request->user()->id,
        ]);

        return redirect()->back()->with('success', 'Project test profile created.');
    }

    public function update(Request $request, TestProfile $profile): RedirectResponse
    {
        if ($profile->user_id !== $request->user()->id || $profile->project_id !== null) {
            abort(403);
        }

        $validated = $request->validate([
            'device_type' => 'required|string|max:100',
            'operating_system' => 'required|string|max:100',
            'browser' => 'nullable|string|max:100',
            'language' => 'required|string|max:50',
            'currency' => 'required|string|max:50',
            'additional_information' => 'nullable|string',
        ]);

        $profile->update($validated);

        return redirect()->back()->with('success', 'Test profile updated.');
    }

    public function updateForProject(Request $request, Project $project, TestProfile $profile): RedirectResponse
    {
        $this->projectEditor($request, $project);
        $this->ensureProfileBelongsToProject($profile, $project);

        $validated = $request->validate([
            'device_type' => 'required|string|max:100',
            'operating_system' => 'required|string|max:100',
            'browser' => 'nullable|string|max:100',
            'language' => 'required|string|max:50',
            'currency' => 'required|string|max:50',
            'additional_information' => 'nullable|string',
        ]);

        $profile->update($validated);

        return redirect()->back()->with('success', 'Project test profile updated.');
    }

    public function destroy(Request $request, TestProfile $profile): RedirectResponse
    {
        if ($profile->user_id !== $request->user()->id || $profile->project_id !== null) {
            abort(403);
        }

        $profile->delete();

        return redirect()->back()->with('success', 'Test profile deleted.');
    }

    public function destroyForProject(Request $request, Project $project, TestProfile $profile): RedirectResponse
    {
        $this->projectEditor($request, $project);
        $this->ensureProfileBelongsToProject($profile, $project);
        $profile->delete();

        return redirect()->back()->with('success', 'Project test profile deleted.');
    }

    private function projectEditor(Request $request, Project $project): ProjectMember
    {
        $member = ProjectMember::where('project_id', $project->id)
            ->where('user_id', $request->user()->id)
            ->firstOrFail();

        if (! in_array($member->role, ['ADMIN', 'DEVELOPER'], true)) {
            abort(403, 'Only project admins and developers can manage test profiles.');
        }

        return $member;
    }

    private function ensureProfileBelongsToProject(TestProfile $profile, Project $project): void
    {
        if ($profile->project_id !== $project->id) {
            abort(404);
        }
    }

    private function withLastSession(TestProfile $profile): TestProfile
    {
        $lastSession = $profile->sessions->sortByDesc('updated_at')->first();
        $profile->last_session = $lastSession ? [
            'id' => $lastSession->id,
            'project_name' => $lastSession->project->name ?? 'Unknown Project',
            'current_page_title' => $lastSession->currentPage->title ?? 'First Page',
            'status' => $lastSession->status,
            'updated_at' => $lastSession->updated_at->diffForHumans(),
        ] : null;

        return $profile;
    }
}
