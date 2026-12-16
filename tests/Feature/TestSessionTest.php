<?php

namespace Tests\Feature;

use App\Models\Page;
use App\Models\Project;
use App\Models\ProjectMember;
use App\Models\TestPath;
use App\Models\TestProfile;
use App\Models\TestSession;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class TestSessionTest extends TestCase
{
    use RefreshDatabase;

    public function test_tester_can_start_a_session_for_a_project_path_and_profile(): void
    {
        $tester = User::factory()->create();
        $tester->markEmailAsVerified();
        $project = $this->createProject($tester, 'TESTER');
        $profile = $this->createProfile($project, $tester);
        $path = TestPath::create(['project_id' => $project->id, 'name' => 'Checkout']);
        $page = Page::create(['project_id' => $project->id, 'title' => 'Cart']);
        $path->pages()->attach($page->id, ['display_order' => 1]);

        $response = $this->actingAs($tester)->post(route('test-sessions.start', $project->id), [
            'test_profile_id' => $profile->id,
            'test_path_id' => $path->id,
        ]);

        $session = TestSession::firstOrFail();
        $response->assertRedirect(route('test-sessions.runner', $session->id));
        $this->assertDatabaseHas('test_sessions', [
            'id' => $session->id,
            'project_id' => $project->id,
            'test_path_id' => $path->id,
            'test_profile_id' => $profile->id,
            'current_page_id' => $page->id,
            'user_id' => $tester->id,
            'status' => 'IN_PROGRESS',
        ]);
    }

    public function test_session_start_rejects_a_profile_from_another_project(): void
    {
        $tester = User::factory()->create();
        $tester->markEmailAsVerified();
        $project = $this->createProject($tester, 'TESTER');
        $otherProject = $this->createProject(User::factory()->create(), 'ADMIN');
        $profile = $this->createProfile($otherProject, $tester);
        $path = TestPath::create(['project_id' => $project->id, 'name' => 'Checkout']);

        $this->actingAs($tester)
            ->from(route('projects.paths.index', $project->id))
            ->post(route('test-sessions.start', $project->id), [
                'test_profile_id' => $profile->id,
                'test_path_id' => $path->id,
            ])
            ->assertSessionHasErrors('test_profile_id');

        $this->assertDatabaseCount('test_sessions', 0);
    }

    public function test_session_cannot_navigate_to_a_page_outside_its_path(): void
    {
        $tester = User::factory()->create();
        $tester->markEmailAsVerified();
        $project = $this->createProject($tester, 'TESTER');
        $profile = $this->createProfile($project, $tester);
        $path = TestPath::create(['project_id' => $project->id, 'name' => 'Checkout']);
        $pathPage = Page::create(['project_id' => $project->id, 'title' => 'Cart']);
        $otherPage = Page::create(['project_id' => $project->id, 'title' => 'Admin']);
        $path->pages()->attach($pathPage->id, ['display_order' => 1]);
        $session = $this->createSession($project, $tester, $profile, $path, $pathPage);

        $this->actingAs($tester)->post(route('test-sessions.navigate', $session->id), [
            'page_id' => $otherPage->id,
        ])->assertNotFound();

        $this->assertDatabaseHas('test_sessions', [
            'id' => $session->id,
            'current_page_id' => $pathPage->id,
        ]);
    }

    public function test_session_owner_is_required_to_access_the_runner(): void
    {
        $tester = User::factory()->create();
        $tester->markEmailAsVerified();
        $otherUser = User::factory()->create();
        $otherUser->markEmailAsVerified();
        $project = $this->createProject($tester, 'TESTER');
        $profile = $this->createProfile($project, $tester);
        $path = TestPath::create(['project_id' => $project->id, 'name' => 'Checkout']);
        $page = Page::create(['project_id' => $project->id, 'title' => 'Cart']);
        $path->pages()->attach($page->id, ['display_order' => 1]);
        $session = $this->createSession($project, $tester, $profile, $path, $page);

        $this->actingAs($otherUser)
            ->get(route('test-sessions.runner', $session->id))
            ->assertForbidden();
    }

    private function createProject(User $member, string $role): Project
    {
        $project = Project::create([
            'project_code' => 'PRJ-'.strtoupper(str()->random(8)),
            'name' => 'Session Test Project',
            'created_by_id' => $member->id,
        ]);

        ProjectMember::create([
            'project_id' => $project->id,
            'user_id' => $member->id,
            'role' => $role,
        ]);

        return $project;
    }

    private function createProfile(Project $project, User $owner): TestProfile
    {
        return TestProfile::create([
            'project_id' => $project->id,
            'user_id' => $owner->id,
            'device_type' => 'Laptop',
            'operating_system' => 'Windows',
            'language' => 'English',
            'currency' => 'USD',
        ]);
    }

    private function createSession(
        Project $project,
        User $owner,
        TestProfile $profile,
        TestPath $path,
        Page $page,
    ): TestSession {
        return TestSession::create([
            'session_code' => 'SES-'.strtoupper(str()->random(8)),
            'project_id' => $project->id,
            'test_path_id' => $path->id,
            'user_id' => $owner->id,
            'test_profile_id' => $profile->id,
            'current_page_id' => $page->id,
            'status' => 'IN_PROGRESS',
            'started_at' => now(),
            'last_activity_at' => now(),
        ]);
    }
}
