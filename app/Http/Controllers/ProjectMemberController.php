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
use App\Models\User;
use App\Services\OrganizationSeatService;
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
        $currentUserMember = $this->projectAdminOrMember($request, $project, false);

        $members = ProjectMember::with('user')
            ->where('project_id', $project->id)
            ->get();

        $invitations = $currentUserMember->role === 'ADMIN'
            ? Invitation::with('invitedBy')
                ->where('project_id', $project->id)
                ->where('status', 'PENDING')
                ->get()
            : collect();

        return Inertia::render('Projects/Members', [
            'project' => $project,
            'members' => $members,
            'invitations' => $invitations,
            'userRole' => $currentUserMember->role,
        ]);
    }

    public function invite(
        Request $request,
        Project $project,
        OrganizationSeatService $seatService,
    ): RedirectResponse {
        $this->projectAdminOrMember($request, $project, true);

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
        $invitation = DB::transaction(function () use ($project, $request, $email, $validated, $token, $existingMember, $seatService): ?Invitation {
            if ($project->organization) {
                $organization = Organization::whereKey($project->organization_id)
                    ->lockForUpdate()
                    ->firstOrFail();
                $isOrganizationMember = $existingMember
                    && OrganizationMember::where('organization_id', $organization->id)
                        ->where('user_id', $existingMember->id)
                        ->exists();

                if (! $isOrganizationMember && $seatService->isFull($organization)) {
                    return null;
                }
            }

            return Invitation::create([
                'project_id' => $project->id,
                'email' => $email,
                'role' => $validated['role'],
                'invited_by_id' => $request->user()->id,
                'token' => $token,
                'status' => 'PENDING',
                'expires_at' => now()->addDays(7),
            ]);
        });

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

        // If user exists, create direct notification
        if ($existingMember) {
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
        $this->projectAdminOrMember($request, $project, true);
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
        $this->projectAdminOrMember($request, $project, true);
        $this->ensureMemberBelongsToProject($member, $project);

        $validated = $request->validate([
            'role' => 'required|in:ADMIN,TESTER,DEVELOPER',
        ]);

        if ($member->role === 'ADMIN' && $validated['role'] !== 'ADMIN'
            && ProjectMember::where('project_id', $project->id)->where('role', 'ADMIN')->count() <= 1) {
            return redirect()->back()->withErrors(['role' => 'A project must retain at least one admin.']);
        }

        $member->update(['role' => $validated['role']]);

        ActivityLog::create([
            'project_id' => $project->id,
            'user_id' => $request->user()->id,
            'message' => "Updated role for {$member->user->name} to {$validated['role']}",
        ]);

        return redirect()->back()->with('success', 'Member role updated.');
    }

    public function destroy(Request $request, Project $project, ProjectMember $member): RedirectResponse
    {
        $this->projectAdminOrMember($request, $project, true);
        $this->ensureMemberBelongsToProject($member, $project);

        if ($member->user_id === $project->created_by_id) {
            return redirect()->back()->withErrors(['error' => 'Cannot remove the primary project creator.']);
        }

        if ($member->role === 'ADMIN'
            && ProjectMember::where('project_id', $project->id)->where('role', 'ADMIN')->count() <= 1) {
            return redirect()->back()->withErrors(['error' => 'A project must retain at least one admin.']);
        }

        $member->delete();

        ActivityLog::create([
            'project_id' => $project->id,
            'user_id' => $request->user()->id,
            'message' => "Removed {$member->user->name} from project",
        ]);

        return redirect()->back()->with('success', 'Member removed.');
    }

    private function projectAdminOrMember(Request $request, Project $project, bool $adminRequired): ProjectMember
    {
        $member = ProjectMember::where('project_id', $project->id)
            ->where('user_id', $request->user()->id)
            ->firstOrFail();

        if ($adminRequired && $member->role !== 'ADMIN') {
            abort(403, 'Only project admins can manage project members.');
        }

        return $member;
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
