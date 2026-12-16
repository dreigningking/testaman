<?php

namespace Tests\Feature\Auth;

use App\Models\Invitation;
use App\Models\Organization;
use App\Models\OrganizationInvitation;
use App\Models\Project;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class AuthenticationTest extends TestCase
{
    use RefreshDatabase;

    public function test_login_screen_can_be_rendered(): void
    {
        $response = $this->get('/login');

        $response->assertStatus(200);
    }

    public function test_users_can_authenticate_using_the_login_screen(): void
    {
        $user = User::factory()->create();

        $response = $this->post('/login', [
            'email' => $user->email,
            'password' => 'password',
        ]);

        $this->assertAuthenticated();
        $response->assertRedirect(route('dashboard', absolute: false));
    }

    public function test_login_preserves_the_organization_invitation_destination(): void
    {
        $admin = User::factory()->create();
        $user = User::factory()->create(['email' => 'invitee@example.com']);
        $organization = Organization::create([
            'name' => 'Invitation Login Organization',
            'created_by_id' => $admin->id,
        ]);
        $invitation = OrganizationInvitation::create([
            'organization_id' => $organization->id,
            'email' => $user->email,
            'role' => 'MEMBER',
            'invited_by_id' => $admin->id,
            'token' => str()->random(40),
            'status' => 'PENDING',
            'expires_at' => now()->addDays(7),
        ]);

        $this->get(route('login', ['invitation_token' => $invitation->token]))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Auth/Login')
                ->where('invitationToken', $invitation->token)
                ->where('invitationEmail', $user->email)
            );

        $this->post(route('login'), [
            'email' => $user->email,
            'password' => 'password',
            'invitation_token' => $invitation->token,
        ])->assertRedirect(route('organization-invitations.show', $invitation->token));

        $this->assertAuthenticatedAs($user);
    }

    public function test_login_preserves_the_project_invitation_destination(): void
    {
        $admin = User::factory()->create();
        $user = User::factory()->create(['email' => 'project-invitee@example.com']);
        $project = Project::create([
            'project_code' => 'PRJ-LOGIN1',
            'name' => 'Login Invitation Project',
            'created_by_id' => $admin->id,
        ]);
        $invitation = Invitation::create([
            'project_id' => $project->id,
            'email' => $user->email,
            'role' => 'TESTER',
            'invited_by_id' => $admin->id,
            'token' => str()->random(32),
            'status' => 'PENDING',
            'expires_at' => now()->addDays(7),
        ]);

        $this->get(route('login', ['project_invitation_token' => $invitation->token]))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Auth/Login')
                ->where('projectInvitationToken', $invitation->token)
                ->where('projectInvitationEmail', $user->email)
            );

        $this->post(route('login'), [
            'email' => $user->email,
            'password' => 'password',
            'project_invitation_token' => $invitation->token,
        ])->assertRedirect(route('project-invitations.show', $invitation->token));

        $this->assertAuthenticatedAs($user);

        $this->post(route('logout'), [
            'project_invitation_token' => $invitation->token,
        ])->assertRedirect(route('project-invitations.show', $invitation->token));

        $this->assertGuest();
    }

    public function test_users_can_not_authenticate_with_invalid_password(): void
    {
        $user = User::factory()->create();

        $this->post('/login', [
            'email' => $user->email,
            'password' => 'wrong-password',
        ]);

        $this->assertGuest();
    }

    public function test_users_can_logout(): void
    {
        $user = User::factory()->create();

        $response = $this->actingAs($user)->post('/logout');

        $this->assertGuest();
        $response->assertRedirect('/');
    }
}
