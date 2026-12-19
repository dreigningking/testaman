<?php

namespace Tests\Feature;

use App\Mail\WorkspaceInvitationMail;
use App\Models\Organization;
use App\Models\OrganizationInvitation;
use App\Models\OrganizationMember;
use App\Models\OrganizationSubscription;
use App\Models\Project;
use App\Models\ProjectMember;
use App\Models\SubscriptionPlan;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class OrganizationMemberTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_can_invite_a_user_with_an_organization_role(): void
    {
        Mail::fake();
        $admin = User::factory()->create();
        $admin->markEmailAsVerified();
        $organization = $this->createOrganization($admin);

        $response = $this->actingAs($admin)->post(route('organizations.members.invite', $organization->id), [
            'email' => 'manager@example.com',
            'role' => 'PROJECT_MANAGER',
        ]);

        $response->assertRedirect();
        $this->assertDatabaseHas('organization_invitations', [
            'organization_id' => $organization->id,
            'email' => 'manager@example.com',
            'role' => 'PROJECT_MANAGER',
            'status' => 'PENDING',
        ]);
        Mail::assertSent(WorkspaceInvitationMail::class, fn (WorkspaceInvitationMail $mail): bool => $mail->hasTo('manager@example.com')
            && str_contains($mail->invitationUrl, OrganizationInvitation::firstOrFail()->token));
    }

    public function test_invited_user_joins_with_the_assigned_organization_role(): void
    {
        $admin = User::factory()->create();
        $admin->markEmailAsVerified();
        $invitee = User::factory()->create(['email' => 'manager@example.com']);
        $invitee->markEmailAsVerified();
        $organization = $this->createOrganization($admin);
        $invitation = $this->createInvitation($organization, $admin, $invitee->email, 'FINANCE_MANAGER');

        $response = $this->actingAs($invitee)->post(route('organization-invitations.accept', $invitation->token));

        $response->assertRedirect(route('organizations.index'));
        $this->assertDatabaseHas('organization_members', [
            'organization_id' => $organization->id,
            'user_id' => $invitee->id,
            'role' => 'FINANCE_MANAGER',
        ]);
        $this->assertDatabaseHas('organization_invitations', [
            'id' => $invitation->id,
            'status' => 'ACCEPTED',
        ]);
    }

    public function test_user_can_accept_an_invitation_while_already_belonging_to_another_organization(): void
    {
        $firstAdmin = User::factory()->create();
        $invitee = User::factory()->create(['email' => 'multi-org@example.com']);
        $secondAdmin = User::factory()->create();
        $firstOrganization = $this->createOrganization($firstAdmin);
        OrganizationMember::create([
            'organization_id' => $firstOrganization->id,
            'user_id' => $invitee->id,
            'role' => 'MEMBER',
        ]);
        $secondOrganization = $this->createOrganization($secondAdmin);
        $invitation = $this->createInvitation($secondOrganization, $secondAdmin, $invitee->email);

        $this->actingAs($invitee)
            ->post(route('organization-invitations.accept', $invitation->token))
            ->assertRedirect(route('organizations.index'));

        $this->assertDatabaseHas('organization_members', [
            'organization_id' => $firstOrganization->id,
            'user_id' => $invitee->id,
        ]);
        $this->assertDatabaseHas('organization_members', [
            'organization_id' => $secondOrganization->id,
            'user_id' => $invitee->id,
        ]);
    }

    public function test_organization_admin_can_revoke_a_pending_invitation_without_deleting_its_record(): void
    {
        $admin = User::factory()->create();
        $invitee = User::factory()->create(['email' => 'invitee@example.com']);
        $organization = $this->createOrganization($admin);
        $invitation = $this->createInvitation($organization, $admin, $invitee->email);

        $this->actingAs($admin)
            ->delete(route('organizations.invitations.destroy', [$organization->id, $invitation->id]))
            ->assertRedirect();

        $invitation->refresh();
        $this->assertSame('REVOKED', $invitation->status);
        $this->assertSame($admin->id, $invitation->revoked_by_id);
        $this->assertNotNull($invitation->revoked_at);
        $this->assertDatabaseHas('organization_invitations', [
            'id' => $invitation->id,
            'status' => 'REVOKED',
        ]);

        $this->get(route('organization-invitations.show', $invitation->token))
            ->assertInertia(fn (Assert $page) => $page
                ->where('invitation.status', 'REVOKED')
                ->where('invitation.organization.name', $organization->name)
            );

        $this->actingAs($invitee)
            ->post(route('organization-invitations.accept', $invitation->token))
            ->assertNotFound();
    }

    public function test_only_organization_admins_can_revoke_and_invitation_must_belong_to_the_organization(): void
    {
        $admin = User::factory()->create();
        $manager = User::factory()->create();
        $organization = $this->createOrganization($admin);
        OrganizationMember::create([
            'organization_id' => $organization->id,
            'user_id' => $manager->id,
            'role' => 'PROJECT_MANAGER',
        ]);
        $invitation = $this->createInvitation($organization, $admin, 'invitee@example.com');

        $this->actingAs($manager)
            ->delete(route('organizations.invitations.destroy', [$organization->id, $invitation->id]))
            ->assertForbidden();

        $otherAdmin = User::factory()->create();
        $otherOrganization = $this->createOrganization($otherAdmin);
        $this->actingAs($otherAdmin)
            ->delete(route('organizations.invitations.destroy', [$otherOrganization->id, $invitation->id]))
            ->assertNotFound();

        $this->assertDatabaseHas('organization_invitations', [
            'id' => $invitation->id,
            'status' => 'PENDING',
        ]);
    }

    public function test_guest_can_view_an_organization_invitation_without_exposing_the_invitee_name(): void
    {
        $admin = User::factory()->create();
        $invitee = User::factory()->create([
            'name' => 'Private Invitee Name',
            'email' => 'invitee@example.com',
        ]);
        $organization = $this->createOrganization($admin);
        $invitation = $this->createInvitation($organization, $admin, $invitee->email);

        $this->get(route('organization-invitations.show', $invitation->token))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('OrganizationInvitations/Accept')
                ->where('invitation.organization.name', $organization->name)
                ->where('invitation.email', $invitee->email)
                ->where('existingAccount', true)
                ->where('currentUser', null)
                ->missing('invitation.invitee.name')
            );
    }

    public function test_invited_user_can_accept_or_decline_from_the_authenticated_invitation_page(): void
    {
        $admin = User::factory()->create();
        $invitee = User::factory()->create([
            'name' => 'Invitee Name',
            'email' => 'invitee@example.com',
        ]);
        $organization = $this->createOrganization($admin);
        $invitation = $this->createInvitation($organization, $admin, $invitee->email);

        $this->actingAs($invitee)
            ->get(route('organization-invitations.show', $invitation->token))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('OrganizationInvitations/Accept')
                ->where('isInvitee', true)
                ->where('currentUser.name', 'Invitee Name')
                ->where('invitation.organization.name', $organization->name)
            );

        $this->actingAs($invitee)
            ->post(route('organization-invitations.decline', $invitation->token))
            ->assertRedirect(route('organization-invitations.show', $invitation->token));

        $this->assertDatabaseHas('organization_invitations', [
            'id' => $invitation->id,
            'status' => 'DECLINED',
        ]);

        $this->get(route('organization-invitations.show', $invitation->token))
            ->assertInertia(fn (Assert $page) => $page
                ->where('invitation.status', 'DECLINED')
                ->where('invitation.organization.name', $organization->name)
            );
    }

    public function test_unregistered_invitee_can_register_with_the_invited_email_and_return_to_the_invitation(): void
    {
        $admin = User::factory()->create();
        $organization = $this->createOrganization($admin);
        $invitation = $this->createInvitation($organization, $admin, 'new-invitee@example.com');

        $this->get(route('organization-invitations.show', $invitation->token))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('OrganizationInvitations/Accept')
                ->where('existingAccount', false)
                ->where('invitation.email', 'new-invitee@example.com')
            );

        $this->post(route('register'), [
            'name' => 'New Invitee',
            'email' => 'new-invitee@example.com',
            'password' => 'password',
            'password_confirmation' => 'password',
            'invitation_token' => $invitation->token,
        ])
            ->assertRedirect(route('organization-invitations.show', $invitation->token));

        $this->assertAuthenticated();
        $this->assertDatabaseHas('users', ['email' => 'new-invitee@example.com']);
        $this->assertDatabaseHas('organization_invitations', [
            'id' => $invitation->id,
            'status' => 'PENDING',
        ]);

        $this->get(route('organization-invitations.show', $invitation->token))
            ->assertInertia(fn (Assert $page) => $page
                ->where('isInvitee', true)
                ->where('currentUser.name', 'New Invitee')
            );

        $this->post(route('organization-invitations.accept', $invitation->token))
            ->assertRedirect(route('organizations.index'));

        $this->assertDatabaseHas('organization_members', [
            'organization_id' => $organization->id,
            'user_id' => User::where('email', 'new-invitee@example.com')->value('id'),
        ]);
    }

    public function test_invitation_registration_cannot_change_the_invited_email(): void
    {
        $admin = User::factory()->create();
        $organization = $this->createOrganization($admin);
        $invitation = $this->createInvitation($organization, $admin, 'invitee@example.com');

        $this->from(route('organization-invitations.show', $invitation->token))
            ->post(route('register'), [
                'name' => 'Wrong Person',
                'email' => 'other@example.com',
                'password' => 'password',
                'password_confirmation' => 'password',
                'invitation_token' => $invitation->token,
            ])
            ->assertSessionHasErrors('email');

        $this->assertGuest();
        $this->assertDatabaseMissing('users', ['email' => 'other@example.com']);
        $this->assertDatabaseHas('organization_invitations', [
            'id' => $invitation->id,
            'status' => 'PENDING',
        ]);
    }

    public function test_guest_sees_the_organization_when_the_invitation_has_expired(): void
    {
        $admin = User::factory()->create();
        $organization = $this->createOrganization($admin);
        $invitation = $this->createInvitation($organization, $admin, 'invitee@example.com');
        $invitation->update(['expires_at' => now()->subMinute()]);

        $this->get(route('organization-invitations.show', $invitation->token))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('OrganizationInvitations/Accept')
                ->where('invitation.organization.name', $organization->name)
                ->where('invitation.status', 'EXPIRED')
            );

        $this->assertDatabaseHas('organization_invitations', [
            'id' => $invitation->id,
            'status' => 'EXPIRED',
        ]);
    }

    public function test_authenticated_user_can_decline_only_an_invitation_sent_to_their_email(): void
    {
        $admin = User::factory()->create();
        $otherUser = User::factory()->create();
        $organization = $this->createOrganization($admin);
        $invitation = $this->createInvitation($organization, $admin, 'invitee@example.com');

        $this->actingAs($otherUser)
            ->post(route('organization-invitations.decline', $invitation->token))
            ->assertForbidden();

        $this->assertDatabaseHas('organization_invitations', [
            'id' => $invitation->id,
            'status' => 'PENDING',
        ]);

        $this->actingAs($otherUser)
            ->post(route('logout'), ['invitation_token' => $invitation->token])
            ->assertRedirect(route('organization-invitations.show', $invitation->token));

        $this->assertGuest();
    }

    public function test_organization_invitation_is_marked_invalid_if_the_organization_is_full_at_acceptance(): void
    {
        $admin = User::factory()->create();
        $admin->markEmailAsVerified();
        $invitee = User::factory()->create(['email' => 'manager@example.com']);
        $invitee->markEmailAsVerified();
        $organization = $this->createOrganization($admin);
        $invitation = $this->createInvitation($organization, $admin, $invitee->email);
        $this->fillOrganizationSeats($organization, 2);

        $this->actingAs($invitee)
            ->from(route('organization-invitations.show', $invitation->token))
            ->post(route('organization-invitations.accept', $invitation->token))
            ->assertRedirect(route('organization-invitations.show', $invitation->token))
            ->assertSessionHasErrors('invitation');

        $this->assertDatabaseHas('organization_invitations', [
            'id' => $invitation->id,
            'status' => 'INVALID',
        ]);
        $this->assertDatabaseMissing('organization_members', [
            'organization_id' => $organization->id,
            'user_id' => $invitee->id,
        ]);

        $this->get(route('organization-invitations.show', $invitation->token))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('invitation.status', 'INVALID')
                ->where('invitation.organization.name', $organization->name)
            );

        $this->actingAs($invitee)
            ->post(route('organization-invitations.accept', $invitation->token))
            ->assertRedirect(route('organization-invitations.show', $invitation->token))
            ->assertSessionHasErrors('invitation');
    }

    public function test_only_organization_admins_can_manage_roles(): void
    {
        $admin = User::factory()->create();
        $admin->markEmailAsVerified();
        $manager = User::factory()->create();
        $manager->markEmailAsVerified();
        $organization = $this->createOrganization($admin);
        $managerMembership = OrganizationMember::create([
            'organization_id' => $organization->id,
            'user_id' => $manager->id,
            'role' => 'PROJECT_MANAGER',
        ]);
        $otherMember = User::factory()->create();
        $member = OrganizationMember::create([
            'organization_id' => $organization->id,
            'user_id' => $otherMember->id,
            'role' => 'MEMBER',
        ]);

        $this->actingAs($manager)
            ->patch(route('organizations.members.role', [$organization->id, $member->id]), [
                'role' => 'ADMIN',
            ])
            ->assertForbidden();

        $this->assertDatabaseHas('organization_members', [
            'id' => $managerMembership->id,
            'role' => 'PROJECT_MANAGER',
        ]);
        $this->assertDatabaseHas('organization_members', [
            'id' => $member->id,
            'role' => 'MEMBER',
        ]);
    }

    public function test_creator_cannot_be_demoted_from_admin(): void
    {
        $admin = User::factory()->create();
        $admin->markEmailAsVerified();
        $organization = $this->createOrganization($admin);
        $membership = OrganizationMember::where('organization_id', $organization->id)
            ->where('user_id', $admin->id)
            ->firstOrFail();

        $this->actingAs($admin)
            ->from(route('organizations.members.index', $organization->id))
            ->patch(route('organizations.members.role', [$organization->id, $membership->id]), [
                'role' => 'MEMBER',
            ])
            ->assertSessionHasErrors('role');

        $this->assertDatabaseHas('organization_members', [
            'id' => $membership->id,
            'role' => 'ADMIN',
        ]);
    }

    public function test_removing_an_organization_member_revokes_their_project_membership(): void
    {
        $admin = User::factory()->create();
        $admin->markEmailAsVerified();
        $member = User::factory()->create();
        $organization = $this->createOrganization($admin);
        $organizationMembership = OrganizationMember::create([
            'organization_id' => $organization->id,
            'user_id' => $member->id,
            'role' => 'MEMBER',
        ]);
        $project = Project::create([
            'organization_id' => $organization->id,
            'project_code' => 'PRJ-'.strtoupper(str()->random(8)),
            'name' => 'Organization Member Project',
            'created_by_id' => $admin->id,
        ]);
        ProjectMember::create([
            'project_id' => $project->id,
            'user_id' => $admin->id,
            'role' => 'ADMIN',
        ]);
        ProjectMember::create([
            'project_id' => $project->id,
            'user_id' => $member->id,
            'role' => 'TESTER',
        ]);

        $this->actingAs($admin)
            ->delete(route('organizations.members.destroy', [$organization->id, $organizationMembership->id]))
            ->assertRedirect();

        $this->assertDatabaseMissing('organization_members', ['id' => $organizationMembership->id]);
        $this->assertDatabaseMissing('project_members', [
            'project_id' => $project->id,
            'user_id' => $member->id,
        ]);
    }

    public function test_member_cannot_be_removed_if_they_are_the_only_admin_on_a_project(): void
    {
        $organizationAdmin = User::factory()->create();
        $organizationAdmin->markEmailAsVerified();
        $projectAdmin = User::factory()->create();
        $organization = $this->createOrganization($organizationAdmin);
        $membership = OrganizationMember::create([
            'organization_id' => $organization->id,
            'user_id' => $projectAdmin->id,
            'role' => 'MEMBER',
        ]);
        $project = Project::create([
            'organization_id' => $organization->id,
            'project_code' => 'PRJ-'.strtoupper(str()->random(8)),
            'name' => 'Sole Project Admin Project',
            'created_by_id' => $projectAdmin->id,
        ]);
        ProjectMember::create([
            'project_id' => $project->id,
            'user_id' => $projectAdmin->id,
            'role' => 'ADMIN',
        ]);

        $this->actingAs($organizationAdmin)
            ->from(route('organizations.members.index', $organization->id))
            ->delete(route('organizations.members.destroy', [$organization->id, $membership->id]))
            ->assertSessionHasErrors('member');

        $this->assertDatabaseHas('organization_members', ['id' => $membership->id]);
        $this->assertDatabaseHas('project_members', [
            'project_id' => $project->id,
            'user_id' => $projectAdmin->id,
            'role' => 'ADMIN',
        ]);
    }

    private function createOrganization(User $admin): Organization
    {
        $organization = Organization::create([
            'name' => 'Membership Test Organization',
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

        return $organization;
    }

    private function createInvitation(
        Organization $organization,
        User $admin,
        string $email,
        string $role = 'MEMBER',
    ): OrganizationInvitation {
        return OrganizationInvitation::create([
            'organization_id' => $organization->id,
            'email' => $email,
            'role' => $role,
            'invited_by_id' => $admin->id,
            'token' => str()->random(40),
            'status' => 'PENDING',
            'expires_at' => now()->addDays(7),
        ]);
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
}
