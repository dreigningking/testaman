<?php

namespace App\Http\Controllers;

use App\Mail\WorkspaceInvitationMail;
use App\Models\ActivityLog;
use App\Models\Invitation;
use App\Models\Notification;
use App\Models\Organization;
use App\Models\OrganizationMember;
use App\Models\Project;
use App\Models\ProjectMember;
use App\Models\ProjectTesterApplication;
use App\Models\User;
use App\Services\OrganizationSeatService;
use App\Services\SubscriptionExpiryService;
use App\Services\TestProfileMatcher;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;

class ProjectMemberController extends Controller
{
    public function index(Request $request, Project $project): Response
    {
        $currentUserRole = $this->projectRole($request, $project, false);

        $memberRelation = $currentUserRole === 'ADMIN' ? 'user:id,name,email,profile_image' : 'user:id,name,profile_image';
        $members = ProjectMember::with($memberRelation)
            ->where('project_id', $project->id)
            ->get();

        $invitations = $currentUserRole === 'ADMIN'
            ? Invitation::with('invitedBy')
                ->where('project_id', $project->id)
                ->where('status', 'PENDING')
                ->get()
            : collect();

        $applications = $currentUserRole === 'ADMIN'
            ? ProjectTesterApplication::with(['user:id,name,email', 'projectProfile', 'testerProfile'])
                ->where('project_id', $project->id)
                ->where('status', 'PENDING')
                ->latest()
                ->get()
            : collect();

        return Inertia::render('Projects/Members', [
            'project' => $project,
            'members' => $members,
            'invitations' => $invitations,
            'applications' => $applications,
            'userRole' => $currentUserRole,
        ]);
    }

    public function invite(
        Request $request,
        Project $project,
        OrganizationSeatService $seatService,
    ): RedirectResponse {
        $this->projectRole($request, $project, true);

        $validated = $request->validate([
            'email' => 'required|email|max:255',
            'role' => 'required|in:TESTER,DEVELOPER,ADMIN',
        ]);

        $email = mb_strtolower(trim($validated['email']));
        $existingMember = User::whereRaw('LOWER(email) = ?', [$email])->first();
        if ($existingMember && ProjectMember::where('project_id', $project->id)->where('user_id', $existingMember->id)->exists()) {
            return redirect()->back()->withErrors(['email' => 'This user is already a member of this project.']);
        }

        if (Invitation::where('project_id', $project->id)
            ->whereRaw('LOWER(email) = ?', [$email])
            ->where('status', 'PENDING')
            ->exists()) {
            return redirect()->back()->withErrors(['email' => 'A pending invitation already exists for this email.']);
        }

        $organization = $project->organization;
        if ($organization) {
            $organizationMembership = $existingMember
                ? OrganizationMember::where('organization_id', $organization->id)
                    ->where('user_id', $existingMember->id)
                    ->first()
                : null;

            if (! $organizationMembership && $seatService->isFull($organization)) {
                return redirect()->back()->withErrors([
                    'email' => 'The organization has no available member seats. Upgrade the organization plan to invite this person.',
                ]);
            }
        }

        $token = Str::random(32);
        $inviteResult = DB::transaction(function () use ($project, $request, $email, $validated, $token, $existingMember, $seatService): array {
            $lockedProject = Project::whereKey($project->id)->lockForUpdate()->firstOrFail();

            if (Invitation::where('project_id', $lockedProject->id)
                ->whereRaw('LOWER(email) = ?', [$email])
                ->where('status', 'PENDING')
                ->exists()) {
                return ['status' => 'duplicate', 'invitation' => null];
            }

            if ($lockedProject->organization_id !== null) {
                $organization = Organization::whereKey($lockedProject->organization_id)
                    ->lockForUpdate()
                    ->firstOrFail();
                $isOrganizationMember = $existingMember
                    && OrganizationMember::where('organization_id', $organization->id)
                        ->where('user_id', $existingMember->id)
                        ->exists();

                if (! $isOrganizationMember && $seatService->isFull($organization)) {
                    return ['status' => 'full', 'invitation' => null];
                }
            }

            $invitation = Invitation::create([
                'project_id' => $lockedProject->id,
                'email' => $email,
                'role' => $validated['role'],
                'invited_by_id' => $request->user()->id,
                'token' => $token,
                'status' => 'PENDING',
                'expires_at' => now()->addDays(7),
            ]);

            return ['status' => 'created', 'invitation' => $invitation];
        });

        if ($inviteResult['status'] === 'duplicate') {
            return redirect()->back()->withErrors(['email' => 'A pending invitation already exists for this email.']);
        }

        /** @var Invitation|null $invitation */
        $invitation = $inviteResult['invitation'];
        if (! $invitation) {
            return redirect()->back()->withErrors([
                'email' => 'The organization has no available member seats. Upgrade the organization plan to invite this person.',
            ]);
        }

        Mail::to($email)->send(new WorkspaceInvitationMail(
            $project->name,
            $invitation->role,
            route('project-invitations.show', $token),
        ));

        // Only notify verified accounts in-app to prevent unverified email squatting
        if ($existingMember && $existingMember->hasVerifiedEmail()) {
            Notification::create([
                'user_id' => $existingMember->id,
                'title' => 'Project Invitation',
                'message' => "You have been invited to join {$project->name} as a {$validated['role']}.",
                'link' => route('project-invitations.show', $token),
            ]);
        }

        ActivityLog::create([
            'project_id' => $project->id,
            'user_id' => $request->user()->id,
            'message' => "Invited {$validated['email']} as {$validated['role']}",
        ]);

        return redirect()->back()->with('success', 'Invitation sent successfully!');
    }

