<?php

namespace App\Http\Controllers;

use App\Models\ActivityLog;
use App\Models\IssueAttachment;
use App\Models\Organization;
use App\Models\OrganizationMember;
use App\Models\Project;
use App\Models\ProjectMember;
use App\Models\TestSubmissionAttachment;
use App\Services\SubscriptionExpiryService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;

class ProjectController extends Controller
{
    public function index(Request $request, SubscriptionExpiryService $expiryService): Response
    {
        $user = $request->user();
        $organizationFilter = $request->integer('organization_id') ?: null;

        $orgMemberships = OrganizationMember::query()
            ->with([
                'organization' => fn ($query) => $query
                    ->withCount(['projects', 'members'])
                    ->with('currentSubscription.plan'),
            ])
            ->where('user_id', $user->id)
            ->whereIn('role', ['ADMIN', 'PROJECT_MANAGER'])
            ->get();

        $managedOrgIds = $orgMemberships->pluck('organization_id');

        $projectMemberships = ProjectMember::query()
            ->where('user_id', $user->id)
            ->get()
            ->keyBy('project_id');

        $projectsQuery = Project::query()
            ->with([
                'creator',
                'organization' => fn ($query) => $query
                    ->withCount(['projects', 'members'])
                    ->with('currentSubscription.plan'),
            ])
            ->where(function ($query) use ($projectMemberships, $managedOrgIds): void {
                $query->whereIn('id', $projectMemberships->keys())
                    ->orWhereIn('organization_id', $managedOrgIds);
            });

        if ($organizationFilter) {
            $projectsQuery->where('organization_id', $organizationFilter);
        }

        $projects = $projectsQuery
            ->get()
            ->filter(function (Project $project) use ($expiryService): bool {
                $organization = $project->organization;
                if (! $organization) {
                    return true;
                }

                $subscription = $organization->currentSubscription;
                if ($subscription && $subscription->provider !== 'free' && $subscription->current_period_end?->isPast()) {
                    $expiryService->synchronizeOrganization($organization);
                    $organization->unsetRelation('currentSubscription');
                }

                return $organization->hasActiveSubscription();
            })
            ->map(function (Project $project) use ($projectMemberships): Project {
                $project->user_role = $projectMemberships->get($project->id)?->role ?? 'ADMIN';

                return $project;
            })
            ->values();

        return Inertia::render('Projects/Index', [
            'projects' => $projects,
            'organizations' => $orgMemberships
                ->filter(function (OrganizationMember $membership) use ($expiryService): bool {
                    $organization = $membership->organization;
                    $subscription = $organization->currentSubscription;
                    if ($subscription && $subscription->provider !== 'free' && $subscription->current_period_end?->isPast()) {
                        $expiryService->synchronizeOrganization($organization);
                        $organization->unsetRelation('currentSubscription');
                    }

                    return $organization->hasActiveSubscription();
                })
                ->map(fn (OrganizationMember $membership): array => [
                    'id' => $membership->organization->id,
                    'name' => $membership->organization->name,
                ])
                ->values(),
            'currentOrganizationId' => $organizationFilter,
        ]);
    }

