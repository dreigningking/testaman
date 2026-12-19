<?php

namespace Tests\Feature\Auth;

use App\Models\Invitation;
use App\Models\Notification;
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
use Tests\TestCase;

class RegistrationTest extends TestCase
{
    use RefreshDatabase;

    public function test_registration_screen_can_be_rendered(): void
    {
        $response = $this->get('/register');

        $response->assertStatus(200);
    }

    public function test_new_users_must_verify_their_email_after_normal_registration(): void
    {
        $response = $this->post('/register', [
            'name' => 'Test User',
            'email' => 'test@example.com',
            'password' => 'password',
            'password_confirmation' => 'password',
        ]);

        $this->assertAuthenticated();
        $response->assertRedirect(route('dashboard', absolute: false));

        $user = User::where('email', 'test@example.com')->firstOrFail();
        $this->assertNull($user->email_verified_at);

        $this->actingAs($user)
            ->get(route('dashboard'))
            ->assertRedirect(route('verification.notice'));
    }

    public function test_users_registering_from_organization_invitation_are_automatically_verified(): void
    {
        $admin = User::factory()->create();
        $organization = Organization::create([
            'name' => 'Invite Org',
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
        $invitation = OrganizationInvitation::create([
            'organization_id' => $organization->id,
            'email' => 'invited@example.com',
            'role' => 'MEMBER',
            'invited_by_id' => $admin->id,
            'token' => str()->random(40),
            'status' => 'PENDING',
            'expires_at' => now()->addDays(7),
        ]);

        $response = $this->post('/register', [
            'name' => 'Invited Member',
            'email' => 'invited@example.com',
            'password' => 'password',
            'password_confirmation' => 'password',
            'invitation_token' => $invitation->token,
        ]);

        $response->assertRedirect(route('organization-invitations.show', $invitation->token));
        $user = User::where('email', 'invited@example.com')->firstOrFail();
        $this->assertNotNull($user->email_verified_at);

        $this->actingAs($user)
            ->post(route('organization-invitations.accept', $invitation->token))
            ->assertRedirect(route('organizations.index'));
    }

    public function test_users_registering_from_project_invitation_are_automatically_verified(): void
    {
        $admin = User::factory()->create();
        $project = Project::create([
            'project_code' => 'PRJ-INVVER',
            'name' => 'Invited Project',
            'created_by_id' => $admin->id,
        ]);
        ProjectMember::create([
            'project_id' => $project->id,
            'user_id' => $admin->id,
            'role' => 'ADMIN',
        ]);
        $invitation = Invitation::create([
            'project_id' => $project->id,
            'email' => 'proj-invitee@example.com',
            'role' => 'TESTER',
            'invited_by_id' => $admin->id,
            'token' => str()->random(32),
            'status' => 'PENDING',
            'expires_at' => now()->addDays(7),
        ]);

        $response = $this->post('/register', [
            'name' => 'Project Invitee',
            'email' => 'proj-invitee@example.com',
            'password' => 'password',
            'password_confirmation' => 'password',
            'project_invitation_token' => $invitation->token,
        ]);

        $response->assertRedirect(route('project-invitations.show', $invitation->token));
        $user = User::where('email', 'proj-invitee@example.com')->firstOrFail();
        $this->assertNotNull($user->email_verified_at);

        $this->actingAs($user)
            ->post(route('project-invitations.accept', $invitation->token))
            ->assertRedirect(route('projects.show', $project->id));
    }

    public function test_unverified_email_squatter_receives_no_in_app_invite_notification_and_cannot_accept(): void
    {
        Mail::fake();
        $admin = User::factory()->create();
        $squatter = User::factory()->unverified()->create(['email' => 'target@example.com']);
        $organization = Organization::create([
            'name' => 'Protected Org',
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

        $this->actingAs($admin)->post(route('organizations.members.invite', $organization->id), [
            'email' => 'target@example.com',
            'role' => 'ADMIN',
        ])->assertRedirect();

        $this->assertFalse(Notification::where('user_id', $squatter->id)->exists());

        $invitation = OrganizationInvitation::firstOrFail();
        $this->actingAs($squatter)
            ->post(route('organization-invitations.accept', $invitation->token))
            ->assertRedirect(route('verification.notice'));
    }
}
