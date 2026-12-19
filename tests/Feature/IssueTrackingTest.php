<?php

namespace Tests\Feature;

use App\Models\Issue;
use App\Models\IssueAttachment;
use App\Models\Page;
use App\Models\Project;
use App\Models\ProjectMember;
use App\Models\TestPath;
use App\Models\TestProfile;
use App\Models\TestSession;
use App\Models\TestSubmission;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class IssueTrackingTest extends TestCase
{
    use RefreshDatabase;

    public function test_full_issue_lifecycle_workflow(): void
    {
        // 1. Setup Admin, Tester, and Developer users
        $admin = User::factory()->create(['name' => 'Mike Admin']);
        $tester = User::factory()->create(['name' => 'Sarah Tester']);
        $dev = User::factory()->create(['name' => 'David Developer']);

        $project = Project::create([
            'project_code' => 'PRJ-TEST1',
            'name' => 'Multi Project Platform',
            'created_by_id' => $admin->id,
        ]);

        ProjectMember::create(['project_id' => $project->id, 'user_id' => $admin->id, 'role' => 'ADMIN']);
        ProjectMember::create(['project_id' => $project->id, 'user_id' => $tester->id, 'role' => 'TESTER']);
        ProjectMember::create(['project_id' => $project->id, 'user_id' => $dev->id, 'role' => 'DEVELOPER']);

        $page = Page::create([
            'project_id' => $project->id,
            'title' => 'Login Page',
            'display_order' => 1,
        ]);
        $path = TestPath::create([
            'project_id' => $project->id,
            'name' => 'Auth Flow',
        ]);
        $path->pages()->attach($page->id, ['display_order' => 1]);

        $profile = TestProfile::create([
            'project_id' => $project->id,
            'user_id' => $admin->id,
            'device_type' => 'Mobile Phone',
            'operating_system' => 'Android',
            'browser' => 'Chrome',
        ]);

        $session = TestSession::create([
            'session_code' => 'SES-00001',
            'project_id' => $project->id,
            'test_path_id' => $path->id,
            'user_id' => $tester->id,
            'test_profile_id' => $profile->id,
            'current_page_id' => $page->id,
            'status' => 'IN_PROGRESS',
        ]);

        // 2. Tester submits a tagged test recording/note (testers do NOT raise issues)
        $submission = TestSubmission::create([
            'project_id' => $project->id,
            'test_session_id' => $session->id,
            'user_id' => $tester->id,
            'test_profile_id' => $profile->id,
            'test_path_id' => $path->id,
            'page_id' => $page->id,
            'tag' => 'ISSUE',
            'review_status' => 'PENDING_REVIEW',
            'feedback' => 'Tapping submit button has no action on Android Chrome.',
            'submitted_at' => now(),
        ]);

        // 3. Tester is blocked from viewing issues list or raising issues directly
        $this->actingAs($tester)
            ->get(route('projects.issues.index', $project->id))
            ->assertForbidden();

        $this->actingAs($tester)
            ->post(route('issues.store'), [
                'test_submission_id' => $submission->id,
                'title' => 'Tester should not raise issues',
                'description' => 'Forbidden for testers.',
            ])
            ->assertForbidden();

        $this->assertDatabaseCount('issues', 0);

        // 4. Admin reviews the submission and raises a submission-linked Issue
        $this->actingAs($admin)->post(route('issues.store'), [
            'test_submission_id' => $submission->id,
            'title' => 'Login button unresponsive on Android',
            'description' => 'Confirmed from Sarah submission recording.',
        ])->assertRedirect();

        $issue = Issue::firstOrFail();
        $this->assertEquals('PENDING', $issue->status);
        $this->assertEquals($admin->id, $issue->reported_by_id);
        $this->assertEquals($submission->id, $issue->test_submission_id);
        $this->assertEquals($page->id, $issue->page_id);
        $this->assertEquals($profile->id, $issue->test_profile_id);

        $submission->refresh();
        $this->assertEquals('ISSUE_RAISED', $submission->review_status);
        $this->assertEquals($admin->id, $submission->reviewed_by_id);

        // 5. Admin assigns Issue to Developer
        $this->actingAs($admin)->post(route('issues.assign', $issue->id), [
            'assigned_to_id' => $dev->id,
        ]);

        $issue->refresh();
        $this->assertEquals('ASSIGNED', $issue->status);
        $this->assertEquals($dev->id, $issue->assigned_to_id);

        // 6. Developer marks Issue as RESOLVED
        $this->actingAs($dev)->post(route('issues.status', $issue->id), [
            'status' => 'RESOLVED',
        ]);

        $issue->refresh();
        $this->assertEquals('RESOLVED', $issue->status);
        $this->assertNotNull($issue->resolved_at);

        // 7. Tester still cannot view or reopen the Issue; Admin reopens it
        $this->actingAs($tester)->get(route('issues.show', $issue->id))->assertForbidden();
        $this->actingAs($tester)->post(route('issues.reopen', $issue->id))->assertForbidden();

        $this->actingAs($admin)->post(route('issues.reopen', $issue->id));

        $issue->refresh();
        $this->assertEquals('REOPENED', $issue->status);
        $this->assertNull($issue->resolved_at);
    }

    public function test_issue_creation_requires_a_submission_and_supports_direct_developer_assignment(): void
    {
        $admin = User::factory()->create();
        $tester = User::factory()->create();
        $dev = User::factory()->create();

        $project = Project::create([
            'project_code' => 'PRJ-SUBREQ',
            'name' => 'Submission Linked Issues',
            'created_by_id' => $admin->id,
        ]);
        ProjectMember::create(['project_id' => $project->id, 'user_id' => $admin->id, 'role' => 'ADMIN']);
        ProjectMember::create(['project_id' => $project->id, 'user_id' => $tester->id, 'role' => 'TESTER']);
        ProjectMember::create(['project_id' => $project->id, 'user_id' => $dev->id, 'role' => 'DEVELOPER']);

        $page = Page::create(['project_id' => $project->id, 'title' => 'Checkout']);
        $path = TestPath::create(['project_id' => $project->id, 'name' => 'Flow']);
        $path->pages()->attach($page->id, ['display_order' => 1]);
        $profile = TestProfile::create([
            'project_id' => $project->id,
            'user_id' => $admin->id,
            'device_type' => 'Laptop',
            'operating_system' => 'Windows',
            'browser' => 'Chrome',
        ]);
        $session = TestSession::create([
            'session_code' => 'SES-SUBREQ',
            'project_id' => $project->id,
            'test_path_id' => $path->id,
            'user_id' => $tester->id,
            'test_profile_id' => $profile->id,
            'current_page_id' => $page->id,
            'status' => 'IN_PROGRESS',
        ]);
        $submission = TestSubmission::create([
            'project_id' => $project->id,
            'test_session_id' => $session->id,
            'user_id' => $tester->id,
            'test_profile_id' => $profile->id,
            'test_path_id' => $path->id,
            'page_id' => $page->id,
            'tag' => 'ISSUE',
            'feedback' => 'Crash on submit',
            'submitted_at' => now(),
        ]);

        // Missing test_submission_id is rejected
        $this->actingAs($admin)
            ->post(route('issues.store'), [
                'title' => 'Standalone issue',
                'description' => 'Should fail without submission.',
            ])
            ->assertSessionHasErrors('test_submission_id');

        // Raising with assigned_to_id assigns immediately
        $this->actingAs($admin)
            ->post(route('issues.store'), [
                'test_submission_id' => $submission->id,
                'title' => 'Checkout crash',
                'description' => 'Assign directly to developer.',
                'assigned_to_id' => $dev->id,
            ])
            ->assertRedirect();

        $this->assertDatabaseHas('issues', [
            'test_submission_id' => $submission->id,
            'assigned_to_id' => $dev->id,
            'status' => 'ASSIGNED',
        ]);
    }

    public function test_issue_attachment_is_private_to_project_admins_and_developers(): void
    {
        Storage::fake('local');
        $admin = User::factory()->create();
        $tester = User::factory()->create();
        $developer = User::factory()->create();
        $otherTester = User::factory()->create();
        $project = Project::create([
            'project_code' => 'PRJ-ATTACH1',
            'name' => 'Private Issue Evidence',
            'created_by_id' => $admin->id,
        ]);
        ProjectMember::create(['project_id' => $project->id, 'user_id' => $admin->id, 'role' => 'ADMIN']);
        ProjectMember::create(['project_id' => $project->id, 'user_id' => $tester->id, 'role' => 'TESTER']);
        ProjectMember::create(['project_id' => $project->id, 'user_id' => $developer->id, 'role' => 'DEVELOPER']);
        ProjectMember::create(['project_id' => $project->id, 'user_id' => $otherTester->id, 'role' => 'TESTER']);
        $page = Page::create([
            'project_id' => $project->id,
            'title' => 'Private Evidence Page',
        ]);
        $profile = TestProfile::create([
            'project_id' => $project->id,
            'user_id' => $admin->id,
            'device_type' => 'Laptop',
            'operating_system' => 'Windows',
            'language' => 'English',
            'currency' => 'USD',
        ]);
        $issue = Issue::create([
            'issue_code' => 'ISS-PRIVATE1',
            'project_id' => $project->id,
            'reported_by_id' => $admin->id,
            'page_id' => $page->id,
            'test_profile_id' => $profile->id,
            'title' => 'Private attachment',
            'description' => 'Evidence should be restricted to admins and developers.',
            'status' => 'PENDING',
        ]);
        $path = "issue-attachments/{$project->id}/evidence.png";
        Storage::disk('local')->put($path, 'private evidence');
        $attachment = IssueAttachment::create([
            'issue_id' => $issue->id,
            'file_type' => 'image/png',
            'file_url' => $path,
            'file_name' => 'evidence.png',
            'file_size' => 15,
        ]);

        $route = route('issues.attachments.show', $attachment->id);
        $this->actingAs($otherTester)->get($route)->assertNotFound();
        $this->actingAs($tester)->get($route)->assertNotFound();
        $this->actingAs($developer)
            ->get($route)
            ->assertOk()
            ->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->actingAs($admin)->get($route)->assertOk();
    }
}
