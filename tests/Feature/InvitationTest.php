<?php

namespace Tests\Feature;

use App\Mail\WorkspaceInvitationMail;
use App\Models\Invitation;
use App\Models\Organization;
use App\Models\OrganizationMember;
use App\Models\OrganizationSubscription;
use App\Models\Project;
use App\Models\ProjectMember;
use App\Models\SubscriptionPlan;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Mail;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class InvitationTest extends TestCase
{
    use RefreshDatabase;

    public function test_project_admin_can_invite_an_external_user_with_an_available_organization_seat(): void
    {
        Mail::fake();
        $admin = User::factory()->create();
        $admin->markEmailAsVerified();
        [, $project] = $this->createOrganizationAndProject($admin);

        $response = $this->actingAs($admin)->post(route('projects.members.invite', $project->id), [
            'email' => 'tester@example.com',
            'role' => 'TESTER',
        ]);

        $invitation = Invitation::firstOrFail();
        $response->assertRedirect();
        $this->assertSame('tester@example.com', $invitation->email);
        $this->assertDatabaseHas('invitations', [
            'id' => $invitation->id,
            'project_id' => $project->id,
            'status' => 'PENDING',
        ]);
        $this->assertDatabaseCount('organization_members', 1);
        $this->assertDatabaseHas('activity_logs', [
            'project_id' => $project->id,
            'user_id' => $admin->id,
        ]);
        Mail::assertSent(WorkspaceInvitationMail::class, fn (WorkspaceInvitationMail $mail): bool => $mail->hasTo('tester@example.com')
            && str_contains($mail->invitationUrl, route('project-invitations.show', $invitation->token)));
    }

    public function test_project_invitation_is_rejected_when_the_organization_has_no_seats(): void
    {
        Mail::fake();
        $admin = User::factory()->create();
        $admin->markEmailAsVerified();
        [$organization, $project] = $this->createOrganizationAndProject($admin);
        $this->fillOrganizationSeats($organization, 2);

        $this->actingAs($admin)
            ->from(route('projects.members.index', $project->id))
            ->post(route('projects.members.invite', $project->id), [
                'email' => 'tester@example.com',
                'role' => 'TESTER',
            ])
            ->assertSessionHasErrors('email');

        $this->assertDatabaseCount('invitations', 0);
        Mail::assertNothingSent();
    }

    public function test_external_invitee_joins_the_organization_and_project_when_accepting(): void
    {
        $admin = User::factory()->create();
        $admin->markEmailAsVerified();
        $invitee = User::factory()->create(['email' => 'tester@example.com']);
        $invitee->markEmailAsVerified();
        [$organization, $project] = $this->createOrganizationAndProject($admin);
        $invitation = $this->createInvitation($project, $admin, 'tester@example.com');

        $response = $this->actingAs($invitee)->post(route('project-invitations.accept', $invitation->token));

        $response->assertRedirect(route('projects.show', $project->id));
        $this->assertDatabaseHas('organization_members', [
            'organization_id' => $organization->id,
            'user_id' => $invitee->id,
            'role' => 'MEMBER',
        ]);
        $this->assertDatabaseHas('project_members', [
            'project_id' => $project->id,
            'user_id' => $invitee->id,
            'role' => 'TESTER',
        ]);
        $this->assertDatabaseHas('invitations', [
            'id' => $invitation->id,
            'status' => 'ACCEPTED',
        ]);
        $this->assertDatabaseHas('activity_logs', [
            'project_id' => $project->id,
            'user_id' => $invitee->id,
        ]);
    }

    public function test_project_admin_can_revoke_a_pending_invitation_and_invalidate_its_link(): void
    {
        $admin = User::factory()->create();
        $invitee = User::factory()->create(['email' => 'tester@example.com']);
        [$organization, $project] = $this->createOrganizationAndProject($admin);
        $invitation = $this->createInvitation($project, $admin, $invitee->email);

        $this->actingAs($admin)
            ->delete(route('projects.invitations.destroy', [$project->id, $invitation->id]))
            ->assertRedirect();

        $invitation->refresh();
        $this->assertSame('REVOKED', $invitation->status);
        $this->assertSame($admin->id, $invitation->revoked_by_id);
        $this->assertNotNull($invitation->revoked_at);
        $this->assertDatabaseHas('invitations', [
            'id' => $invitation->id,
            'status' => 'REVOKED',
        ]);
        $this->assertDatabaseHas('activity_logs', [
            'project_id' => $project->id,
            'user_id' => $admin->id,
            'message' => 'Revoked the project invitation for tester@example.com',
        ]);

        $this->get(route('project-invitations.show', $invitation->token))
            ->assertInertia(fn (Assert $page) => $page
                ->where('invitation.status', 'REVOKED')
                ->where('invitation.project.name', $project->name)
            );

        $this->actingAs($invitee)
            ->post(route('project-invitations.accept', $invitation->token))
            ->assertNotFound();
    }

    public function test_only_project_admins_can_revoke_invitations_belonging_to_their_project(): void
    {
        $admin = User::factory()->create();
        $tester = User::factory()->create();
        [, $project] = $this->createOrganizationAndProject($admin);
        ProjectMember::create([
            'project_id' => $project->id,
            'user_id' => $tester->id,
            'role' => 'TESTER',
        ]);
        $invitation = $this->createInvitation($project, $admin, 'invitee@example.com');

        $this->actingAs($tester)
            ->delete(route('projects.invitations.destroy', [$project->id, $invitation->id]))
            ->assertForbidden();

        $otherAdmin = User::factory()->create();
        [, $otherProject] = $this->createOrganizationAndProject($otherAdmin);
        $this->actingAs($otherAdmin)
            ->delete(route('projects.invitations.destroy', [$otherProject->id, $invitation->id]))
            ->assertNotFound();

        $this->assertDatabaseHas('invitations', [
            'id' => $invitation->id,
            'status' => 'PENDING',
        ]);
    }

    public function test_invitation_is_marked_invalid_if_the_organization_is_full_at_acceptance(): void
    {
        $admin = User::factory()->create();
        $admin->markEmailAsVerified();
        $invitee = User::factory()->create(['email' => 'tester@example.com']);
        $invitee->markEmailAsVerified();
        [$organization, $project] = $this->createOrganizationAndProject($admin);
        $this->fillOrganizationSeats($organization, 2);
        $invitation = $this->createInvitation($project, $admin, $invitee->email);

        $this->actingAs($invitee)
            ->from(route('project-invitations.show', $invitation->token))
            ->post(route('project-invitations.accept', $invitation->token))
            ->assertRedirect(route('project-invitations.show', $invitation->token))
            ->assertSessionHasErrors('invitation');

        $this->assertDatabaseHas('invitations', [
            'id' => $invitation->id,
            'status' => 'INVALID',
        ]);
        $this->assertDatabaseMissing('project_members', [
            'project_id' => $project->id,
            'user_id' => $invitee->id,
        ]);

        $this->get(route('project-invitations.show', $invitation->token))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('invitation.status', 'INVALID')
                ->where('invitation.project.name', $project->name)
            );

        $this->actingAs($invitee)
            ->post(route('project-invitations.accept', $invitation->token))
            ->assertRedirect(route('project-invitations.show', $invitation->token))
            ->assertSessionHasErrors('invitation');
    }

    public function test_guest_can_preview_invitation_but_only_the_invited_email_can_accept_or_decline(): void
    {
        $admin = User::factory()->create();
        $admin->markEmailAsVerified();
        $otherUser = User::factory()->create();
        $otherUser->markEmailAsVerified();
        [$organization, $project] = $this->createOrganizationAndProject($admin);
        $invitation = $this->createInvitation($project, $admin, 'tester@example.com');

        $this->get(route('project-invitations.show', $invitation->token))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('ProjectInvitations/Accept')
                ->where('invitation.project.name', $project->name)
                ->where('invitation.project.organization', $organization->name)
                ->where('invitation.email', 'tester@example.com')
                ->where('existingAccount', false)
                ->where('currentUser', null)
            );

        $this->actingAs($otherUser)
            ->get(route('project-invitations.show', $invitation->token))
            ->assertInertia(fn (Assert $page) => $page
                ->where('isInvitee', false)
                ->where('currentUser.name', null)
            );

        $this->actingAs($otherUser)
            ->post(route('project-invitations.accept', $invitation->token))
            ->assertForbidden();

        $this->actingAs($otherUser)
            ->post(route('project-invitations.decline', $invitation->token))
            ->assertForbidden();

        $this->assertDatabaseHas('invitations', [
            'id' => $invitation->id,
            'status' => 'PENDING',
        ]);
    }

    public function test_expired_invitation_cannot_be_accepted(): void
    {
        $admin = User::factory()->create();
        $admin->markEmailAsVerified();
        $invitee = User::factory()->create(['email' => 'tester@example.com']);
        $invitee->markEmailAsVerified();
        [, $project] = $this->createOrganizationAndProject($admin);
        $invitation = $this->createInvitation($project, $admin, $invitee->email, now()->subDay());

        $this->actingAs($invitee)
            ->from(route('project-invitations.show', $invitation->token))
            ->post(route('project-invitations.accept', $invitation->token))
            ->assertSessionHasErrors('invitation');

        $this->assertDatabaseHas('invitations', [
            'id' => $invitation->id,
            'status' => 'EXPIRED',
        ]);
        $this->assertDatabaseMissing('project_members', [
            'project_id' => $project->id,
            'user_id' => $invitee->id,
        ]);
    }

    public function test_registered_invitee_can_view_and_decline_a_project_invitation(): void
    {
        $admin = User::factory()->create();
        $invitee = User::factory()->create([
            'name' => 'Project Invitee',
            'email' => 'tester@example.com',
        ]);
        [$organization, $project] = $this->createOrganizationAndProject($admin);
        $invitation = $this->createInvitation($project, $admin, $invitee->email);

        $this->actingAs($invitee)
            ->get(route('project-invitations.show', $invitation->token))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('ProjectInvitations/Accept')
                ->where('isInvitee', true)
                ->where('currentUser.name', 'Project Invitee')
                ->where('invitation.project.name', $project->name)
                ->where('invitation.project.organization', $organization->name)
            );

        $this->actingAs($invitee)
            ->post(route('project-invitations.decline', $invitation->token))
            ->assertRedirect(route('project-invitations.show', $invitation->token));

        $this->assertDatabaseHas('invitations', [
            'id' => $invitation->id,
            'status' => 'DECLINED',
        ]);
    }

    public function test_unregistered_project_invitee_can_register_with_the_invited_email_and_accept(): void
    {
        $admin = User::factory()->create();
        [$organization, $project] = $this->createOrganizationAndProject($admin);
        $invitation = $this->createInvitation($project, $admin, 'new-tester@example.com');

        $this->get(route('project-invitations.show', $invitation->token))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('existingAccount', false)
                ->where('invitation.email', 'new-tester@example.com')
                ->where('invitation.project.name', $project->name)
            );

        $this->post(route('register'), [
            'name' => 'New Project Tester',
            'email' => 'new-tester@example.com',
            'password' => 'password',
            'password_confirmation' => 'password',
            'project_invitation_token' => $invitation->token,
        ])->assertRedirect(route('project-invitations.show', $invitation->token));

        $invitee = User::where('email', 'new-tester@example.com')->firstOrFail();
        $this->assertAuthenticatedAs($invitee);

        $this->get(route('project-invitations.show', $invitation->token))
            ->assertInertia(fn (Assert $page) => $page
                ->where('isInvitee', true)
                ->where('currentUser.name', 'New Project Tester')
            );

        $this->post(route('project-invitations.accept', $invitation->token))
            ->assertRedirect(route('projects.show', $project->id));

        $this->assertDatabaseHas('organization_members', [
            'organization_id' => $organization->id,
            'user_id' => $invitee->id,
            'role' => 'MEMBER',
        ]);
        $this->assertDatabaseHas('project_members', [
            'project_id' => $project->id,
            'user_id' => $invitee->id,
            'role' => 'TESTER',
        ]);
    }

    public function test_project_invitation_registration_cannot_use_another_email(): void
    {
        $admin = User::factory()->create();
        [, $project] = $this->createOrganizationAndProject($admin);
        $invitation = $this->createInvitation($project, $admin, 'tester@example.com');

        $this->from(route('project-invitations.show', $invitation->token))
            ->post(route('register'), [
                'name' => 'Different Person',
                'email' => 'other@example.com',
                'password' => 'password',
                'password_confirmation' => 'password',
                'project_invitation_token' => $invitation->token,
            ])
            ->assertSessionHasErrors('email');

        $this->assertGuest();
        $this->assertDatabaseMissing('users', ['email' => 'other@example.com']);
        $this->assertDatabaseHas('invitations', [
            'id' => $invitation->id,
            'status' => 'PENDING',
        ]);
    }

    public function test_guest_can_see_project_name_when_invitation_is_expired(): void
    {
        $admin = User::factory()->create();
        [, $project] = $this->createOrganizationAndProject($admin);
        $invitation = $this->createInvitation($project, $admin, 'tester@example.com', now()->subMinute());

        $this->get(route('project-invitations.show', $invitation->token))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('ProjectInvitations/Accept')
                ->where('invitation.project.name', $project->name)
                ->where('invitation.status', 'EXPIRED')
            );

        $this->assertDatabaseHas('invitations', [
            'id' => $invitation->id,
            'status' => 'EXPIRED',
        ]);
    }

    /**
     * @return array{0: Organization, 1: Project}
     */
    private function createOrganizationAndProject(User $admin): array
    {
        $organization = Organization::create([
            'name' => 'Test Organization',
            'created_by_id' => $admin->id,
        ]);
        OrganizationMember::create([
            'organization_id' => $organization->id,
            'user_id' => $admin->id,
            'role' => 'ADMIN',
        ]);
        OrganizationSubscription::create([
            'organization_id' => $organization->id,
            'subscription_plan_id' => SubscriptionPlan::where('slug', 'free')->value('id'),
            'provider' => 'free',
            'status' => 'active',
        ]);

        $project = Project::create([
            'organization_id' => $organization->id,
            'project_code' => 'PRJ-'.strtoupper(str()->random(8)),
            'name' => 'Invitation Project',
            'created_by_id' => $admin->id,
        ]);
        ProjectMember::create([
            'project_id' => $project->id,
            'user_id' => $admin->id,
            'role' => 'ADMIN',
        ]);

        return [$organization, $project];
    }

    private function fillOrganizationSeats(Organization $organization, int $additionalMembers): void
    {
        for ($memberIndex = 0; $memberIndex < $additionalMembers; $memberIndex++) {
            $member = User::factory()->create();
            OrganizationMember::create([
                'organization_id' => $organization->id,
                'user_id' => $member->id,
                'role' => 'MEMBER',
            ]);
        }
    }

    private function createInvitation(
        Project $project,
        User $admin,
        string $email,
        ?Carbon $expiresAt = null,
    ): Invitation {
        return Invitation::create([
            'project_id' => $project->id,
            'email' => $email,
            'role' => 'TESTER',
            'invited_by_id' => $admin->id,
            'token' => str()->random(32),
            'status' => 'PENDING',
            'expires_at' => $expiresAt ?? now()->addDays(7),
        ]);
    }
}
