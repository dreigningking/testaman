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
use App\Models\TestSubmission;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class ProjectAndPathSlugsTest extends TestCase
{
    use RefreshDatabase;

    public function test_projects_and_paths_use_unique_slugs_and_reject_numeric_ids(): void
    {
        $admin = User::factory()->create();

        $firstProject = Project::create([
            'project_code' => 'PRJ-SLG1',
            'name' => 'Hayim Storefront',
            'created_by_id' => $admin->id,
        ]);
        $secondProject = Project::create([
            'project_code' => 'PRJ-SLG2',
            'name' => 'Hayim Storefront',
            'created_by_id' => $admin->id,
        ]);

        ProjectMember::create(['project_id' => $firstProject->id, 'user_id' => $admin->id, 'role' => 'ADMIN']);
        ProjectMember::create(['project_id' => $secondProject->id, 'user_id' => $admin->id, 'role' => 'ADMIN']);

        $this->assertSame('hayim-storefront', $firstProject->slug);
        $this->assertSame('hayim-storefront-2', $secondProject->slug);

        $path = TestPath::create([
            'project_id' => $firstProject->id,
            'name' => 'Checkout Journey',
        ]);

        $this->assertSame('checkout-journey', $path->slug);
        $this->assertStringEndsWith('/projects/hayim-storefront/paths/checkout-journey', route('projects.paths.show', [$firstProject, $path]));

        // Slug URLs succeed
        $this->actingAs($admin)
            ->get("/projects/{$firstProject->slug}")
            ->assertOk();

        $this->actingAs($admin)
            ->get("/projects/{$firstProject->slug}/paths/{$path->slug}")
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('Projects/PathShow'));

        // Numeric IDs return 404
        $this->actingAs($admin)
            ->get("/projects/{$firstProject->id}")
            ->assertNotFound();

        $this->actingAs($admin)
            ->get("/projects/{$firstProject->slug}/paths/{$path->id}")
            ->assertNotFound();
    }

    public function test_two_projects_can_share_the_same_path_slug_and_are_scoped_properly(): void
    {
        $admin = User::factory()->create();

        $projectA = Project::create([
            'project_code' => 'PRJ-SCOP1',
            'name' => 'Alpha App',
            'created_by_id' => $admin->id,
        ]);
        $projectB = Project::create([
            'project_code' => 'PRJ-SCOP2',
            'name' => 'Beta App',
            'created_by_id' => $admin->id,
        ]);

        ProjectMember::create(['project_id' => $projectA->id, 'user_id' => $admin->id, 'role' => 'ADMIN']);
        ProjectMember::create(['project_id' => $projectB->id, 'user_id' => $admin->id, 'role' => 'ADMIN']);

        $pathA = TestPath::create(['project_id' => $projectA->id, 'name' => 'Checkout']);
        $pathB = TestPath::create(['project_id' => $projectB->id, 'name' => 'Checkout']);
        $betaOnlyPath = TestPath::create(['project_id' => $projectB->id, 'name' => 'Beta Only Flow']);

        $this->assertSame('checkout', $pathA->slug);
        $this->assertSame('checkout', $pathB->slug);

        $this->actingAs($admin)
            ->get("/projects/{$projectA->slug}/paths/checkout")
            ->assertOk()
            ->assertInertia(fn (Assert $inertia) => $inertia
                ->component('Projects/PathShow')
                ->where('project.id', $projectA->id)
                ->where('path.id', $pathA->id)
            );

        $this->actingAs($admin)
            ->get("/projects/{$projectB->slug}/paths/checkout")
            ->assertOk()
            ->assertInertia(fn (Assert $inertia) => $inertia
                ->component('Projects/PathShow')
                ->where('project.id', $projectB->id)
                ->where('path.id', $pathB->id)
            );

        // Accessing Project B's unique path slug under Project A returns 404 via scoped bindings
        $this->actingAs($admin)
            ->get("/projects/{$projectA->slug}/paths/{$betaOnlyPath->slug}")
            ->assertNotFound();
    }

    public function test_subscription_middleware_still_blocks_expired_organizations_on_slugged_project_urls(): void
    {
        $admin = User::factory()->create();
        $organization = Organization::create([
            'name' => 'Expired Slug Org',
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
            'provider' => 'paystack',
            'status' => 'expired',
            'current_period_end' => now()->subDay(),
        ]);

        $project = Project::create([
            'organization_id' => $organization->id,
            'project_code' => 'PRJ-EXP9',
            'name' => 'Expired Slug Project',
            'created_by_id' => $admin->id,
        ]);
        ProjectMember::create(['project_id' => $project->id, 'user_id' => $admin->id, 'role' => 'ADMIN']);

        $this->actingAs($admin)
            ->get(route('projects.paths.index', $project))
            ->assertRedirect(route('organizations.subscription.show', $organization->id));
    }

    public function test_paths_index_returns_compact_cards_and_path_show_returns_per_profile_user_test_counts(): void
    {
        $admin = User::factory()->create();
        $tester = User::factory()->create();
        $otherTester = User::factory()->create();

        $project = Project::create([
            'project_code' => 'PRJ-STAT1',
            'name' => 'Analytics Portal',
            'created_by_id' => $admin->id,
        ]);
        ProjectMember::create(['project_id' => $project->id, 'user_id' => $admin->id, 'role' => 'ADMIN']);
        ProjectMember::create(['project_id' => $project->id, 'user_id' => $tester->id, 'role' => 'TESTER']);
        ProjectMember::create(['project_id' => $project->id, 'user_id' => $otherTester->id, 'role' => 'TESTER']);

        $page1 = Page::create(['project_id' => $project->id, 'title' => 'Login', 'display_order' => 1]);
        $page2 = Page::create(['project_id' => $project->id, 'title' => 'Dashboard', 'display_order' => 2]);

        $mainPath = TestPath::create(['project_id' => $project->id, 'name' => 'Core Flow']);
        $mainPath->pages()->attach($page1->id, ['display_order' => 1]);
        $mainPath->pages()->attach($page2->id, ['display_order' => 2]);

        $otherPath = TestPath::create(['project_id' => $project->id, 'name' => 'Settings Flow']);
        $otherPath->pages()->attach($page2->id, ['display_order' => 1]);

        $chromeProfile = TestProfile::create([
            'project_id' => $project->id,
            'user_id' => $admin->id,
            'name' => 'Windows Chrome',
            'device_type' => 'Laptop',
            'operating_system' => 'Windows',
            'browser' => 'Chrome',
            'language' => 'English',
            'currency' => 'USD',
        ]);
        $androidProfile = TestProfile::create([
            'project_id' => $project->id,
            'user_id' => $admin->id,
            'name' => 'Android Mobile',
            'device_type' => 'Mobile Phone',
            'operating_system' => 'Android',
            'browser' => 'Chrome',
            'language' => 'English',
            'currency' => 'USD',
        ]);

        TesterProfile::create([
            'user_id' => $tester->id,
            'name' => 'My Windows Laptop',
            'device_type' => 'Laptop',
            'operating_system' => 'Windows',
            'browser' => 'Chrome',
            'language' => 'English',
            'currency' => 'USD',
            'screen_width' => 1440,
            'screen_height' => 900,
        ]);

        // Tester completed 3 submissions on mainPath with chromeProfile across 2 distinct pages
        $session1 = TestSession::create([
            'session_code' => 'SES-STAT-01',
            'project_id' => $project->id,
            'test_path_id' => $mainPath->id,
            'user_id' => $tester->id,
            'test_profile_id' => $chromeProfile->id,
            'current_page_id' => $page1->id,
            'status' => 'COMPLETED',
        ]);

        foreach ([$page1, $page1, $page2] as $submittedPage) {
            TestSubmission::create([
                'project_id' => $project->id,
                'test_session_id' => $session1->id,
                'user_id' => $tester->id,
                'test_profile_id' => $chromeProfile->id,
                'test_path_id' => $mainPath->id,
                'page_id' => $submittedPage->id,
                'tag' => 'SUCCESS',
                'feedback' => 'Checked page behavior.',
                'submitted_at' => now(),
            ]);
        }

        // Another user's submission on the same path & profile must NOT count for $tester
        $otherSession = TestSession::create([
            'session_code' => 'SES-STAT-02',
            'project_id' => $project->id,
            'test_path_id' => $mainPath->id,
            'user_id' => $otherTester->id,
            'test_profile_id' => $chromeProfile->id,
            'current_page_id' => $page1->id,
            'status' => 'COMPLETED',
        ]);
        TestSubmission::create([
            'project_id' => $project->id,
            'test_session_id' => $otherSession->id,
            'user_id' => $otherTester->id,
            'test_profile_id' => $chromeProfile->id,
            'test_path_id' => $mainPath->id,
            'page_id' => $page1->id,
            'tag' => 'ISSUE',
            'feedback' => 'Other tester observation.',
            'submitted_at' => now(),
        ]);

        // Tester's submission on a DIFFERENT path must NOT count on $mainPath
        $otherPathSession = TestSession::create([
            'session_code' => 'SES-STAT-03',
            'project_id' => $project->id,
            'test_path_id' => $otherPath->id,
            'user_id' => $tester->id,
            'test_profile_id' => $androidProfile->id,
            'current_page_id' => $page2->id,
            'status' => 'COMPLETED',
        ]);
        TestSubmission::create([
            'project_id' => $project->id,
            'test_session_id' => $otherPathSession->id,
            'user_id' => $tester->id,
            'test_profile_id' => $androidProfile->id,
            'test_path_id' => $otherPath->id,
            'page_id' => $page2->id,
            'tag' => 'SUCCESS',
            'feedback' => 'Different path test.',
            'submitted_at' => now(),
        ]);

        // 1. Compact paths index
        $this->actingAs($tester)
            ->get(route('projects.paths.index', $project))
            ->assertOk()
            ->assertInertia(fn (Assert $inertia) => $inertia
                ->component('Projects/Paths')
                ->where('profilesCount', 2)
                ->has('paths', 2)
                ->where('paths.0.slug', 'core-flow')
                ->where('paths.0.pages_count', 2)
                ->where('paths.0.user_tests_count', 3)
                ->where('paths.1.slug', 'settings-flow')
                ->where('paths.1.pages_count', 1)
                ->where('paths.1.user_tests_count', 1)
            );

        // 2. Dedicated path detail page
        $this->actingAs($tester)
            ->get(route('projects.paths.show', [$project, $mainPath]))
            ->assertOk()
            ->assertInertia(fn (Assert $inertia) => $inertia
                ->component('Projects/PathShow')
                ->where('path.slug', 'core-flow')
                ->has('path.pages', 2)
                ->has('profiles', 2)
                ->where("profileTestStats.{$chromeProfile->id}.tests_count", 3)
                ->where("profileTestStats.{$chromeProfile->id}.pages_tested_count", 2)
                ->where("profileTestStats.{$androidProfile->id}.tests_count", 0)
                ->where("profileTestStats.{$androidProfile->id}.pages_tested_count", 0)
            );
    }
}