    public function destroyInvitation(
        Request $request,
        Project $project,
        Invitation $invitation,
    ): RedirectResponse {
        $this->projectRole($request, $project, true);
        $this->ensureInvitationBelongsToProject($invitation, $project);

        $revoked = DB::transaction(function () use ($request, $project, $invitation): bool {
            $lockedInvitation = Invitation::whereKey($invitation->id)
                ->lockForUpdate()
                ->firstOrFail();

            $this->ensureInvitationBelongsToProject($lockedInvitation, $project);

            if ($lockedInvitation->status !== 'PENDING') {
                return false;
            }

            $lockedInvitation->update([
                'status' => 'REVOKED',
                'revoked_by_id' => $request->user()->id,
                'revoked_at' => now(),
            ]);

            ActivityLog::create([
                'project_id' => $project->id,
                'user_id' => $request->user()->id,
                'message' => "Revoked the project invitation for {$lockedInvitation->email}",
            ]);

            return true;
        });

        if (! $revoked) {
            return redirect()->back()->withErrors([
                'invitation' => 'Only pending invitations can be revoked.',
            ]);
        }

        return redirect()->back()->with('success', 'Project invitation revoked.');
    }

    public function updateRole(Request $request, Project $project, ProjectMember $member): RedirectResponse
    {
        $this->projectRole($request, $project, true);
        $this->ensureMemberBelongsToProject($member, $project);

        $validated = $request->validate([
            'role' => 'required|in:ADMIN,TESTER,DEVELOPER',
        ]);

        $outcome = DB::transaction(function () use ($request, $project, $member, $validated): string {
            $lockedProject = Project::whereKey($project->id)->lockForUpdate()->firstOrFail();
            $lockedMember = ProjectMember::whereKey($member->id)->lockForUpdate()->firstOrFail();

            if ($lockedMember->user_id === $lockedProject->created_by_id && $validated['role'] !== 'ADMIN') {
                return 'creator';
            }

            if ($validated['role'] !== 'ADMIN' && $lockedProject->organization_id !== null) {
                $targetIsOrgManager = OrganizationMember::query()
                    ->where('organization_id', $lockedProject->organization_id)
                    ->where('user_id', $lockedMember->user_id)
                    ->whereIn('role', ['ADMIN', 'PROJECT_MANAGER'])
                    ->exists();

                $actorIsOrgAdmin = OrganizationMember::query()
                    ->where('organization_id', $lockedProject->organization_id)
                    ->where('user_id', $request->user()->id)
                    ->where('role', 'ADMIN')
                    ->exists();

                if ($targetIsOrgManager && ! $actorIsOrgAdmin) {
                    return 'org_manager';
                }
            }

            if ($lockedMember->role === 'ADMIN' && $validated['role'] !== 'ADMIN'
                && ProjectMember::where('project_id', $lockedProject->id)->where('role', 'ADMIN')->count() <= 1) {
                return 'last_admin';
            }

            $lockedMember->update(['role' => $validated['role']]);

            return 'updated';
        });

        if ($outcome === 'creator') {
            return redirect()->back()->withErrors(['role' => 'The project creator must remain a project admin.']);
        }

        if ($outcome === 'org_manager') {
            return redirect()->back()->withErrors(['role' => 'Only an organization admin can change the project role of an organization manager.']);
        }

        if ($outcome === 'last_admin') {
            return redirect()->back()->withErrors(['role' => 'A project must retain at least one admin.']);
        }

        ActivityLog::create([
            'project_id' => $project->id,
            'user_id' => $request->user()->id,
            'message' => "Updated role for {$member->user->name} to {$validated['role']}",
        ]);

        return redirect()->back()->with('success', 'Member role updated.');
    }

