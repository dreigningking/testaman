<?php

namespace Tests\Feature;

use App\Models\Page;
use App\Models\Project;
use App\Models\ProjectMember;
use App\Models\TestPath;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class TestPathTest extends TestCase
{
    use RefreshDatabase;

    public function test_project_admin_can_create_a_path_and_reorder_its_pages(): void
    {
        $admin = User::factory()->create();
        $admin->markEmailAsVerified();
        $project = $this->createProject($admin);
        $firstPage = Page::create(['project_id' => $project->id, 'title' => 'Homepage', 'display_order' => 1]);
        $secondPage = Page::create(['project_id' => $project->id, 'title' => 'Checkout', 'display_order' => 2]);

        $this->actingAs($admin)->post(route('projects.paths.store', $project->id), [
            'name' => 'New customer journey',
        ])->assertRedirect();

        $path = TestPath::firstOrFail();

        $this->actingAs($admin)->post(route('projects.paths.pages.attach', [$project->id, $path->id]), [
            'page_id' => $firstPage->id,
        ])->assertRedirect();
        $this->actingAs($admin)->post(route('projects.paths.pages.attach', [$project->id, $path->id]), [
            'page_id' => $secondPage->id,
        ])->assertRedirect();

        $this->actingAs($admin)->put(route('projects.paths.pages.reorder', [$project->id, $path->id]), [
            'orders' => [
                ['id' => $secondPage->id],
                ['id' => $firstPage->id],
            ],
        ])->assertRedirect();

        $this->assertDatabaseHas('test_path_pages', [
            'test_path_id' => $path->id,
            'page_id' => $secondPage->id,
            'display_order' => 1,
        ]);
        $this->assertDatabaseHas('test_path_pages', [
            'test_path_id' => $path->id,
            'page_id' => $firstPage->id,
            'display_order' => 2,
        ]);
    }

    public function test_tester_cannot_create_a_path(): void
    {
        $admin = User::factory()->create();
        $tester = User::factory()->create();
        $admin->markEmailAsVerified();
        $tester->markEmailAsVerified();
        $project = $this->createProject($admin);
        ProjectMember::create([
            'project_id' => $project->id,
            'user_id' => $tester->id,
            'role' => 'TESTER',
        ]);

        $this->actingAs($tester)->post(route('projects.paths.store', $project->id), [
            'name' => 'Unauthorized path',
        ])->assertForbidden();

        $this->assertDatabaseCount('test_paths', 0);
    }

    public function test_path_cannot_attach_a_page_from_another_project(): void
    {
        $admin = User::factory()->create();
        $admin->markEmailAsVerified();
        $project = $this->createProject($admin);
        $otherProject = Project::create([
            'project_code' => 'PRJ-OTHER',
            'name' => 'Other Project',
            'created_by_id' => $admin->id,
        ]);
        $page = Page::create(['project_id' => $otherProject->id, 'title' => 'Foreign Page']);
        $path = TestPath::create(['project_id' => $project->id, 'name' => 'Local path']);

        $this->actingAs($admin)->post(route('projects.paths.pages.attach', [$project->id, $path->id]), [
            'page_id' => $page->id,
        ])->assertSessionHasErrors('page_id');

        $this->assertDatabaseMissing('test_path_pages', [
            'test_path_id' => $path->id,
            'page_id' => $page->id,
        ]);
    }

    public function test_creating_a_path_notifies_other_project_members(): void
    {
        $admin = User::factory()->create();
        $tester = User::factory()->create();
        $project = $this->createProject($admin);
        ProjectMember::create([
            'project_id' => $project->id,
            'user_id' => $tester->id,
            'role' => 'TESTER',
        ]);

        $this->actingAs($admin)->post(route('projects.paths.store', $project->id), [
            'name' => 'Onboarding Flow',
        ])->assertRedirect();

        $this->assertDatabaseHas('notifications', [
            'user_id' => $tester->id,
            'title' => 'New Testing Path Added',
        ]);
        $this->assertDatabaseMissing('notifications', [
            'user_id' => $admin->id,
            'title' => 'New Testing Path Added',
        ]);
    }

    private function createProject(User $admin): Project
    {
        $project = Project::create([
            'project_code' => 'PRJ-'.strtoupper(str()->random(5)),
            'name' => 'Path Test Project',
            'created_by_id' => $admin->id,
        ]);

        ProjectMember::create([
            'project_id' => $project->id,
            'user_id' => $admin->id,
            'role' => 'ADMIN',
        ]);

        return $project;
    }
}
