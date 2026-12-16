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
