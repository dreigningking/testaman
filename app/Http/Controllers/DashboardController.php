<?php

namespace App\Http\Controllers;

use App\Models\OrganizationMember;
use App\Models\ProjectMember;
use App\Models\TestSubmission;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class DashboardController extends Controller
{
    public function index(Request $request): Response
    {
        $user = $request->user();

        $organizations = OrganizationMember::query()
            ->where('user_id', $user->id)
            ->with(['organization' => fn (BelongsTo $query) => $query->withCount(['projects', 'members'])])
            ->latest('updated_at')
            ->limit(5)
            ->get()
            ->map(fn (OrganizationMember $membership): array => [
                'id' => $membership->organization->id,
                'name' => $membership->organization->name,
                'role' => $membership->role,
                'projects_count' => $membership->organization->projects_count,
                'members_count' => $membership->organization->members_count,
            ]);

        $projects = ProjectMember::query()
            ->where('user_id', $user->id)
            ->whereHas('project', fn (Builder $query) => $query
                ->whereNull('organization_id')
                ->orWhereHas('organization.currentSubscription', fn (Builder $subscriptionQuery) => $subscriptionQuery
                    ->where(fn (Builder $periodQuery) => $periodQuery
                        ->whereNull('current_period_end')
                        ->orWhere('current_period_end', '>', now()))))
            ->with([
                'project:id,organization_id,name,url',
                'project.organization:id,name',
            ])
            ->latest('updated_at')
            ->limit(5)
            ->get()
            ->map(fn (ProjectMember $membership): array => [
                'id' => $membership->project->id,
                'name' => $membership->project->name,
                'url' => $membership->project->url,
                'organization' => $membership->project->organization?->name,
                'role' => $membership->role,
            ]);

        $submissions = TestSubmission::query()
            ->whereHas('project', fn (Builder $query) => $query
                ->whereNull('organization_id')
                ->orWhereHas('organization.currentSubscription', fn (Builder $subscriptionQuery) => $subscriptionQuery
                    ->where(fn (Builder $periodQuery) => $periodQuery
                        ->whereNull('current_period_end')
                        ->orWhere('current_period_end', '>', now()))))
            ->whereHas('project.members', fn (Builder $query) => $query->where('user_id', $user->id))
            ->where(function (Builder $query) use ($user): void {
                $query->where('user_id', $user->id)
                    ->orWhereHas('project.members', fn (Builder $members) => $members
                        ->where('user_id', $user->id)
                        ->whereIn('role', ['ADMIN', 'DEVELOPER']));
            })
            ->with([
                'project:id,name',
                'user:id,name',
                'page:id,title',
            ])
            ->latest('submitted_at')
            ->orderByDesc('id')
            ->limit(5)
            ->get()
            ->map(fn (TestSubmission $submission): array => [
                'id' => $submission->id,
                'user_id' => $submission->user_id,
                'project_id' => $submission->project_id,
                'project_name' => $submission->project->name,
                'page_title' => $submission->page->title,
                'tester_name' => $submission->user->name,
                'submitted_at' => $submission->submitted_at->toIso8601String(),
                'feedback' => $submission->feedback,
            ]);

        return Inertia::render('Dashboard', [
            'organizations' => $organizations,
            'projects' => $projects,
            'submissions' => $submissions,
            'currentUserId' => $user->id,
        ]);
    }
}
