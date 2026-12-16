<?php

namespace Tests\Feature;

use App\Models\Organization;
use App\Models\OrganizationMember;
use App\Models\OrganizationSubscription;
use App\Models\Page;
use App\Models\Project;
use App\Models\ProjectMember;
use App\Models\SubscriptionPlan;
use App\Models\TestPath;
use App\Models\TestProfile;
use App\Models\TestSession;
use App\Models\TestSubmission;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DashboardTest extends TestCase
{
    use RefreshDatabase;

    public function test_dashboard_lists_recent_tenant_data_and_only_visible_submissions(): void
    {
        $user = User::factory()->create();
        $organization = Organization::create([
            'name' => 'Dashboard Organization',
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

        $adminProject = $this->createProject($organization, $user, 'ADMIN');
        $testerProject = $this->createProject($organization, $user, 'TESTER');
        $otherTester = User::factory()->create();
        ProjectMember::create([
            'project_id' => $adminProject->id,
            'user_id' => $otherTester->id,
            'role' => 'TESTER',
        ]);
        ProjectMember::create([
            'project_id' => $testerProject->id,
            'user_id' => $otherTester->id,
            'role' => 'TESTER',
        ]);

        $visibleSubmission = $this->createSubmission($adminProject, $otherTester, 'Admin can see team feedback.');
        $ownSubmission = $this->createSubmission($testerProject, $user, 'Testers can see their own feedback.');
        $this->createSubmission($testerProject, $otherTester, 'Other tester feedback is private.');

        $this->actingAs($user)
            ->get(route('dashboard'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Dashboard')
                ->has('organizations', 1)
                ->has('projects', 2)
                ->has('submissions', 2)
                ->where('submissions.0.id', $ownSubmission->id)
                ->where('submissions.1.id', $visibleSubmission->id)
                ->missing('submissions.2')
            );
    }

    public function test_dashboard_hides_projects_and_submissions_from_an_expired_organization(): void
    {
        $user = User::factory()->create();
        $organization = Organization::create([
            'name' => 'Expired Dashboard Organization',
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
            'current_period_end' => now()->subMinute(),
        ]);
        $project = $this->createProject($organization, $user, 'ADMIN');
        $this->createSubmission($project, $user, 'This feedback is not available after expiry.');

        $this->actingAs($user)
            ->get(route('dashboard'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->has('organizations', 1)
                ->has('projects', 0)
                ->has('submissions', 0)
            );
    }

    private function createProject(Organization $organization, User $user, string $role): Project
    {
        $project = Project::create([
            'organization_id' => $organization->id,
            'project_code' => 'PRJ-'.strtoupper(str()->random(8)),
            'name' => 'Dashboard '.$role.' Project',
            'created_by_id' => $user->id,
        ]);
        ProjectMember::create([
            'project_id' => $project->id,
            'user_id' => $user->id,
            'role' => $role,
        ]);

        return $project;
    }

    private function createSubmission(Project $project, User $tester, string $feedback): TestSubmission
    {
        $profile = TestProfile::create([
            'project_id' => $project->id,
            'user_id' => $tester->id,
            'device_type' => 'Laptop',
            'operating_system' => 'Windows',
            'language' => 'English',
            'currency' => 'USD',
        ]);
        $page = Page::create([
            'project_id' => $project->id,
            'title' => 'Dashboard Page',
            'capture_preference' => 'video',
        ]);
        $path = TestPath::create([
            'project_id' => $project->id,
            'name' => 'Dashboard Journey '.str()->random(8),
        ]);
        $path->pages()->attach($page->id, ['display_order' => 1]);
        $session = TestSession::create([
            'session_code' => 'SES-'.strtoupper(str()->random(8)),
            'project_id' => $project->id,
            'test_path_id' => $path->id,
            'user_id' => $tester->id,
            'test_profile_id' => $profile->id,
            'current_page_id' => $page->id,
            'status' => 'COMPLETED',
            'started_at' => now(),
            'completed_at' => now(),
        ]);

        return TestSubmission::create([
            'organization_id' => $project->organization_id,
            'project_id' => $project->id,
            'test_session_id' => $session->id,
            'user_id' => $tester->id,
            'test_profile_id' => $profile->id,
            'test_path_id' => $path->id,
            'page_id' => $page->id,
            'feedback' => $feedback,
            'submitted_at' => now(),
        ]);
    }
}
