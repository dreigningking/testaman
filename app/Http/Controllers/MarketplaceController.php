<?php

namespace App\Http\Controllers;

use App\Models\ActivityLog;
use App\Models\Notification;
use App\Models\Organization;
use App\Models\OrganizationMember;
use App\Models\Project;
use App\Models\ProjectMember;
use App\Models\ProjectTesterApplication;
use App\Models\TesterProfile;
use App\Models\TestProfile;
use App\Services\OrganizationSeatService;
use App\Services\SubscriptionExpiryService;
use App\Services\TestProfileMatcher;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class MarketplaceController extends Controller
{
    public function index(
        Request $request,
        TestProfileMatcher $matcher,
        OrganizationSeatService $seatService,
        SubscriptionExpiryService $expiryService,
    ): Response {
        $user = $request->user();

        $testerProfiles = TesterProfile::query()
            ->where('user_id', $user->id)
            ->latest()
            ->get();

        $joinedProjectIds = ProjectMember::query()
            ->where('user_id', $user->id)
            ->pluck('project_id');

        $userOrgIds = OrganizationMember::query()
            ->where('user_id', $user->id)
            ->pluck('organization_id');

        $managedOrgIds = OrganizationMember::query()
            ->where('user_id', $user->id)
            ->whereIn('role', ['ADMIN', 'PROJECT_MANAGER'])
            ->pluck('organization_id');

        $applications = ProjectTesterApplication::query()
            ->with([
                'project:id,name,organization_id',
                'project.organization:id,name',
                'projectProfile',
                'testerProfile',
            ])
            ->where('user_id', $user->id)
            ->latest()
            ->get()
            ->each(function (ProjectTesterApplication $app) use ($joinedProjectIds): void {
                $app->setAttribute('has_project_access', $joinedProjectIds->contains($app->project_id));
            });

        $pendingProjectIds = $applications
            ->where('status', 'PENDING')
            ->pluck('project_id')
            ->all();

        $matchingProjects = collect();

        if ($testerProfiles->isNotEmpty()) {
            $openProjects = Project::query()
                ->where('is_open_to_testers', true)
                ->whereNotNull('organization_id')
                ->whereNotIn('id', $joinedProjectIds)
                ->whereNotIn('organization_id', $managedOrgIds)
                ->whereHas('testProfiles')
                ->with([
                    'organization' => fn ($query) => $query
                        ->withCount(['projects', 'members'])
                        ->with('currentSubscription.plan'),
                    'testProfiles',
                ])
                ->withCount(['testPaths', 'pages'])
                ->latest()
                ->get();

            $matchingProjects = $openProjects
                ->filter(function (Project $project) use ($seatService, $expiryService, $userOrgIds): bool {
                    $organization = $project->organization;
                    if (! $organization) {
                        return false;
                    }

                    $subscription = $organization->currentSubscription;
                    if ($subscription && $subscription->provider !== 'free' && $subscription->current_period_end?->isPast()) {
                        $expiryService->synchronizeOrganization($organization);
                        $organization->unsetRelation('currentSubscription');
                    }

                    if (! $organization->hasActiveSubscription()) {
                        return false;
                    }

                    return $userOrgIds->contains($organization->id) || ! $seatService->isFull($organization);
                })
                ->map(function (Project $project) use ($matcher, $testerProfiles, $pendingProjectIds): ?array {
                    $profileMatches = $matcher->matchProjectProfiles($project->testProfiles, $testerProfiles);
                    if ($profileMatches === []) {
                        return null;
                    }

                    return [
                        'id' => $project->id,
                        'name' => $project->name,
                        'description' => $project->description,
                        'url' => $project->url,
                        'auto_approve_testers' => $project->auto_approve_testers,
                        'test_paths_count' => $project->test_paths_count,
                        'pages_count' => $project->pages_count,
                        'organization' => [
                            'id' => $project->organization->id,
                            'name' => $project->organization->name,
                            'logo' => $project->organization->logo,
                        ],
                        'has_pending_application' => in_array($project->id, $pendingProjectIds, true),
                        'matches' => array_map(fn (array $match): array => [
                            'project_profile' => $match['project_profile'],
                            'matching_tester_profiles' => $match['matching_tester_profiles'],
                        ], $profileMatches),
                    ];
                })
                ->filter()
                ->values();
        }

        return Inertia::render('Marketplace/Index', [
            'projects' => $matchingProjects,
            'testerProfiles' => $testerProfiles,
            'applications' => $applications,
        ]);
    }

    public function apply(
        Request $request,
        Project $project,
        TestProfileMatcher $matcher,
        OrganizationSeatService $seatService,
        SubscriptionExpiryService $expiryService,
    ): RedirectResponse {
        $user = $request->user();

        if (! $project->is_open_to_testers || $project->organization_id === null) {
            return redirect()->back()->withErrors([
                'application' => 'This project is not accepting tester applications.',
            ]);
        }

        if ($project->effectiveRoleFor($user) !== null) {
            return redirect()->back()->withErrors([
                'application' => 'You already have access to this project.',
            ]);
        }

        $validated = $request->validate([
            'test_profile_id' => [
                'required',
                'integer',
                Rule::exists('test_profiles', 'id')->where('project_id', $project->id),
            ],
            'tester_profile_id' => [
                'required',
                'integer',
                Rule::exists('tester_profiles', 'id')
                    ->where('user_id', $user->id),
            ],
            'message' => ['nullable', 'string', 'max:1000'],
        ]);

        $projectProfile = TestProfile::where('project_id', $project->id)
            ->findOrFail($validated['test_profile_id']);
        $testerProfile = TesterProfile::where('user_id', $user->id)
            ->findOrFail($validated['tester_profile_id']);

        $mismatches = $matcher->mismatchReasons($projectProfile, $testerProfile);
        if ($mismatches !== []) {
            return redirect()->back()->withErrors([
                'tester_profile_id' => implode(' ', $mismatches),
            ]);
        }

        $outcome = DB::transaction(function () use ($project, $user, $projectProfile, $testerProfile, $validated, $seatService, $expiryService): string {
            $lockedProject = Project::whereKey($project->id)->lockForUpdate()->firstOrFail();
            if (! $lockedProject->is_open_to_testers || $lockedProject->organization_id === null) {
                return 'closed';
            }

            if ($lockedProject->effectiveRoleFor($user) !== null) {
                return 'already_member';
            }

            $lockedOrganization = Organization::whereKey($lockedProject->organization_id)
                ->lockForUpdate()
                ->firstOrFail();

            $expiryService->synchronizeOrganization($lockedOrganization);
            $lockedOrganization->unsetRelation('currentSubscription');

            if (! $lockedOrganization->hasActiveSubscription()) {
                return 'inactive';
            }

            $existingPending = ProjectTesterApplication::query()
                ->where('project_id', $project->id)
                ->where('user_id', $user->id)
                ->where('status', 'PENDING')
                ->exists();

            if ($existingPending) {
                return 'duplicate';
            }

            $existingOrgMember = OrganizationMember::query()
                ->where('organization_id', $lockedOrganization->id)
                ->where('user_id', $user->id)
                ->exists();

            if (! $existingOrgMember && $seatService->isFull($lockedOrganization)) {
                return 'full';
            }

            if ($project->auto_approve_testers) {
                if (! $existingOrgMember) {
                    OrganizationMember::create([
                        'organization_id' => $lockedOrganization->id,
                        'user_id' => $user->id,
                        'role' => 'MEMBER',
                    ]);
                }

                ProjectMember::firstOrCreate(
                    [
                        'project_id' => $project->id,
                        'user_id' => $user->id,
                    ],
                    [
                        'role' => 'TESTER',
                        'status' => 'ACTIVE',
                    ],
                );

                ProjectTesterApplication::create([
                    'project_id' => $project->id,
                    'user_id' => $user->id,
                    'test_profile_id' => $projectProfile->id,
                    'tester_profile_id' => $testerProfile->id,
                    'message' => $validated['message'] ?? null,
                    'status' => 'APPROVED',
                    'reviewed_at' => now(),
                ]);

                if (! $existingOrgMember && $seatService->isFull($lockedOrganization)) {
                    $seatService->invalidatePendingInvitations($lockedOrganization);
                }

                ActivityLog::create([
                    'project_id' => $project->id,
                    'user_id' => $user->id,
                    'message' => "{$user->name} joined as a TESTER via auto-approved application",
                ]);

                $this->notifyProjectManagers(
                    $project,
                    $user->id,
                    'New Crowd Tester Joined',
                    "{$user->name} applied and was auto-approved as a tester on {$project->name}.",
                    route('projects.members.index', $project->id),
                );

                return 'approved';
            }

            ProjectTesterApplication::create([
                'project_id' => $project->id,
                'user_id' => $user->id,
                'test_profile_id' => $projectProfile->id,
                'tester_profile_id' => $testerProfile->id,
                'message' => $validated['message'] ?? null,
                'status' => 'PENDING',
            ]);

            $this->notifyProjectManagers(
                $project,
                $user->id,
                'New Tester Application',
                "{$user->name} applied to test {$project->name}.",
                route('projects.members.index', $project->id),
            );

            return 'pending';
        });

        if ($outcome === 'closed') {
            return redirect()->back()->withErrors([
                'application' => 'This project is not accepting tester applications.',
            ]);
        }

        if ($outcome === 'already_member') {
            return redirect()->back()->withErrors([
                'application' => 'You already have access to this project.',
            ]);
        }

        if ($outcome === 'inactive') {
            return redirect()->back()->withErrors([
                'application' => 'This organization subscription is inactive.',
            ]);
        }

        if ($outcome === 'full') {
            return redirect()->back()->withErrors([
                'application' => 'This organization has no available member seats.',
            ]);
        }

        if ($outcome === 'duplicate') {
            return redirect()->back()->withErrors([
                'application' => 'You already have a pending application for this project.',
            ]);
        }

        if ($outcome === 'approved') {
            return redirect()->route('projects.paths.index', $project->id)
                ->with('success', "You've been approved to test {$project->name}! Pick a path to begin.");
        }

        return redirect()->back()->with('success', 'Your application to test has been submitted.');
    }

    public function withdraw(Request $request, ProjectTesterApplication $application): RedirectResponse
    {
        if ($application->user_id !== $request->user()->id) {
            abort(403);
        }

        $withdrawn = DB::transaction(function () use ($application): bool {
            $lockedApplication = ProjectTesterApplication::whereKey($application->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($lockedApplication->status !== 'PENDING') {
                return false;
            }

            $lockedApplication->update(['status' => 'WITHDRAWN']);

            return true;
        });

        if (! $withdrawn) {
            return redirect()->back()->withErrors([
                'application' => 'Only pending applications can be withdrawn.',
            ]);
        }

        return redirect()->back()->with('success', 'Application withdrawn.');
    }

    private function notifyProjectManagers(
        Project $project,
        int $actorId,
        string $title,
        string $message,
        string $link,
    ): void {
        $projectAdminIds = ProjectMember::query()
            ->where('project_id', $project->id)
            ->where('role', 'ADMIN')
            ->pluck('user_id');

        $orgManagerIds = $project->organization_id !== null
            ? OrganizationMember::query()
                ->where('organization_id', $project->organization_id)
                ->whereIn('role', ['ADMIN', 'PROJECT_MANAGER'])
                ->pluck('user_id')
            : collect();

        $recipientIds = $projectAdminIds
            ->merge($orgManagerIds)
            ->unique()
            ->reject(fn (int $id): bool => $id === $actorId);

        $now = now();
        $rows = $recipientIds->map(fn (int $userId): array => [
            'user_id' => $userId,
            'title' => $title,
            'message' => $message,
            'is_read' => false,
            'link' => $link,
            'created_at' => $now,
            'updated_at' => $now,
        ])->values()->all();

        if ($rows !== []) {
            Notification::insert($rows);
        }
    }
}
