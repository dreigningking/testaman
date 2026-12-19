<?php

namespace App\Http\Controllers;

use App\Models\OrganizationMember;
use App\Models\Project;
use App\Models\ProjectMember;
use App\Models\TestSubmission;
use App\Services\SubscriptionExpiryService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class DashboardController extends Controller
{
    public function index(Request $request, SubscriptionExpiryService $expiryService): Response
    {
        $user = $request->user();

        $orgMemberships = OrganizationMember::query()
            ->where('user_id', $user->id)
            ->with([
                'organization' => fn (BelongsTo $query) => $query
                    ->withCount(['projects', 'members'])
                    ->with('currentSubscription.plan'),
            ])
            ->latest('updated_at')
            ->get();

        $orgMemberships->each(function (OrganizationMember $membership) use ($expiryService): void {
            $subscription = $membership->organization->currentSubscription;
            if ($subscription && $subscription->provider !== 'free' && $subscription->current_period_end?->isPast()) {
                $expiryService->synchronizeOrganization($membership->organization);
                $membership->organization->unsetRelation('currentSubscription');
            }
        });

        $organizations = $orgMemberships
            ->take(5)
            ->map(fn (OrganizationMember $membership): array => [
                'id' => $membership->organization->id,
                'name' => $membership->organization->name,
                'logo' => $membership->organization->logo,
                'role' => $membership->role,
                'projects_count' => $membership->organization->projects_count,
                'members_count' => $membership->organization->members_count,
                'has_active_subscription' => $membership->organization->hasActiveSubscription(),
            ])
            ->values();

        $managedOrgIds = $orgMemberships
            ->whereIn('role', ['ADMIN', 'PROJECT_MANAGER'])
            ->pluck('organization_id');

        $projectMemberships = ProjectMember::query()
            ->where('user_id', $user->id)
            ->get()
            ->keyBy('project_id');

        $projects = Project::query()
            ->where(function (Builder $query) use ($projectMemberships, $managedOrgIds): void {
                $query->whereIn('id', $projectMemberships->keys())
                    ->orWhereIn('organization_id', $managedOrgIds);
            })
            ->with([
                'organization' => fn (BelongsTo $query) => $query
                    ->withCount(['projects', 'members'])
                    ->with('currentSubscription.plan'),
            ])
            ->latest('updated_at')
            ->get()
            ->filter(fn (Project $project): bool => $project->organization?->hasActiveSubscription() ?? true)
            ->take(5)
            ->map(fn (Project $project): array => [
                'id' => $project->id,
                'slug' => $project->slug,
                'name' => $project->name,
                'url' => $project->url,
                'organization' => $project->organization?->name,
                'role' => $projectMemberships->get($project->id)?->role ?? 'ADMIN',
            ])
            ->values();

        $submissions = TestSubmission::query()
            ->where(function (Builder $query) use ($user, $managedOrgIds): void {
                $query->whereHas('project.members', fn (Builder $members) => $members->where('user_id', $user->id))
                    ->orWhereHas('project', fn (Builder $projects) => $projects->whereIn('organization_id', $managedOrgIds));
            })
            ->where(function (Builder $query) use ($user, $managedOrgIds): void {
                $query->where('user_id', $user->id)
                    ->orWhereHas('project.members', fn (Builder $members) => $members
                        ->where('user_id', $user->id)
                        ->whereIn('role', ['ADMIN', 'DEVELOPER']))
                    ->orWhere(function (Builder $orgManagedQuery) use ($user, $managedOrgIds): void {
                        $orgManagedQuery->whereHas('project', fn (Builder $projects) => $projects->whereIn('organization_id', $managedOrgIds))
                            ->whereDoesntHave('project.members', fn (Builder $members) => $members->where('user_id', $user->id));
                    });
            })
            ->with([
                'project' => fn (BelongsTo $query) => $query
                    ->select('id', 'slug', 'name', 'organization_id')
                    ->with([
                        'organization' => fn (BelongsTo $orgQuery) => $orgQuery
                            ->withCount(['projects', 'members'])
                            ->with('currentSubscription.plan'),
                    ]),
                'user:id,name',
                'page:id,title',
            ])
            ->latest('submitted_at')
            ->orderByDesc('id')
            ->limit(20)
            ->get()
            ->filter(fn (TestSubmission $submission): bool => $submission->project?->organization?->hasActiveSubscription() ?? true)
            ->take(5)
            ->map(fn (TestSubmission $submission): array => [
                'id' => $submission->id,
                'user_id' => $submission->user_id,
                'project_id' => $submission->project_id,
                'project_slug' => $submission->project->slug,
                'project_name' => $submission->project->name,
                'page_title' => $submission->page->title,
                'tester_name' => $submission->user->name,
                'submitted_at' => $submission->submitted_at->toIso8601String(),
                'feedback' => $submission->feedback,
            ])
            ->values();

        return Inertia::render('Dashboard', [
            'organizations' => $organizations,
            'projects' => $projects,
            'submissions' => $submissions,
            'currentUserId' => $user->id,
        ]);
    }
}
