<?php

namespace Tests\Feature;

use App\Models\Page;
use App\Models\Project;
use App\Models\ProjectMember;
use App\Models\TesterProfile;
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
        $testerProfile = $this->createPersonalProfile($tester);
        $path = TestPath::create(['project_id' => $project->id, 'name' => 'Checkout']);
        $page = Page::create(['project_id' => $project->id, 'title' => 'Cart']);
        $path->pages()->attach($page->id, ['display_order' => 1]);

        $response = $this->actingAs($tester)->post(route('test-sessions.start', $project->id), [
            'test_profile_id' => $profile->id,
            'tester_profile_id' => $testerProfile->id,
            'test_path_id' => $path->id,
            'detected_screen_width' => 1440,
            'detected_screen_height' => 900,
        ]);

        $session = TestSession::firstOrFail();
        $response->assertRedirect(route('test-sessions.runner', $session->id));
        $this->assertDatabaseHas('test_sessions', [
            'id' => $session->id,
            'project_id' => $project->id,
            'test_path_id' => $path->id,
            'test_profile_id' => $profile->id,
            'tester_profile_id' => $testerProfile->id,
            'detected_screen_width' => 1440,
            'detected_screen_height' => 900,
            'current_page_id' => $page->id,
            'user_id' => $tester->id,
            'status' => 'IN_PROGRESS',
        ]);
    }

    public function test_tester_cannot_start_session_with_mismatched_personal_profile(): void
    {
        $tester = User::factory()->create();
        $project = $this->createProject($tester, 'TESTER');
        $projectProfile = $this->createProfile($project, $tester, [
            'device_type' => 'Laptop',
            'operating_system' => 'Windows',
            'browser' => 'Chrome',
            'language' => 'English',
        ]);
        $mismatchedPersonalProfile = $this->createPersonalProfile($tester, [
            'device_type' => 'Laptop',
            'operating_system' => 'macOS',
            'browser' => 'Safari',
            'language' => 'English',
        ]);
        $path = TestPath::create(['project_id' => $project->id, 'name' => 'Checkout']);
        $page = Page::create(['project_id' => $project->id, 'title' => 'Cart']);
        $path->pages()->attach($page->id, ['display_order' => 1]);

        $this->actingAs($tester)
            ->from(route('projects.paths.index', $project->id))
            ->post(route('test-sessions.start', $project->id), [
                'test_profile_id' => $projectProfile->id,
                'tester_profile_id' => $mismatchedPersonalProfile->id,
                'test_path_id' => $path->id,
            ])
            ->assertSessionHasErrors('tester_profile_id');

        $this->assertDatabaseCount('test_sessions', 0);
    }

    public function test_tester_cannot_start_session_when_live_screen_size_violates_project_requirement(): void
    {
        $tester = User::factory()->create();
        $project = $this->createProject($tester, 'TESTER');
        $projectProfile = $this->createProfile($project, $tester, [
            'device_type' => 'Laptop',
            'operating_system' => 'Any',
            'browser' => 'Any',
            'language' => 'Any',
            'min_screen_width' => 1280,
            'max_screen_width' => 1920,
            'min_screen_height' => 720,
            'max_screen_height' => 1200,
        ]);
        $personalProfile = $this->createPersonalProfile($tester, [
            'device_type' => 'Laptop',
            'operating_system' => 'Linux',
            'browser' => 'Firefox',
            'language' => 'French',
            'screen_width' => 1440,
            'screen_height' => 900,
        ]);
        $path = TestPath::create(['project_id' => $project->id, 'name' => 'Desktop Layout']);
        $page = Page::create(['project_id' => $project->id, 'title' => 'Dashboard']);
        $path->pages()->attach($page->id, ['display_order' => 1]);

        // Live screen is too narrow even though saved profile matches
        $this->actingAs($tester)
            ->from(route('projects.paths.index', $project->id))
            ->post(route('test-sessions.start', $project->id), [
                'test_profile_id' => $projectProfile->id,
                'tester_profile_id' => $personalProfile->id,
                'test_path_id' => $path->id,
                'detected_screen_width' => 390,
                'detected_screen_height' => 844,
            ])
            ->assertSessionHasErrors('tester_profile_id');

        $this->assertDatabaseCount('test_sessions', 0);

        // Live screen within bounds succeeds (also verifies 'Any' wildcards work)
        $response = $this->actingAs($tester)->post(route('test-sessions.start', $project->id), [
            'test_profile_id' => $projectProfile->id,
            'tester_profile_id' => $personalProfile->id,
            'test_path_id' => $path->id,
            'detected_screen_width' => 1440,
            'detected_screen_height' => 900,
        ]);

        $session = TestSession::firstOrFail();
        $response->assertRedirect(route('test-sessions.runner', $session->id));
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

    public function test_tester_can_discard_an_active_test_session(): void
    {
        $tester = User::factory()->create();
        $project = $this->createProject($tester, 'TESTER');
        $profile = $this->createProfile($project, $tester);
        $path = TestPath::create(['project_id' => $project->id, 'name' => 'Checkout']);
        $page = Page::create(['project_id' => $project->id, 'title' => 'Cart']);
        $path->pages()->attach($page->id, ['display_order' => 1]);
        $session = $this->createSession($project, $tester, $profile, $path, $page);

        $this->actingAs($tester)
            ->post(route('test-sessions.abandon', $session->id))
            ->assertRedirect(route('projects.paths.index', $project->id));

        $this->assertDatabaseHas('test_sessions', [
            'id' => $session->id,
            'status' => 'ABANDONED',
        ]);
    }

    public function test_completing_a_session_redirects_back_to_project_paths(): void
    {
        $tester = User::factory()->create();
        $project = $this->createProject($tester, 'TESTER');
        $profile = $this->createProfile($project, $tester);
        $path = TestPath::create(['project_id' => $project->id, 'name' => 'Checkout']);
        $page = Page::create(['project_id' => $project->id, 'title' => 'Cart']);
        $path->pages()->attach($page->id, ['display_order' => 1]);
        $session = $this->createSession($project, $tester, $profile, $path, $page);

        $this->actingAs($tester)
            ->post(route('test-sessions.complete', $session->id))
            ->assertRedirect(route('projects.paths.index', $project->id));

        $this->assertDatabaseHas('test_sessions', [
            'id' => $session->id,
            'status' => 'COMPLETED',
        ]);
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

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function createProfile(Project $project, User $owner, array $overrides = []): TestProfile
    {
        return TestProfile::create(array_merge([
            'project_id' => $project->id,
            'user_id' => $owner->id,
            'device_type' => 'Laptop',
            'operating_system' => 'Windows',
            'browser' => 'Chrome',
            'language' => 'English',
            'currency' => 'USD',
        ], $overrides));
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function createPersonalProfile(User $owner, array $overrides = []): TesterProfile
    {
        return TesterProfile::create(array_merge([
            'user_id' => $owner->id,
            'name' => 'My Windows Laptop',
            'device_type' => 'Laptop',
            'operating_system' => 'Windows',
            'browser' => 'Chrome',
            'language' => 'English',
            'currency' => 'USD',
            'screen_width' => 1440,
            'screen_height' => 900,
        ], $overrides));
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
