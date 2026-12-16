<?php

namespace App\Http\Controllers;

use App\Models\ActivityLog;
use App\Models\Invitation;
use App\Models\Organization;
use App\Models\OrganizationMember;
use App\Models\ProjectMember;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

class InvitationController extends Controller
{
    public function show(Request $request, string $token): Response
    {
        $invitation = Invitation::with(['project.organization', 'invitedBy'])
            ->where('token', $token)
            ->firstOrFail();

        $user = $request->user();

        if ($invitation->status === 'PENDING' && $invitation->expires_at?->isPast()) {
            $invitation->update(['status' => 'EXPIRED']);
        }

        $isInvitee = $user instanceof User && $this->emailsMatch($invitation->email, $user->email);
        $existingAccount = User::whereRaw('LOWER(email) = ?', [mb_strtolower(trim($invitation->email))])->exists();

        return Inertia::render('ProjectInvitations/Accept', [
            'invitation' => [
                'token' => $invitation->token,
                'email' => $invitation->email,
                'role' => $invitation->role,
                'status' => $invitation->status,
                'expires_at' => $invitation->expires_at?->toIso8601String(),
                'project' => [
                    'name' => $invitation->project->name,
                    'organization' => $invitation->project->organization?->name,
                ],
                'invited_by' => ['name' => $invitation->invitedBy->name],
            ],
            'currentUser' => $user ? [
                'name' => $isInvitee ? $user->name : null,
                'email' => $user->email,
            ] : null,
            'isInvitee' => $isInvitee,
            'existingAccount' => $existingAccount,
            'successMessage' => session('success'),
        ]);
    }

    public function accept(Request $request, string $token): RedirectResponse
    {
        $invitation = Invitation::with('project.organization')
            ->where('token', $token)
            ->where('status', 'PENDING')
            ->firstOrFail();

        $user = $request->user();
        $this->ensureInvitationEmailMatches($invitation, $user);

        $result = DB::transaction(function () use ($invitation, $user): string {
            $lockedInvitation = Invitation::with('project.organization')
                ->whereKey($invitation->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($lockedInvitation->status !== 'PENDING') {
                abort(404);
            }
            User::whereKey($user->id)->lockForUpdate()->firstOrFail();

            if ($lockedInvitation->expires_at?->isPast()) {
                $lockedInvitation->update(['status' => 'EXPIRED']);

                return 'expired';
            }

            $organization = $lockedInvitation->project->organization;
            if ($organization) {
                $organization = Organization::whereKey($organization->id)->lockForUpdate()->firstOrFail();
                $organizationMembership = OrganizationMember::where('organization_id', $organization->id)
                    ->where('user_id', $user->id)
                    ->first();

                if (! $organizationMembership && $user->organizationMemberships()->exists()) {
                    return 'other_organization';
                }

                if (! $organizationMembership
                    && $organization->members()->count() >= config('platform.free_plan.members_per_organization')) {
                    $lockedInvitation->update(['status' => 'INVALID']);

                    return 'full';
                }

                if (! $organizationMembership) {
                    OrganizationMember::create([
                        'organization_id' => $organization->id,
                        'user_id' => $user->id,
                        'role' => 'MEMBER',
                    ]);
                }
            }

            ProjectMember::firstOrCreate(
                [
                    'project_id' => $lockedInvitation->project_id,
                    'user_id' => $user->id,
                ],
                [
                    'role' => $lockedInvitation->role,
                    'status' => 'ACTIVE',
                ],
            );

            $lockedInvitation->update([
                'status' => 'ACCEPTED',
                'accepted_at' => now(),
            ]);

            ActivityLog::create([
                'project_id' => $lockedInvitation->project_id,
                'user_id' => $user->id,
                'message' => "{$user->name} joined the project as {$lockedInvitation->role}",
            ]);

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

        if ($result === 'other_organization') {
            return redirect()->back()->withErrors([
                'invitation' => 'You already belong to another organization and cannot join this organization.',
            ]);
        }

        return redirect()->route('projects.show', $invitation->project_id)
            ->with('success', "Welcome! You are now a member of {$invitation->project->name}.");
    }

    public function decline(Request $request, string $token): RedirectResponse
    {
        $invitation = Invitation::where('token', $token)
            ->where('status', 'PENDING')
            ->firstOrFail();
        $this->ensureInvitationEmailMatches($invitation, $request->user());

        $result = DB::transaction(function () use ($invitation): string {
            $lockedInvitation = Invitation::whereKey($invitation->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($lockedInvitation->status !== 'PENDING') {
                abort(404);
            }

            if ($lockedInvitation->expires_at?->isPast()) {
                $lockedInvitation->update(['status' => 'EXPIRED']);

                return 'expired';
            }

            $lockedInvitation->update(['status' => 'DECLINED']);

            return 'declined';
        });

        if ($result === 'expired') {
            return redirect()->route('project-invitations.show', $token)
                ->withErrors(['invitation' => 'This invitation has expired.']);
        }

        return redirect()->route('project-invitations.show', $token)
            ->with('success', 'You declined the project invitation.');
    }

    private function ensureInvitationEmailMatches(Invitation $invitation, User $user): void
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
