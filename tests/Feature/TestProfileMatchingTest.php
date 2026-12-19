<?php

namespace Tests\Feature;

use App\Models\Organization;
use App\Models\OrganizationMember;
use App\Models\OrganizationSubscription;
use App\Models\Page;
use App\Models\Project;
use App\Models\ProjectMember;
use App\Models\SubscriptionPlan;
use App\Models\TesterProfile;
use App\Models\TestPath;
use App\Models\TestProfile;
use App\Models\TestSession;
use App\Models\User;
use App\Services\TestProfileMatcher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class TestProfileMatchingTest extends TestCase
{
    use RefreshDatabase;

    public function test_personal_profile_rejects_any_wildcards_and_stores_screen_dimensions(): void
    {
        $tester = User::factory()->create();

        $this->actingAs($tester)
            ->post(route('test-profiles.store'), [
                'name' => 'Invalid Wildcard Profile',
                'device_type' => 'Any',
                'operating_system' => 'Any',
                'browser' => 'Any',
                'language' => 'Any',
            ])
            ->assertSessionHasErrors(['device_type', 'operating_system', 'browser', 'language']);

        $this->actingAs($tester)
            ->post(route('test-profiles.store'), [
                'name' => 'Work MacBook',
                'device_type' => 'Laptop',
                'operating_system' => 'macOS',
                'browser' => 'Chrome',
                'language' => 'English',
                'currency' => 'USD',
                'screen_width' => 1728,
                'screen_height' => 1117,
            ])
            ->assertRedirect();

        $this->assertDatabaseHas('tester_profiles', [
            'user_id' => $tester->id,
            'name' => 'Work MacBook',
            'screen_width' => 1728,
            'screen_height' => 1117,
        ]);
        $this->assertDatabaseCount('test_profiles', 0);

        $testerProfile = TesterProfile::firstOrFail();

        $this->actingAs($tester)
            ->put(route('test-profiles.update', $testerProfile->id), [
                'name' => 'Updated MacBook',
                'device_type' => 'Laptop',
                'operating_system' => 'macOS',
                'browser' => 'Safari',
                'language' => 'English',
                'currency' => 'USD',
                'screen_width' => 1512,
                'screen_height' => 982,
            ])
            ->assertRedirect();

        $this->assertDatabaseHas('tester_profiles', [
            'id' => $testerProfile->id,
            'name' => 'Updated MacBook',
            'browser' => 'Safari',
            'screen_width' => 1512,
        ]);

        $this->actingAs($tester)
            ->delete(route('test-profiles.destroy', $testerProfile->id))
            ->assertRedirect();

        $this->assertDatabaseMissing('tester_profiles', ['id' => $testerProfile->id]);
    }

    public function test_project_profile_supports_any_wildcards_screen_bounds_custom_params_and_hidden_encrypted_credentials(): void
    {
        $admin = User::factory()->create();
        $tester = User::factory()->create();
        $project = Project::create([
            'project_code' => 'PRJ-PROF1',
            'name' => 'Profile Creds Project',
            'created_by_id' => $admin->id,
        ]);
        ProjectMember::create(['project_id' => $project->id, 'user_id' => $admin->id, 'role' => 'ADMIN']);
        ProjectMember::create(['project_id' => $project->id, 'user_id' => $tester->id, 'role' => 'TESTER']);

        $this->actingAs($admin)
            ->post(route('projects.test-profiles.store', $project->id), [
                'name' => 'Any Desktop Browser',
                'device_type' => 'Laptop',
                'operating_system' => 'Any',
                'browser' => 'Any',
                'language' => 'English',
                'currency' => 'USD',
                'min_screen_width' => 1280,
                'max_screen_width' => 2560,
                'min_screen_height' => 720,
                'max_screen_height' => 1600,
                'custom_parameters' => [
                    ['key' => 'region', 'value' => 'EU'],
                    ['key' => 'account_tier', 'value' => 'Pro'],
                ],
                'test_credentials' => [
                    'email' => 'qa-account@example.com',
                    'password' => 'SecretPass!99',
                    'notes' => 'Use 2FA code 000000',
                ],
            ])
            ->assertRedirect();

        $profile = TestProfile::where('project_id', $project->id)->firstOrFail();
        $this->assertEquals([
            ['key' => 'region', 'value' => 'EU'],
            ['key' => 'account_tier', 'value' => 'Pro'],
        ], $profile->custom_parameters);
        $this->assertEquals('qa-account@example.com', $profile->test_credentials['email']);

        // Credentials visible to ADMIN on project profile page
        $this->actingAs($admin)
            ->get(route('projects.test-profiles.index', $project->id))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('profiles.0.test_credentials.email', 'qa-account@example.com')
            );

        // Credentials hidden from TESTER on project profile page
        $this->actingAs($tester)
            ->get(route('projects.test-profiles.index', $project->id))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->missing('profiles.0.test_credentials')
            );

        // Credentials ARE exposed to TESTER inside their active test session runner
        $pageModel = Page::create(['project_id' => $project->id, 'title' => 'Login']);
        $path = TestPath::create(['project_id' => $project->id, 'name' => 'Auth']);
        $path->pages()->attach($pageModel->id, ['display_order' => 1]);
        $session = TestSession::create([
            'session_code' => 'SES-CRED1',
            'project_id' => $project->id,
            'test_path_id' => $path->id,
            'user_id' => $tester->id,
            'test_profile_id' => $profile->id,
            'current_page_id' => $pageModel->id,
            'status' => 'IN_PROGRESS',
        ]);

        $this->actingAs($tester)
            ->get(route('test-sessions.runner', $session->id))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('session.test_profile.test_credentials.email', 'qa-account@example.com')
                ->where('session.test_profile.test_credentials.password', 'SecretPass!99')
            );
    }

    public function test_matcher_evaluates_exact_values_wildcards_and_screen_bounds(): void
    {
        $matcher = app(TestProfileMatcher::class);

        $requirement = new TestProfile([
            'device_type' => 'Mobile Phone',
            'operating_system' => 'Android',
            'browser' => 'Any',
            'language' => 'English',
            'min_screen_width' => 360,
            'max_screen_width' => 450,
            'min_screen_height' => 640,
            'max_screen_height' => 950,
        ]);

        $matchingPhone = new TesterProfile([
            'device_type' => 'mobile phone',
            'operating_system' => 'android',
            'browser' => 'Opera',
            'language' => 'english',
            'screen_width' => 412,
            'screen_height' => 915,
        ]);

        $iosPhone = new TesterProfile([
            'device_type' => 'Mobile Phone',
            'operating_system' => 'iOS',
            'browser' => 'Safari',
            'language' => 'English',
            'screen_width' => 390,
            'screen_height' => 844,
        ]);

        $this->assertTrue($matcher->matches($requirement, $matchingPhone, 412, 915, true));
        $this->assertFalse($matcher->matches($requirement, $iosPhone, 390, 844, true));
        $this->assertFalse($matcher->matches($requirement, $matchingPhone, 1440, 900, true));
        $this->assertFalse($matcher->matches($requirement, $matchingPhone, null, null, true));
    }

    public function test_personal_tester_profile_routes_do_not_collide_with_expired_org_project_profile_ids(): void
    {
        $orgAdmin = User::factory()->create();
        $tester = User::factory()->create();

        $expiredOrg = Organization::create([
            'name' => 'Expired Org',
            'created_by_id' => $orgAdmin->id,
        ]);
        OrganizationMember::create([
            'organization_id' => $expiredOrg->id,
            'user_id' => $orgAdmin->id,
            'role' => 'ADMIN',
        ]);
        OrganizationSubscription::create([
            'organization_id' => $expiredOrg->id,
            'subscription_plan_id' => SubscriptionPlan::where('slug', 'free')->value('id'),
            'provider' => 'stripe',
            'status' => 'expired',
            'current_period_end' => now()->subDay(),
        ]);
        $expiredProject = Project::create([
            'organization_id' => $expiredOrg->id,
            'project_code' => 'PRJ-EXP1',
            'name' => 'Expired Project',
            'created_by_id' => $orgAdmin->id,
        ]);
        $projectProfile = TestProfile::create([
            'project_id' => $expiredProject->id,
            'user_id' => $orgAdmin->id,
            'device_type' => 'Laptop',
            'operating_system' => 'Windows',
            'language' => 'English',
            'currency' => 'USD',
        ]);

        $testerProfile = TesterProfile::create([
            'user_id' => $tester->id,
            'name' => 'Tester Laptop',
            'device_type' => 'Laptop',
            'operating_system' => 'Windows',
            'browser' => 'Chrome',
            'language' => 'English',
            'currency' => 'USD',
            'screen_width' => 1440,
            'screen_height' => 900,
        ]);

        // Both have ID 1 in their respective tables
        $this->assertSame($projectProfile->id, $testerProfile->id);

        $this->actingAs($tester)
            ->from(route('test-profiles.index'))
            ->put(route('test-profiles.update', $testerProfile->id), [
                'name' => 'Renamed Laptop',
                'device_type' => 'Laptop',
                'operating_system' => 'Windows',
                'browser' => 'Chrome',
                'language' => 'English',
                'currency' => 'USD',
                'screen_width' => 1440,
                'screen_height' => 900,
            ])
            ->assertRedirect(route('test-profiles.index'));

        $this->assertDatabaseHas('tester_profiles', [
            'id' => $testerProfile->id,
            'name' => 'Renamed Laptop',
        ]);

        $this->actingAs($tester)
            ->from(route('test-profiles.index'))
            ->delete(route('test-profiles.destroy', $testerProfile->id))
            ->assertRedirect(route('test-profiles.index'));

        $this->assertDatabaseMissing('tester_profiles', ['id' => $testerProfile->id]);
    }

    public function test_project_profile_accepts_max_only_screen_bounds_and_personal_rejects_uppercase_any(): void
    {
        $admin = User::factory()->create();
        $tester = User::factory()->create();
        $project = Project::create([
            'project_code' => 'PRJ-MAX1',
            'name' => 'Max Screen Project',
            'created_by_id' => $admin->id,
        ]);
        ProjectMember::create(['project_id' => $project->id, 'user_id' => $admin->id, 'role' => 'ADMIN']);

        $this->actingAs($admin)
            ->post(route('projects.test-profiles.store', $project->id), [
                'name' => 'Small Mobile Max Only',
                'device_type' => 'Mobile Phone',
                'operating_system' => 'Any',
                'browser' => 'Any',
                'language' => 'Any',
                'currency' => 'USD',
                'min_screen_width' => null,
                'max_screen_width' => 640,
                'min_screen_height' => null,
                'max_screen_height' => 960,
            ])
            ->assertSessionHasNoErrors()
            ->assertRedirect();

        $this->assertDatabaseHas('test_profiles', [
            'project_id' => $project->id,
            'name' => 'Small Mobile Max Only',
            'min_screen_width' => null,
            'max_screen_width' => 640,
            'max_screen_height' => 960,
        ]);

        $this->actingAs($tester)
            ->post(route('test-profiles.store'), [
                'device_type' => 'ANY',
                'operating_system' => 'Any',
                'browser' => 'aNy',
                'language' => 'ANY',
                'currency' => 'USD',
            ])
            ->assertSessionHasErrors(['device_type', 'operating_system', 'browser', 'language']);
    }
}
