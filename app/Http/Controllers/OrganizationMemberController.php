<?php

namespace App\Http\Controllers;

use App\Mail\WorkspaceInvitationMail;
use App\Models\Notification;
use App\Models\Organization;
use App\Models\OrganizationInvitation;
use App\Models\OrganizationMember;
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

class OrganizationMemberController extends Controller
{
    public function index(Request $request, Organization $organization): Response
    {
        $currentMembership = $this->organizationMember($request, $organization);

        return Inertia::render('Organizations/Members', [
            'organization' => $organization,
            'members' => $organization->members()->with('user')->orderBy('joined_at')->get(),
            'invitations' => $currentMembership->role === 'ADMIN'
                ? $organization->invitations()->with('invitedBy')->where('status', 'PENDING')->latest()->get()
                : [],
            'userRole' => $currentMembership->role,
            'recoveryMode' => $organization->isInSubscriptionRecovery(),
        ]);
    }

    public function invite(
        Request $request,
        Organization $organization,
        OrganizationSeatService $seatService,
    ): RedirectResponse {
        $this->organizationAdmin($request, $organization);

        $validated = $request->validate([
            'email' => ['required', 'email', 'max:255'],
            'role' => ['required', 'in:ADMIN,PROJECT_MANAGER,FINANCE_MANAGER,MEMBER'],
        ]);
        $email = mb_strtolower(trim($validated['email']));
        $user = User::whereRaw('LOWER(email) = ?', [$email])->first();

        if ($user && OrganizationMember::where('organization_id', $organization->id)->where('user_id', $user->id)->exists()) {
            return redirect()->back()->withErrors(['email' => 'This user is already an organization member.']);
        }

        if ($seatService->isFull($organization)) {
            return redirect()->back()->withErrors([
                'email' => 'The organization has no available member seats. Upgrade the organization plan to invite this person.',
            ]);
        }

        if ($organization->invitations()->whereRaw('LOWER(email) = ?', [$email])->where('status', 'PENDING')->exists()) {
            return redirect()->back()->withErrors(['email' => 'A pending invitation already exists for this email.']);
        }

        $token = Str::random(40);
        $invitation = DB::transaction(function () use ($organization, $request, $validated, $email, $token, $seatService): ?OrganizationInvitation {
            $lockedOrganization = Organization::whereKey($organization->id)->lockForUpdate()->firstOrFail();
            if ($seatService->isFull($lockedOrganization)) {
                return null;
            }

            return $lockedOrganization->invitations()->create([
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
            $organization->name,
            $invitation->role,
            route('organization-invitations.show', $token),
        ));

        if ($user) {
            Notification::create([
                'user_id' => $user->id,
                'title' => 'Organization Invitation',
                'message' => "You have been invited to join {$organization->name} as a {$invitation->role}.",
                'link' => route('organization-invitations.show', $token),
            ]);
        }

        return redirect()->back()->with('success', 'Organization invitation sent.');
    }

    public function destroyInvitation(
        Request $request,
        Organization $organization,
        OrganizationInvitation $invitation,
    ): RedirectResponse {
        $this->organizationAdmin($request, $organization);

        if ($invitation->organization_id !== $organization->id) {
            abort(404);
        }

        $revoked = DB::transaction(function () use ($request, $organization, $invitation): bool {
            $lockedInvitation = OrganizationInvitation::whereKey($invitation->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($lockedInvitation->organization_id !== $organization->id) {
                abort(404);
            }

            if ($lockedInvitation->status !== 'PENDING') {
                return false;
            }

            $lockedInvitation->update([
                'status' => 'REVOKED',
                'revoked_by_id' => $request->user()->id,
                'revoked_at' => now(),
            ]);

            return true;
        });

        if (! $revoked) {
            return redirect()->back()->withErrors([
                'invitation' => 'Only pending invitations can be revoked.',
            ]);
        }

        return redirect()->back()->with('success', 'Organization invitation revoked.');
    }

    public function updateRole(Request $request, Organization $organization, OrganizationMember $member): RedirectResponse
    {
        $this->organizationAdmin($request, $organization);
        $this->ensureMemberBelongsToOrganization($member, $organization);

        $validated = $request->validate([
            'role' => ['required', 'in:ADMIN,PROJECT_MANAGER,FINANCE_MANAGER,MEMBER'],
        ]);

        if ($member->user_id === $organization->created_by_id && $validated['role'] !== 'ADMIN') {
            return redirect()->back()->withErrors(['role' => 'The organization creator must remain an admin.']);
        }

        if ($member->role === 'ADMIN' && $validated['role'] !== 'ADMIN'
            && $organization->members()->where('role', 'ADMIN')->count() <= 1) {
            return redirect()->back()->withErrors(['role' => 'An organization must retain at least one admin.']);
        }

        $member->update(['role' => $validated['role']]);

        return redirect()->back()->with('success', 'Organization member role updated.');
    }

    public function destroy(Request $request, Organization $organization, OrganizationMember $member): RedirectResponse
    {
        $this->organizationAdmin($request, $organization);
        $this->ensureMemberBelongsToOrganization($member, $organization);

        if ($member->user_id === $organization->created_by_id) {
            return redirect()->back()->withErrors(['member' => 'The organization creator cannot be removed.']);
        }

        if ($member->role === 'ADMIN' && $organization->members()->where('role', 'ADMIN')->count() <= 1) {
            return redirect()->back()->withErrors(['member' => 'An organization must retain at least one admin.']);
        }

        $projectIds = $organization->projects()->pluck('id');
        $adminMemberships = ProjectMember::whereIn('project_id', $projectIds)
            ->where('user_id', $member->user_id)
            ->where('role', 'ADMIN')
            ->get();

        foreach ($adminMemberships as $adminMembership) {
            if (ProjectMember::where('project_id', $adminMembership->project_id)
                ->where('role', 'ADMIN')
                ->where('user_id', '!=', $member->user_id)
                ->doesntExist()) {
                return redirect()->back()->withErrors([
                    'member' => 'Assign another project admin before removing this member from the organization.',
                ]);
            }
        }

        DB::transaction(function () use ($member, $projectIds): void {
            $member->delete();
            ProjectMember::whereIn('project_id', $projectIds)
                ->where('user_id', $member->user_id)
                ->delete();
        });

        return redirect()->back()->with('success', 'Organization member removed.');
    }

    public function showInvitation(Request $request, string $token): Response
    {
        $invitation = OrganizationInvitation::with(['organization', 'invitedBy'])
            ->where('token', $token)
            ->firstOrFail();

        if ($invitation->status === 'PENDING' && $invitation->expires_at->isPast()) {
            $invitation->update(['status' => 'EXPIRED']);
        }

        $user = $request->user();
        $isInvitee = $user instanceof User && $this->emailsMatch($invitation->email, $user->email);
        $existingAccount = User::whereRaw('LOWER(email) = ?', [mb_strtolower(trim($invitation->email))])->exists();

        return Inertia::render('OrganizationInvitations/Accept', [
            'invitation' => [
                'token' => $invitation->token,
                'email' => $invitation->email,
                'role' => $invitation->role,
                'status' => $invitation->status,
                'expires_at' => $invitation->expires_at->toIso8601String(),
                'organization' => ['name' => $invitation->organization->name],
                'invited_by' => ['name' => $invitation->invitedBy->name],
            ],
            'currentUser' => $user ? [
                'name' => $isInvitee ? $user->name : null,
                'email' => $user->email,
            ] : null,
            'isInvitee' => $isInvitee,
            'existingAccount' => $existingAccount,
        ]);
    }

    public function acceptInvitation(
        Request $request,
        string $token,
        OrganizationSeatService $seatService,
    ): RedirectResponse {
        $invitation = OrganizationInvitation::where('token', $token)->where('status', 'PENDING')->firstOrFail();
        $this->ensureInvitationEmailMatches($invitation, $request->user());

        $result = DB::transaction(function () use ($invitation, $request, $seatService): string {
            $lockedInvitation = OrganizationInvitation::whereKey($invitation->id)->lockForUpdate()->firstOrFail();
            if ($lockedInvitation->status !== 'PENDING') {
                abort(404);
            }
            User::whereKey($request->user()->id)->lockForUpdate()->firstOrFail();

            if ($lockedInvitation->expires_at->isPast()) {
                $lockedInvitation->update(['status' => 'EXPIRED']);

                return 'expired';
            }

            $organization = Organization::whereKey($lockedInvitation->organization_id)->lockForUpdate()->firstOrFail();
            if (! $organization->hasActiveSubscription()) {
                return 'subscription_inactive';
            }

            $membership = OrganizationMember::where('organization_id', $organization->id)
                ->where('user_id', $request->user()->id)
                ->first();

            if (! $membership && $seatService->isFull($organization)) {
                $seatService->invalidatePendingInvitations($organization);

                return 'full';
            }

            if (! $membership) {
                OrganizationMember::create([
                    'organization_id' => $organization->id,
                    'user_id' => $request->user()->id,
                    'role' => $lockedInvitation->role,
                ]);
            }

            $lockedInvitation->update([
                'status' => 'ACCEPTED',
                'accepted_at' => now(),
            ]);

            if (! $membership && $seatService->isFull($organization)) {
                $seatService->invalidatePendingInvitations($organization);
            }

            return 'accepted';
        });

        if ($result === 'expired') {
            return redirect()->back()->withErrors(['invitation' => 'This invitation has expired.']);
        }

        if ($result === 'full') {
            return redirect()->back()->withErrors([
                'invitation' => 'The organization has no available member seats. This invitation is no longer valid.',
            ]);
        }

        if ($result === 'subscription_inactive') {
            return redirect()->back()->withErrors([
                'invitation' => 'This organization subscription is inactive. Contact an organization finance manager.',
            ]);
        }

        return redirect()->route('organizations.index')->with('success', 'You joined the organization.');
    }

    public function declineInvitation(Request $request, string $token): RedirectResponse
    {
        $invitation = OrganizationInvitation::where('token', $token)
            ->where('status', 'PENDING')
            ->firstOrFail();
        $this->ensureInvitationEmailMatches($invitation, $request->user());

        $result = DB::transaction(function () use ($invitation): string {
            $lockedInvitation = OrganizationInvitation::whereKey($invitation->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($lockedInvitation->status !== 'PENDING') {
                abort(404);
            }

            if ($lockedInvitation->expires_at->isPast()) {
                $lockedInvitation->update(['status' => 'EXPIRED']);

                return 'expired';
            }

            $lockedInvitation->update(['status' => 'DECLINED']);

            return 'declined';
        });

        if ($result === 'expired') {
            return redirect()->route('organization-invitations.show', $token)
                ->withErrors(['invitation' => 'This invitation has expired.']);
        }

        return redirect()->route('organization-invitations.show', $token)
            ->with('success', 'You declined the organization invitation.');
    }

    private function organizationMember(Request $request, Organization $organization): OrganizationMember
    {
        return OrganizationMember::where('organization_id', $organization->id)
            ->where('user_id', $request->user()->id)
            ->firstOrFail();
    }

    private function organizationAdmin(Request $request, Organization $organization): OrganizationMember
    {
        $membership = $this->organizationMember($request, $organization);

        if ($membership->role !== 'ADMIN') {
            abort(403, 'Only organization admins can manage organization members.');
        }

        return $membership;
    }

    private function ensureMemberBelongsToOrganization(OrganizationMember $member, Organization $organization): void
    {
        if ($member->organization_id !== $organization->id) {
            abort(404);
        }
    }

    private function ensureInvitationEmailMatches(OrganizationInvitation $invitation, User $user): void
    {
        if (! $this->emailsMatch($invitation->email, $user->email)) {
            abort(403, 'This invitation was sent to a different email address.');
        }
    }

    private function emailsMatch(string $invitationEmail, string $userEmail): bool
    {
        return mb_strtolower(trim($invitationEmail)) === mb_strtolower(trim($userEmail));
    }
}
