<?php

namespace Tests\Feature;

use App\Models\Issue;
use App\Models\IssueAttachment;
use App\Models\Page;
use App\Models\Project;
use App\Models\ProjectMember;
use App\Models\TestProfile;
use App\Models\TestSession;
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

        // 2. Tester creates Test Profile & Starts Session
        $profile = TestProfile::create([
            'project_id' => $project->id,
            'user_id' => $tester->id,
            'device_type' => 'Mobile Phone',
            'operating_system' => 'Android',
            'browser' => 'Chrome',
        ]);

        $session = TestSession::create([
            'session_code' => 'SES-00001',
            'project_id' => $project->id,
            'user_id' => $tester->id,
            'test_profile_id' => $profile->id,
            'current_page_id' => $page->id,
            'status' => 'IN_PROGRESS',
        ]);

        // 3. Tester reports an Issue
        $response = $this->actingAs($tester)->post(route('issues.store'), [
            'project_id' => $project->id,
            'page_id' => $page->id,
            'test_session_id' => $session->id,
            'test_profile_id' => $profile->id,
            'title' => 'Login button unresponsive on Android',
            'description' => 'Tapping submit button has no action',
        ]);

        $issue = Issue::first();
        $this->assertNotNull($issue);
        $this->assertEquals('PENDING', $issue->status);
        $this->assertEquals($tester->id, $issue->reported_by_id);

        // 4. Admin assigns Issue to Developer
        $this->actingAs($admin)->post(route('issues.assign', $issue->id), [
            'assigned_to_id' => $dev->id,
        ]);

        $issue->refresh();
        $this->assertEquals('ASSIGNED', $issue->status);
        $this->assertEquals($dev->id, $issue->assigned_to_id);

        // 5. Developer marks Issue as RESOLVED
        $this->actingAs($dev)->post(route('issues.status', $issue->id), [
            'status' => 'RESOLVED',
        ]);

        $issue->refresh();
        $this->assertEquals('RESOLVED', $issue->status);
        $this->assertNotNull($issue->resolved_at);

        // 6. Tester reopens the Issue
        $this->actingAs($tester)->post(route('issues.reopen', $issue->id));

        $issue->refresh();
        $this->assertEquals('REOPENED', $issue->status);
        $this->assertNull($issue->resolved_at);
    }

    public function test_issue_attachment_is_private_to_the_reporter_and_project_admins_or_developers(): void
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
            'user_id' => $tester->id,
            'device_type' => 'Laptop',
            'operating_system' => 'Windows',
            'language' => 'English',
            'currency' => 'USD',
        ]);
        $issue = Issue::create([
            'issue_code' => 'ISS-PRIVATE1',
            'project_id' => $project->id,
            'reported_by_id' => $tester->id,
            'page_id' => $page->id,
            'test_profile_id' => $profile->id,
            'title' => 'Private attachment',
            'description' => 'Evidence should be permission checked.',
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
        $this->actingAs($tester)->get($route)->assertOk();
        $this->actingAs($developer)
            ->get($route)
            ->assertOk()
            ->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->actingAs($admin)->get($route)->assertOk();
    }
}
