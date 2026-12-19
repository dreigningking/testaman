<?php

namespace Tests\Feature;

use App\Models\Organization;
use App\Models\OrganizationMember;
use App\Models\OrganizationSubscription;
use App\Models\Project;
use App\Models\ProjectMember;
use App\Models\SubscriptionPlan;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class ProjectTest extends TestCase
{
    use RefreshDatabase;

    public function test_user_can_create_project_and_becomes_admin(): void
    {
        $user = User::factory()->create();
        $user->markEmailAsVerified();
        $organization = $this->createOrganization($user);

        $response = $this->actingAs($user)->post(route('projects.store'), [
            'organization_id' => $organization->id,
            'name' => 'Hayim E-Commerce',
            'description' => 'User testing project',
            'url' => 'https://example.com',
        ]);

        $project = Project::first();
        $this->assertNotNull($project);
        $this->assertEquals('Hayim E-Commerce', $project->name);

        $member = ProjectMember::where('project_id', $project->id)->where('user_id', $user->id)->first();
        $this->assertNotNull($member);
        $this->assertEquals('ADMIN', $member->role);

        $response->assertRedirect(route('projects.show', $project->id));
    }

    public function test_admin_can_add_pages_to_project(): void
    {
        $user = User::factory()->create();
        $user->markEmailAsVerified();
        $project = Project::create([
            'project_code' => 'PRJ-00001',
            'name' => 'Testing Project',
            'created_by_id' => $user->id,
        ]);
        ProjectMember::create([
            'project_id' => $project->id,
            'user_id' => $user->id,
            'role' => 'ADMIN',
        ]);

        $response = $this->actingAs($user)->post(route('projects.pages.store', $project->id), [
            'title' => 'Homepage',
            'description' => 'Main landing page',
            'url' => 'https://example.com',
            'instructions' => 'Check navigation links',
            'features' => 'Review the search and login links.',
            'capture_preference' => 'video',
        ]);

        $this->assertDatabaseHas('pages', [
            'project_id' => $project->id,
            'title' => 'Homepage',
        ]);

        $response->assertRedirect();
    }

    public function test_adding_a_page_notifies_other_project_members(): void
    {
        $admin = User::factory()->create();
        $tester = User::factory()->create();
        $project = Project::create([
            'project_code' => 'PRJ-NOTIF1',
            'name' => 'Notified Project',
            'created_by_id' => $admin->id,
        ]);
        ProjectMember::create(['project_id' => $project->id, 'user_id' => $admin->id, 'role' => 'ADMIN']);
        ProjectMember::create(['project_id' => $project->id, 'user_id' => $tester->id, 'role' => 'TESTER']);

        $this->actingAs($admin)->post(route('projects.pages.store', $project->id), [
            'title' => 'Pricing Page',
            'capture_preference' => 'video',
        ])->assertRedirect();

        $this->assertDatabaseHas('notifications', [
            'user_id' => $tester->id,
            'title' => 'New Page Added',
        ]);
        $this->assertDatabaseMissing('notifications', [
            'user_id' => $admin->id,
            'title' => 'New Page Added',
        ]);
    }

    public function test_organization_project_manager_can_manage_any_organization_project(): void
    {
        $admin = User::factory()->create();
        $projectManager = User::factory()->create();
        $organization = $this->createOrganization($admin);
        OrganizationMember::create([
            'organization_id' => $organization->id,
            'user_id' => $projectManager->id,
            'role' => 'PROJECT_MANAGER',
        ]);
        $project = Project::create([
            'organization_id' => $organization->id,
            'project_code' => 'PRJ-PM001',
            'name' => 'Org Managed Project',
            'created_by_id' => $admin->id,
        ]);
        ProjectMember::create([
            'project_id' => $project->id,
            'user_id' => $admin->id,
            'role' => 'ADMIN',
        ]);

        $this->actingAs($projectManager)
            ->get(route('projects.show', $project->id))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('userRole', 'ADMIN'));

        $this->actingAs($projectManager)
            ->put(route('projects.update', $project->id), [
                'name' => 'Updated By Project Manager',
            ])
            ->assertRedirect();

        $this->assertDatabaseHas('projects', [
            'id' => $project->id,
            'name' => 'Updated By Project Manager',
        ]);
    }

    public function test_projects_index_returns_sequential_arrays_when_an_organization_is_expired(): void
    {
        $user = User::factory()->create();
        $expiredOrg = $this->createOrganization($user);
        $expiredOrg->subscriptions()->update(['current_period_end' => now()->subDay()]);
        $activeOrg = $this->createOrganization($user);

        $expiredProject = Project::create([
            'organization_id' => $expiredOrg->id,
            'project_code' => 'PRJ-EXP01',
            'name' => 'Expired Org Project',
            'created_by_id' => $user->id,
        ]);
        $activeProject = Project::create([
            'organization_id' => $activeOrg->id,
            'project_code' => 'PRJ-ACT01',
            'name' => 'Active Org Project',
            'created_by_id' => $user->id,
        ]);
        ProjectMember::create(['project_id' => $expiredProject->id, 'user_id' => $user->id, 'role' => 'ADMIN']);
        ProjectMember::create(['project_id' => $activeProject->id, 'user_id' => $user->id, 'role' => 'ADMIN']);

        $this->actingAs($user)
            ->get(route('projects.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->has('projects', 1)
                ->where('projects.0.id', $activeProject->id)
                ->has('organizations', 1)
                ->where('organizations.0.id', $activeOrg->id)
            );
    }

    public function test_legacy_project_without_organization_can_be_deleted(): void
    {
        $admin = User::factory()->create();
        $project = Project::create([
            'organization_id' => null,
            'project_code' => 'PRJ-LEG01',
            'name' => 'Legacy Project',
            'created_by_id' => $admin->id,
        ]);
        ProjectMember::create(['project_id' => $project->id, 'user_id' => $admin->id, 'role' => 'ADMIN']);

        $this->actingAs($admin)
            ->delete(route('projects.destroy', $project->id))
            ->assertRedirect(route('projects.index'));

        $this->assertDatabaseMissing('projects', ['id' => $project->id]);
    }

    private function createOrganization(User $user): Organization
    {
        $organization = Organization::create([
            'name' => 'Test Organization',
            'created_by_id' => $user->id,
        ]);

        OrganizationMember::create([
            'organization_id' => $organization->id,
            'user_id' => $user->id,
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
}