    public function destroy(Request $request, Project $project, ProjectMember $member): RedirectResponse
    {
        $this->projectRole($request, $project, true);
        $this->ensureMemberBelongsToProject($member, $project);

        $memberName = $member->user->name;

        $outcome = DB::transaction(function () use ($project, $member): string {
            $lockedProject = Project::whereKey($project->id)->lockForUpdate()->firstOrFail();
            $lockedMember = ProjectMember::whereKey($member->id)->lockForUpdate()->firstOrFail();

            if ($lockedMember->user_id === $lockedProject->created_by_id) {
                return 'creator';
            }

            if ($lockedMember->role === 'ADMIN'
                && ProjectMember::where('project_id', $lockedProject->id)->where('role', 'ADMIN')->count() <= 1) {
                return 'last_admin';
            }

            $lockedMember->delete();

            return 'deleted';
        });

        if ($outcome === 'creator') {
            return redirect()->back()->withErrors(['error' => 'Cannot remove the primary project creator.']);
        }

        if ($outcome === 'last_admin') {
            return redirect()->back()->withErrors(['error' => 'A project must retain at least one admin.']);
        }

        ActivityLog::create([
            'project_id' => $project->id,
            'user_id' => $request->user()->id,
            'message' => "Removed {$memberName} from project",
        ]);

        return redirect()->back()->with('success', 'Member removed.');
    }