    public function store(Request $request, SubscriptionExpiryService $expiryService): RedirectResponse
    {
        $validated = $request->validate([
            'organization_id' => 'required|exists:organizations,id',
            'name' => 'required|string|max:255',
            'description' => 'nullable|string',
            'url' => 'nullable|url:http,https|max:2048',
            'image' => 'nullable|url:http,https|max:2048',
            'is_open_to_testers' => 'sometimes|boolean',
            'auto_approve_testers' => 'sometimes|boolean',
        ]);
        $isOpenToTesters = (bool) ($validated['is_open_to_testers'] ?? false);
        $autoApproveTesters = $isOpenToTesters && (bool) ($validated['auto_approve_testers'] ?? false);

        $organization = Organization::findOrFail($validated['organization_id']);
        $membership = OrganizationMember::where('organization_id', $organization->id)
            ->where('user_id', $request->user()->id)
            ->first();

        if (! $membership || ! in_array($membership->role, ['ADMIN', 'PROJECT_MANAGER'], true)) {
            abort(403, 'Only organization admins and project managers can create projects.');
        }

        $result = DB::transaction(function () use ($organization, $request, $validated, $isOpenToTesters, $autoApproveTesters, $expiryService): string|Project {
            $lockedOrganization = Organization::whereKey($organization->id)->lockForUpdate()->firstOrFail();
            $membership = OrganizationMember::where('organization_id', $lockedOrganization->id)
                ->where('user_id', $request->user()->id)
                ->firstOrFail();

            if (! in_array($membership->role, ['ADMIN', 'PROJECT_MANAGER'], true)) {
                abort(403, 'Only organization admins and project managers can create projects.');
            }

            $expiryService->synchronizeOrganization($lockedOrganization);
            $lockedOrganization->unsetRelation('currentSubscription');

            if (! $lockedOrganization->hasActiveSubscription()) {
                return 'inactive';
            }

            $subscription = $lockedOrganization->currentSubscription()->with('plan')->first();
            if (! $subscription || $lockedOrganization->projects()->count() >= $subscription->plan->project_limit) {
                return 'limit';
            }

            $project = Project::create([
                'organization_id' => $lockedOrganization->id,
                'project_code' => 'PRJ-'.Str::upper(Str::uuid()),
                'name' => $validated['name'],
                'description' => $validated['description'] ?? null,
                'url' => $validated['url'] ?? null,
                'image' => $validated['image'] ?? null,
                'is_open_to_testers' => $isOpenToTesters,
                'auto_approve_testers' => $autoApproveTesters,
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

        return redirect()->route('projects.show', $project)->with('success', 'Project created successfully!');
    }

    public function show(Request $request, Project $project): Response
    {
        $user = $request->user();
        $userRole = $project->effectiveRoleFor($user);
        if ($userRole === null) {
            abort(404);
        }

        $isReviewer = in_array($userRole, ['ADMIN', 'DEVELOPER'], true);

        $project->load(['creator:id,name']);

        $memberCounts = ProjectMember::query()
            ->where('project_id', $project->id)
            ->selectRaw('role, COUNT(*) as aggregate')
            ->groupBy('role')
            ->pluck('aggregate', 'role');

        $issueCounts = $isReviewer
            ? $project->issues()
                ->selectRaw('status, COUNT(*) as aggregate')
                ->groupBy('status')
                ->pluck('aggregate', 'status')
            : collect();

        $stats = [
            'total_testers' => (int) ($memberCounts['TESTER'] ?? 0),
            'total_developers' => (int) ($memberCounts['DEVELOPER'] ?? 0),
            'total_pages' => $project->pages()->count(),
            'total_sessions' => $userRole === 'TESTER'
                ? $project->testSessions()->where('user_id', $user->id)->count()
                : $project->testSessions()->count(),
            'total_submissions' => $userRole === 'TESTER'
                ? $project->testSubmissions()->where('user_id', $user->id)->count()
                : $project->testSubmissions()->count(),
            'total_issues' => $isReviewer ? (int) $issueCounts->sum() : 0,
            'pending_issues' => $isReviewer ? (int) ($issueCounts['PENDING'] ?? 0) : 0,
            'assigned_issues' => $isReviewer ? (int) ($issueCounts['ASSIGNED'] ?? 0) : 0,
            'in_progress_issues' => $isReviewer ? (int) ($issueCounts['IN_PROGRESS'] ?? 0) : 0,
            'resolved_issues' => $isReviewer ? (int) ($issueCounts['RESOLVED'] ?? 0) : 0,
            'reopened_issues' => $isReviewer ? (int) ($issueCounts['REOPENED'] ?? 0) : 0,
        ];

        $recentActivitiesQuery = ActivityLog::with('user:id,name')
            ->where('project_id', $project->id)
            ->latest();

        if ($userRole === 'TESTER') {
            $recentActivitiesQuery->where('user_id', $user->id);
        }

        $recentActivities = $recentActivitiesQuery->take(10)->get();

        $projectMemberships = ProjectMember::where('user_id', $user->id)->get()->keyBy('project_id');
        $managedOrgIds = OrganizationMember::where('user_id', $user->id)
            ->whereIn('role', ['ADMIN', 'PROJECT_MANAGER'])
            ->pluck('organization_id');

        $allUserProjects = Project::query()
            ->with([
                'organization' => fn ($query) => $query
                    ->withCount(['projects', 'members'])
                    ->with('currentSubscription.plan'),
            ])
            ->where(function ($query) use ($projectMemberships, $managedOrgIds): void {
                $query->whereIn('id', $projectMemberships->keys())
                    ->orWhereIn('organization_id', $managedOrgIds);
            })
            ->get()
            ->filter(fn (Project $item): bool => $item->organization?->hasActiveSubscription() ?? true)
            ->map(fn (Project $item): array => [
                'id' => $item->id,
                'slug' => $item->slug,
                'name' => $item->name,
                'role' => $projectMemberships->get($item->id)?->role ?? 'ADMIN',
            ])
            ->values();

        return Inertia::render('Projects/Show', [
            'project' => $project,
            'userRole' => $userRole,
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
            'url' => 'nullable|url:http,https|max:2048',
            'image' => 'nullable|url:http,https|max:2048',
            'is_open_to_testers' => 'sometimes|boolean',
            'auto_approve_testers' => 'sometimes|boolean',
        ]);

        if (array_key_exists('is_open_to_testers', $validated)) {
            $validated['is_open_to_testers'] = (bool) $validated['is_open_to_testers'];
            if (! $validated['is_open_to_testers']) {
                $validated['auto_approve_testers'] = false;
            }
        }

        if (array_key_exists('auto_approve_testers', $validated)) {
            $openFlag = $validated['is_open_to_testers'] ?? $project->is_open_to_testers;
            $validated['auto_approve_testers'] = $openFlag && (bool) $validated['auto_approve_testers'];
        }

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
        $isRecoveryMode = $organization?->isInSubscriptionRecovery() ?? false;
        $isOrganizationAdmin = $organization !== null && OrganizationMember::query()
            ->where('organization_id', $organization->id)
            ->where('user_id', $request->user()->id)
            ->where('role', 'ADMIN')
            ->exists();

        if (! $isRecoveryMode || ! $isOrganizationAdmin) {
            $this->authorizeProjectAdmin($request, $project);
        }

        DB::transaction(function () use ($project): void {
            $submissionPaths = TestSubmissionAttachment::query()
                ->whereHas('submission', fn ($query) => $query->where('project_id', $project->id))
                ->pluck('file_path')
                ->all();

            $issuePaths = IssueAttachment::query()
                ->whereHas('issue', fn ($query) => $query->where('project_id', $project->id))
                ->pluck('file_url')
                ->all();

            $paths = array_values(array_filter([...$submissionPaths, ...$issuePaths]));

            $project->delete();

            if ($paths !== []) {
                DB::afterCommit(function () use ($paths): void {
                    Storage::disk('local')->delete($paths);
                });
            }
        });

        if ($isRecoveryMode && $organization) {
            return redirect()
                ->route('organizations.subscription.show', $organization->id)
                ->with('success', 'Project removed. Review the organization’s remaining usage.');
        }

        return redirect()->route('projects.index')->with('success', 'Project deleted successfully.');
    }

    private function authorizeProjectAdmin(Request $request, Project $project): void
    {
        if ($project->effectiveRoleFor($request->user()) !== 'ADMIN') {
            abort(403, 'Only project admins can manage project settings.');
        }
    }
}
