<?php

namespace Tests\Feature;

use App\Models\Project;
use App\Models\ProjectMember;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ProjectMemberTest extends TestCase
{
    use RefreshDatabase;

    public function test_project_tester_cannot_invite_or_change_project_members(): void
    {
        $admin = User::factory()->create();
        $admin->markEmailAsVerified();
        $tester = User::factory()->create();
        $tester->markEmailAsVerified();
        $project = $this->createProject($admin);
        $testerMembership = ProjectMember::create([
            'project_id' => $project->id,
            'user_id' => $tester->id,
            'role' => 'TESTER',
        ]);
        $otherMember = User::factory()->create();
        $membershipToChange = ProjectMember::create([
            'project_id' => $project->id,
            'user_id' => $otherMember->id,
            'role' => 'DEVELOPER',
        ]);

        $this->actingAs($tester)->post(route('projects.members.invite', $project->id), [
            'email' => 'new-tester@example.com',
            'role' => 'TESTER',
        ])->assertForbidden();

        $this->actingAs($tester)->patch(route('projects.members.role', [$project->id, $membershipToChange->id]), [
            'role' => 'ADMIN',
        ])->assertForbidden();

        $this->assertDatabaseHas('project_members', [
            'id' => $testerMembership->id,
            'role' => 'TESTER',
        ]);
        $this->assertDatabaseHas('project_members', [
            'id' => $membershipToChange->id,
            'role' => 'DEVELOPER',
        ]);
    }

    public function test_project_admin_cannot_change_a_member_of_another_project(): void
    {
        $admin = User::factory()->create();
        $admin->markEmailAsVerified();
        $project = $this->createProject($admin);
        $otherProject = $this->createProject(User::factory()->create());
        $otherMember = User::factory()->create();
        $foreignMembership = ProjectMember::create([
            'project_id' => $otherProject->id,
            'user_id' => $otherMember->id,
            'role' => 'TESTER',
        ]);

        $this->actingAs($admin)
            ->patch(route('projects.members.role', [$project->id, $foreignMembership->id]), [
                'role' => 'ADMIN',
            ])
            ->assertNotFound();

        $this->assertDatabaseHas('project_members', [
            'id' => $foreignMembership->id,
            'role' => 'TESTER',
        ]);
    }

    public function test_project_cannot_be_left_without_an_admin(): void
    {
        $admin = User::factory()->create();
        $admin->markEmailAsVerified();
        $project = $this->createProject($admin);
        $adminMembership = ProjectMember::where('project_id', $project->id)
            ->where('user_id', $admin->id)
            ->firstOrFail();

        $this->actingAs($admin)
            ->from(route('projects.members.index', $project->id))
            ->patch(route('projects.members.role', [$project->id, $adminMembership->id]), [
                'role' => 'TESTER',
            ])
            ->assertSessionHasErrors('role');

        $this->assertDatabaseHas('project_members', [
            'id' => $adminMembership->id,
            'role' => 'ADMIN',
        ]);
    }

    private function createProject(User $admin): Project
    {
        $project = Project::create([
            'project_code' => 'PRJ-'.strtoupper(str()->random(8)),
            'name' => 'Member Test Project',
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