    public function approveApplication(
        Request $request,
        Project $project,
        ProjectTesterApplication $application,
        OrganizationSeatService $seatService,
        SubscriptionExpiryService $expiryService,
        TestProfileMatcher $matcher,
    ): RedirectResponse {
        $this->projectRole($request, $project, true);

        if ($application->project_id !== $project->id) {
            abort(404);
        }

        $result = DB::transaction(function () use ($request, $project, $application, $seatService, $expiryService, $matcher): string {
            $lockedApplication = ProjectTesterApplication::with(['user', 'projectProfile', 'testerProfile'])
                ->whereKey($application->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($lockedApplication->project_id !== $project->id) {
                abort(404);
            }

            if ($lockedApplication->status !== 'PENDING') {
                return 'not_pending';
            }

            if (! $lockedApplication->projectProfile
                || ! $lockedApplication->testerProfile
                || ! $matcher->matches($lockedApplication->projectProfile, $lockedApplication->testerProfile)) {
                return 'profile_mismatch';
            }

            $organization = $project->organization_id !== null
                ? Organization::whereKey($project->organization_id)->lockForUpdate()->firstOrFail()
                : null;

            $existingOrgMember = false;
            if ($organization) {
                $expiryService->synchronizeOrganization($organization);
                $organization->unsetRelation('currentSubscription');

                if (! $organization->hasActiveSubscription()) {
                    return 'inactive';
                }

                $existingOrgMember = OrganizationMember::query()
                    ->where('organization_id', $organization->id)
                    ->where('user_id', $lockedApplication->user_id)
                    ->exists();

                if (! $existingOrgMember && $seatService->isFull($organization)) {
                    return 'full';
                }

                if (! $existingOrgMember) {
                    OrganizationMember::create([
                        'organization_id' => $organization->id,
                        'user_id' => $lockedApplication->user_id,
                        'role' => 'MEMBER',
                    ]);
                }
            }

            ProjectMember::firstOrCreate(
                [
                    'project_id' => $project->id,
                    'user_id' => $lockedApplication->user_id,
                ],
                [
                    'role' => 'TESTER',
                    'status' => 'ACTIVE',
                ],
            );

            $lockedApplication->update([
                'status' => 'APPROVED',
                'reviewed_by_id' => $request->user()->id,
                'reviewed_at' => now(),
            ]);

            if ($organization && ! $existingOrgMember && $seatService->isFull($organization)) {
                $seatService->invalidatePendingInvitations($organization);
            }

            Notification::create([
                'user_id' => $lockedApplication->user_id,
                'title' => 'Tester Application Approved',
                'message' => "Your application to test {$project->name} was approved.",
                'link' => route('projects.paths.index', $project->id),
            ]);

            ActivityLog::create([
                'project_id' => $project->id,
                'user_id' => $request->user()->id,
                'message' => "Approved tester application for {$lockedApplication->user->name}",
            ]);

            return 'approved';
        });

        if ($result === 'not_pending') {
            return redirect()->back()->withErrors(['application' => 'Only pending applications can be approved.']);
        }

        if ($result === 'profile_mismatch') {
            return redirect()->back()->withErrors([
                'application' => 'This tester’s device profile no longer matches the required project test profile.',
            ]);
        }

        if ($result === 'inactive') {
            return redirect()->back()->withErrors(['application' => 'This organization subscription is inactive.']);
        }

        if ($result === 'full') {
            return redirect()->back()->withErrors([
                'application' => 'The organization has no available member seats. Upgrade the plan before approving this applicant.',
            ]);
        }

        return redirect()->back()->with('success', 'Tester application approved.');
    }

    public function rejectApplication(
        Request $request,
        Project $project,
        ProjectTesterApplication $application,
    ): RedirectResponse {
        $this->projectRole($request, $project, true);

        if ($application->project_id !== $project->id) {
            abort(404);
        }

        $rejected = DB::transaction(function () use ($request, $project, $application): bool {
            $lockedApplication = ProjectTesterApplication::whereKey($application->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($lockedApplication->project_id !== $project->id) {
                abort(404);
            }

            if ($lockedApplication->status !== 'PENDING') {
                return false;
            }

            $lockedApplication->update([
                'status' => 'REJECTED',
                'reviewed_by_id' => $request->user()->id,
                'reviewed_at' => now(),
            ]);

            Notification::create([
                'user_id' => $lockedApplication->user_id,
                'title' => 'Tester Application Update',
                'message' => "Your application to test {$project->name} was not approved.",
                'link' => route('marketplace.index'),
            ]);

            return true;
        });

        if (! $rejected) {
            return redirect()->back()->withErrors(['application' => 'Only pending applications can be rejected.']);
        }

        return redirect()->back()->with('success', 'Tester application rejected.');
    }

    private function projectRole(Request $request, Project $project, bool $adminRequired): string
    {
        $role = $project->effectiveRoleFor($request->user());
        if ($role === null) {
            abort(404);
        }

        if ($adminRequired && $role !== 'ADMIN') {
            abort(403, 'Only project admins can manage project members.');
        }

        return $role;
    }

    private function ensureMemberBelongsToProject(ProjectMember $member, Project $project): void
    {
        if ($member->project_id !== $project->id) {
            abort(404);
        }
    }

    private function ensureInvitationBelongsToProject(Invitation $invitation, Project $project): void
    {
        if ($invitation->project_id !== $project->id) {
            abort(404);
        }
    }
}
