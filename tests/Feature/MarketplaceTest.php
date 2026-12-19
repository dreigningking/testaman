<?php

namespace Tests\Feature;

use App\Models\Notification;
use App\Models\Organization;
use App\Models\OrganizationMember;
use App\Models\OrganizationSubscription;
use App\Models\Project;
use App\Models\ProjectMember;
use App\Models\ProjectTesterApplication;
use App\Models\SubscriptionPlan;
use App\Models\TesterProfile;
use App\Models\TestProfile;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class MarketplaceTest extends TestCase
{
    use RefreshDatabase;

    public function test_projects_default_to_closed_for_testers_and_hidden_from_marketplace(): void
    {
        $admin = User::factory()->create();
        $tester = User::factory()->create();
        $organization = $this->createOrganization($admin);

        $this->actingAs($admin)->post(route('projects.store'), [
            'organization_id' => $organization->id,
            'name' => 'Private Internal App',
        ])->assertRedirect();

        $project = Project::where('name', 'Private Internal App')->firstOrFail();
        $this->assertFalse($project->is_open_to_testers);
        $this->assertFalse($project->auto_approve_testers);

        $this->createProjectProfile($project, $admin);
        $this->createPersonalProfile($tester);

        $this->actingAs($tester)
            ->get(route('marketplace.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Marketplace/Index')
                ->has('projects', 0)
            );
    }

    public function test_marketplace_shows_only_open_matching_projects_with_available_org_seats_and_hides_credentials(): void
    {
        $admin = User::factory()->create();
        $tester = User::factory()->create();
        $openOrg = $this->createOrganization($admin, 'Open Org');
        $fullOrg = $this->createOrganization($admin, 'Full Org');
        $expiredOrg = $this->createOrganization($admin, 'Expired Org', active: false);

        // Fill free plan seats (3 members total: 1 admin + 2 members)
        $this->fillOrganizationSeats($fullOrg, 2);

        $matchingProject = $this->createProject($openOrg, $admin, [
            'name' => 'Matching Open Project',
            'is_open_to_testers' => true,
        ]);
        $this->createProjectProfile($matchingProject, $admin, [
            'device_type' => 'Laptop',
            'operating_system' => 'Windows',
            'browser' => 'Chrome',
            'language' => 'English',
            'min_screen_width' => 1280,
            'max_screen_width' => 1920,
            'test_credentials' => ['email' => 'secret@example.com', 'password' => 'TopSecret123!'],
        ]);

        $mismatchedProject = $this->createProject($openOrg, $admin, [
            'name' => 'Android Only Project',
            'is_open_to_testers' => true,
        ]);
        $this->createProjectProfile($mismatchedProject, $admin, [
            'device_type' => 'Mobile Phone',
            'operating_system' => 'Android',
            'browser' => 'Chrome',
            'language' => 'English',
        ]);

        $fullSeatsProject = $this->createProject($fullOrg, $admin, [
            'name' => 'Full Org Project',
            'is_open_to_testers' => true,
        ]);
        $this->createProjectProfile($fullSeatsProject, $admin);

        $expiredProject = $this->createProject($expiredOrg, $admin, [
            'name' => 'Expired Org Project',
            'is_open_to_testers' => true,
        ]);
        $this->createProjectProfile($expiredProject, $admin);

        $this->createPersonalProfile($tester, [
            'device_type' => 'Laptop',
            'operating_system' => 'Windows',
            'browser' => 'Chrome',
            'language' => 'English',
            'screen_width' => 1440,
            'screen_height' => 900,
        ]);

        $this->actingAs($tester)
            ->get(route('marketplace.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Marketplace/Index')
                ->has('projects', 1)
                ->where('projects.0.id', $matchingProject->id)
                ->where('projects.0.name', 'Matching Open Project')
                ->missing('projects.0.matches.0.project_profile.test_credentials')
            );
    }

    public function test_tester_cannot_apply_with_mismatched_profile_or_to_full_organization(): void
    {
        $admin = User::factory()->create();
        $tester = User::factory()->create();
        $openOrg = $this->createOrganization($admin, 'Open Org');
        $fullOrg = $this->createOrganization($admin, 'Full Org');
        $this->fillOrganizationSeats($fullOrg, 2);

        $openProject = $this->createProject($openOrg, $admin, ['is_open_to_testers' => true]);
        $windowsProfile = $this->createProjectProfile($openProject, $admin, [
            'device_type' => 'Laptop',
            'operating_system' => 'Windows',
            'browser' => 'Chrome',
        ]);
        $macPersonal = $this->createPersonalProfile($tester, [
            'device_type' => 'Laptop',
            'operating_system' => 'macOS',
            'browser' => 'Safari',
        ]);
        $windowsPersonal = $this->createPersonalProfile($tester, [
            'device_type' => 'Laptop',
            'operating_system' => 'Windows',
            'browser' => 'Chrome',
        ]);

        // Mismatched profile rejected
        $this->actingAs($tester)
            ->from(route('marketplace.index'))
            ->post(route('marketplace.apply', $openProject->id), [
                'test_profile_id' => $windowsProfile->id,
                'tester_profile_id' => $macPersonal->id,
            ])
            ->assertSessionHasErrors('tester_profile_id');

        // Full organization rejected even with matching profile
        $fullProject = $this->createProject($fullOrg, $admin, ['is_open_to_testers' => true]);
        $fullProjectProfile = $this->createProjectProfile($fullProject, $admin);

        $this->actingAs($tester)
            ->from(route('marketplace.index'))
            ->post(route('marketplace.apply', $fullProject->id), [
                'test_profile_id' => $fullProjectProfile->id,
                'tester_profile_id' => $windowsPersonal->id,
            ])
            ->assertSessionHasErrors('application');

        $this->assertDatabaseCount('project_tester_applications', 0);
    }

    public function test_manual_approval_workflow_allows_apply_approve_reject_and_withdraw(): void
    {
        $admin = User::factory()->create();
        $tester = User::factory()->create();
        $secondTester = User::factory()->create();
        $thirdTester = User::factory()->create();
        $organization = $this->createOrganization($admin);

        $project = $this->createProject($organization, $admin, [
            'is_open_to_testers' => true,
            'auto_approve_testers' => false,
        ]);
        $projectProfile = $this->createProjectProfile($project, $admin);
        $testerProfile = $this->createPersonalProfile($tester);
        $secondProfile = $this->createPersonalProfile($secondTester);
        $thirdProfile = $this->createPersonalProfile($thirdTester);

        // 1. Tester applies -> PENDING and admin notified
        $this->actingAs($tester)
            ->post(route('marketplace.apply', $project->id), [
                'test_profile_id' => $projectProfile->id,
                'tester_profile_id' => $testerProfile->id,
                'message' => 'Experienced QA on Windows Chrome.',
            ])
            ->assertRedirect();

        $application = ProjectTesterApplication::where('user_id', $tester->id)->firstOrFail();
        $this->assertEquals('PENDING', $application->status);
        $this->assertTrue(
            Notification::where('user_id', $admin->id)->where('title', 'New Tester Application')->exists()
        );

        // 2. Admin approves -> org MEMBER + project TESTER created and tester notified
        $this->actingAs($admin)
            ->post(route('projects.applications.approve', [$project->id, $application->id]))
            ->assertRedirect();

        $application->refresh();
        $this->assertEquals('APPROVED', $application->status);
        $this->assertEquals($admin->id, $application->reviewed_by_id);
        $this->assertDatabaseHas('organization_members', [
            'organization_id' => $organization->id,
            'user_id' => $tester->id,
            'role' => 'MEMBER',
        ]);
        $this->assertDatabaseHas('project_members', [
            'project_id' => $project->id,
            'user_id' => $tester->id,
            'role' => 'TESTER',
        ]);
        $this->assertTrue(
            Notification::where('user_id', $tester->id)->where('title', 'Tester Application Approved')->exists()
        );

        // 3. Second tester applies and Admin rejects
        $this->actingAs($secondTester)->post(route('marketplace.apply', $project->id), [
            'test_profile_id' => $projectProfile->id,
            'tester_profile_id' => $secondProfile->id,
        ]);
        $secondApp = ProjectTesterApplication::where('user_id', $secondTester->id)->firstOrFail();

        $this->actingAs($admin)
            ->post(route('projects.applications.reject', [$project->id, $secondApp->id]))
            ->assertRedirect();

        $secondApp->refresh();
        $this->assertEquals('REJECTED', $secondApp->status);
        $this->assertDatabaseMissing('project_members', [
            'project_id' => $project->id,
            'user_id' => $secondTester->id,
        ]);

        // 4. Third tester applies and withdraws
        $this->actingAs($thirdTester)->post(route('marketplace.apply', $project->id), [
            'test_profile_id' => $projectProfile->id,
            'tester_profile_id' => $thirdProfile->id,
        ]);
        $thirdApp = ProjectTesterApplication::where('user_id', $thirdTester->id)->firstOrFail();

        $this->actingAs($thirdTester)
            ->post(route('marketplace.withdraw', $thirdApp->id))
            ->assertRedirect();

        $thirdApp->refresh();
        $this->assertEquals('WITHDRAWN', $thirdApp->status);
    }

    public function test_auto_approve_project_immediately_enrolls_matching_tester_and_respects_seat_limit(): void
    {
        $admin = User::factory()->create();
        $tester = User::factory()->create();
        $organization = $this->createOrganization($admin);

        $project = $this->createProject($organization, $admin, [
            'is_open_to_testers' => true,
            'auto_approve_testers' => true,
        ]);
        $projectProfile = $this->createProjectProfile($project, $admin, [
            'device_type' => 'Any',
            'operating_system' => 'Any',
            'browser' => 'Any',
            'language' => 'Any',
        ]);
        $testerProfile = $this->createPersonalProfile($tester);

        $this->actingAs($tester)
            ->post(route('marketplace.apply', $project->id), [
                'test_profile_id' => $projectProfile->id,
                'tester_profile_id' => $testerProfile->id,
            ])
            ->assertRedirect(route('projects.paths.index', $project->id));

        $this->assertDatabaseHas('project_tester_applications', [
            'project_id' => $project->id,
            'user_id' => $tester->id,
            'status' => 'APPROVED',
        ]);
        $this->assertDatabaseHas('organization_members', [
            'organization_id' => $organization->id,
            'user_id' => $tester->id,
            'role' => 'MEMBER',
        ]);
        $this->assertDatabaseHas('project_members', [
            'project_id' => $project->id,
            'user_id' => $tester->id,
            'role' => 'TESTER',
        ]);

        // Fill remaining 1 seat so org reaches limit of 3
        $this->fillOrganizationSeats($organization, 1);

        $lateTester = User::factory()->create();
        $lateProfile = $this->createPersonalProfile($lateTester);

        $this->actingAs($lateTester)
            ->from(route('marketplace.index'))
            ->post(route('marketplace.apply', $project->id), [
                'test_profile_id' => $projectProfile->id,
                'tester_profile_id' => $lateProfile->id,
            ])
            ->assertSessionHasErrors('application');

        $this->assertDatabaseMissing('project_members', [
            'project_id' => $project->id,
            'user_id' => $lateTester->id,
        ]);
    }

    public function test_approving_pending_application_fails_if_organization_seats_became_full(): void
    {
        $admin = User::factory()->create();
        $tester = User::factory()->create();
        $organization = $this->createOrganization($admin);

        $project = $this->createProject($organization, $admin, [
            'is_open_to_testers' => true,
            'auto_approve_testers' => false,
        ]);
        $projectProfile = $this->createProjectProfile($project, $admin);
        $testerProfile = $this->createPersonalProfile($tester);

        $this->actingAs($tester)->post(route('marketplace.apply', $project->id), [
            'test_profile_id' => $projectProfile->id,
            'tester_profile_id' => $testerProfile->id,
        ]);
        $application = ProjectTesterApplication::firstOrFail();

        // Fill all remaining seats before admin clicks Approve
        $this->fillOrganizationSeats($organization, 2);

        $this->actingAs($admin)
            ->from(route('projects.members.index', $project->id))
            ->post(route('projects.applications.approve', [$project->id, $application->id]))
            ->assertSessionHasErrors('application');

        $application->refresh();
        $this->assertEquals('PENDING', $application->status);
        $this->assertDatabaseMissing('project_members', [
            'project_id' => $project->id,
            'user_id' => $tester->id,
        ]);
    }

    public function test_approving_application_fails_if_tester_edited_profile_to_no_longer_match(): void
    {
        $admin = User::factory()->create();
        $tester = User::factory()->create();
        $organization = $this->createOrganization($admin);

        $project = $this->createProject($organization, $admin, [
            'is_open_to_testers' => true,
            'auto_approve_testers' => false,
        ]);
        $projectProfile = $this->createProjectProfile($project, $admin, [
            'device_type' => 'Laptop',
            'operating_system' => 'Windows',
            'browser' => 'Chrome',
        ]);
        $testerProfile = $this->createPersonalProfile($tester, [
            'device_type' => 'Laptop',
            'operating_system' => 'Windows',
            'browser' => 'Chrome',
        ]);

        $this->actingAs($tester)->post(route('marketplace.apply', $project->id), [
            'test_profile_id' => $projectProfile->id,
            'tester_profile_id' => $testerProfile->id,
        ])->assertRedirect();

        $application = ProjectTesterApplication::firstOrFail();

        // Tester changes OS after applying
        $testerProfile->update(['operating_system' => 'macOS']);

        $this->actingAs($admin)
            ->from(route('projects.members.index', $project->id))
            ->post(route('projects.applications.approve', [$project->id, $application->id]))
            ->assertSessionHasErrors('application');

        $application->refresh();
        $this->assertEquals('PENDING', $application->status);
        $this->assertDatabaseMissing('project_members', [
            'project_id' => $project->id,
            'user_id' => $tester->id,
        ]);
    }

    private function createOrganization(User $admin, string $name = 'Crowdsourcing Org', bool $active = true): Organization
    {
        $organization = Organization::create([
            'name' => $name,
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
            'provider' => $active ? 'free' : 'stripe',
            'status' => $active ? 'active' : 'expired',
            'current_period_end' => $active ? null : now()->subDay(),
        ]);

        return $organization;
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function createProject(Organization $organization, User $admin, array $overrides = []): Project
    {
        $project = Project::create(array_merge([
            'organization_id' => $organization->id,
            'project_code' => 'PRJ-'.strtoupper(str()->random(8)),
            'name' => 'Marketplace Test Project',
            'created_by_id' => $admin->id,
            'is_open_to_testers' => false,
            'auto_approve_testers' => false,
        ], $overrides));

        ProjectMember::create([
            'project_id' => $project->id,
            'user_id' => $admin->id,
            'role' => 'ADMIN',
        ]);

        return $project;
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function createProjectProfile(Project $project, User $owner, array $overrides = []): TestProfile
    {
        return TestProfile::create(array_merge([
            'project_id' => $project->id,
            'user_id' => $owner->id,
            'name' => 'Windows Chrome Target',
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

    private function fillOrganizationSeats(Organization $organization, int $additionalMembers): void
    {
        for ($i = 0; $i < $additionalMembers; $i++) {
            $member = User::factory()->create();
            OrganizationMember::create([
                'organization_id' => $organization->id,
                'user_id' => $member->id,
                'role' => 'MEMBER',
            ]);
        }
    }
}
