<?php

namespace App\Http\Controllers;

use App\Models\ActivityLog;
use App\Models\Organization;
use App\Models\OrganizationMember;
use App\Models\Project;
use App\Models\ProjectMember;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;

class ProjectController extends Controller
{
    public function index(Request $request): Response
    {
        $user = $request->user();

        $membershipsQuery = ProjectMember::with(['project.creator', 'project.organization.currentSubscription.plan'])
            ->where('user_id', $user->id);

        if ($request->filled('organization_id')) {
            $membershipsQuery->whereHas('project', fn ($query) => $query->where('organization_id', $request->integer('organization_id')));
        }

        $memberships = $membershipsQuery->get();

        $projects = $memberships->filter(fn ($membership): bool => $membership->project->organization?->hasActiveSubscription() ?? true)
            ->map(function ($membership) {
                $project = $membership->project;
                $project->user_role = $membership->role;

                return $project;
            });

        return Inertia::render('Projects/Index', [
            'projects' => $projects,
            'organizations' => OrganizationMember::with('organization.currentSubscription.plan')
                ->where('user_id', $user->id)
                ->whereIn('role', ['ADMIN', 'PROJECT_MANAGER'])
                ->get()
                ->filter(fn (OrganizationMember $membership): bool => $membership->organization->hasActiveSubscription())
                ->map(fn (OrganizationMember $membership) => [
                    'id' => $membership->organization->id,
                    'name' => $membership->organization->name,
                ]),
            'currentOrganizationId' => $request->integer('organization_id') ?: null,
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'organization_id' => 'required|exists:organizations,id',
            'name' => 'required|string|max:255',
            'description' => 'nullable|string',
            'url' => 'nullable|url|max:255',
            'image' => 'nullable|string',
        ]);

        $organization = Organization::findOrFail($validated['organization_id']);
        $membership = OrganizationMember::where('organization_id', $organization->id)
            ->where('user_id', $request->user()->id)
            ->first();

        if (! $membership || ! in_array($membership->role, ['ADMIN', 'PROJECT_MANAGER'], true)) {
            abort(403, 'Only organization admins and project managers can create projects.');
        }

        $result = DB::transaction(function () use ($organization, $request, $validated): string|Project {
            $lockedOrganization = Organization::whereKey($organization->id)->lockForUpdate()->firstOrFail();
            $membership = OrganizationMember::where('organization_id', $lockedOrganization->id)
                ->where('user_id', $request->user()->id)
                ->firstOrFail();

            if (! in_array($membership->role, ['ADMIN', 'PROJECT_MANAGER'], true)) {
                abort(403, 'Only organization admins and project managers can create projects.');
            }

            $subscription = $lockedOrganization->currentSubscription()->with('plan')->first();
            if (! $subscription?->isEntitled()) {
                return 'inactive';
            }

            if ($lockedOrganization->projects()->count() >= $subscription->plan->project_limit) {
                return 'limit';
            }

            $project = Project::create([
                'organization_id' => $lockedOrganization->id,
                'project_code' => 'PRJ-'.Str::upper(Str::uuid()),
                'name' => $validated['name'],
                'description' => $validated['description'] ?? null,
                'url' => $validated['url'] ?? null,
                'image' => $validated['image'] ?? null,
                'created_by_id' => $request->user()->id,
            ]);

            ProjectMember::create([
                'project_id' => $project->id,
                'user_id' => $request->user()->id,
                'role' => 'ADMIN',
                'status' => 'ACTIVE',
            ]);

            ActivityLog::create([
                'project_id' => $project->id,
                'user_id' => $request->user()->id,
                'message' => 'Project created by '.$request->user()->name,
            ]);

            return $project;
        });

        if ($result === 'inactive') {
            return redirect()->route('organizations.subscription.show', $organization->id)
                ->with('error', 'This organization subscription is inactive. Renew it to create projects.');
        }

        if ($result === 'limit') {
            return redirect()->back()->withErrors([
                'organization_id' => 'This organization has reached its project limit. Upgrade the plan to create another project.',
            ]);
        }

        $project = $result;

        return redirect()->route('projects.show', $project->id)->with('success', 'Project created successfully!');
    }

    public function show(Request $request, Project $project): Response
    {
        $user = $request->user();
        $member = ProjectMember::where('project_id', $project->id)
            ->where('user_id', $user->id)
            ->firstOrFail();

        $project->load(['creator']);

        $stats = [
            'total_testers' => ProjectMember::where('project_id', $project->id)->where('role', 'TESTER')->count(),
            'total_developers' => ProjectMember::where('project_id', $project->id)->where('role', 'DEVELOPER')->count(),
            'total_pages' => $project->pages()->count(),
            'total_sessions' => $project->testSessions()->count(),
            'total_submissions' => $project->testSubmissions()->count(),
            'total_issues' => $project->issues()->count(),
            'pending_issues' => $project->issues()->where('status', 'PENDING')->count(),
            'assigned_issues' => $project->issues()->where('status', 'ASSIGNED')->count(),
            'in_progress_issues' => $project->issues()->where('status', 'IN_PROGRESS')->count(),
            'resolved_issues' => $project->issues()->where('status', 'RESOLVED')->count(),
            'reopened_issues' => $project->issues()->where('status', 'REOPENED')->count(),
        ];

        $recentActivities = ActivityLog::with('user')
            ->where('project_id', $project->id)
            ->latest()
            ->take(10)
            ->get();

        $allUserProjects = ProjectMember::with('project')
            ->where('user_id', $user->id)
            ->get()
            ->map(function ($m) {
                return [
                    'id' => $m->project->id,
                    'name' => $m->project->name,
                    'role' => $m->role,
                ];
            });

        return Inertia::render('Projects/Show', [
            'project' => $project,
            'userRole' => $member->role,
            'stats' => $stats,
            'recentActivities' => $recentActivities,
            'allProjects' => $allUserProjects,
        ]);
    }

    public function update(Request $request, Project $project): RedirectResponse
    {
        $this->authorizeProjectAdmin($request, $project);

        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'description' => 'nullable|string',
            'url' => 'nullable|url|max:255',
            'image' => 'nullable|string',
        ]);

        $project->update($validated);

        ActivityLog::create([
            'project_id' => $project->id,
            'user_id' => $request->user()->id,
            'message' => 'Project details updated by '.$request->user()->name,
        ]);

        return redirect()->back()->with('success', 'Project updated successfully!');
    }

    public function destroy(Request $request, Project $project): RedirectResponse
    {
        $organization = $project->organization;
        $isRecoveryMode = $organization->isInSubscriptionRecovery();
        $isOrganizationAdmin = OrganizationMember::query()
            ->where('organization_id', $organization->id)
            ->where('user_id', $request->user()->id)
            ->where('role', 'ADMIN')
            ->exists();

        if (! $isRecoveryMode || ! $isOrganizationAdmin) {
            $this->authorizeProjectAdmin($request, $project);
        }

        $project->delete();

        if ($isRecoveryMode) {
            return redirect()
                ->route('organizations.subscription.show', $organization->id)
                ->with('success', 'Project removed. Review the organization’s remaining usage.');
        }

        return redirect()->route('projects.index')->with('success', 'Project deleted successfully.');
    }

    private function authorizeProjectAdmin(Request $request, Project $project): void
    {
        $member = ProjectMember::where('project_id', $project->id)
            ->where('user_id', $request->user()->id)
            ->first();

        if (! $member || $member->role !== 'ADMIN') {
            abort(403, 'Only project admins can manage project settings.');
        }
    }
}
