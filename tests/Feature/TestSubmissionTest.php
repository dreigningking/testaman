<?php

namespace Tests\Feature;

use App\Models\Page;
use App\Models\Project;
use App\Models\ProjectMember;
use App\Models\Section;
use App\Models\TestPath;
use App\Models\TestProfile;
use App\Models\TestSession;
use App\Models\TestSubmission;
use App\Models\TestSubmissionAttachment;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class TestSubmissionTest extends TestCase
{
    use RefreshDatabase;

    public function test_tester_can_submit_feedback_with_private_media_tied_to_the_active_session(): void
    {
        Storage::fake('local');
        [$admin, $tester, $project, $profile, $path, $page, $section, $session] = $this->createWorkflow();

        $response = $this->actingAs($tester)->post(route('test-submissions.store', $session->id), [
            'feedback' => 'The checkout action is difficult to find.',
            'section_id' => $section->id,
            'attachments' => [
                UploadedFile::fake()->create('checkout-recording.webm', 10, 'video/webm'),
                UploadedFile::fake()->create('checkout-screenshot.png', 10, 'image/png'),
            ],
        ]);

        $submission = TestSubmission::firstOrFail();
        $response->assertRedirect(route('test-sessions.runner', $session->id));
        $this->assertDatabaseHas('test_submissions', [
            'id' => $submission->id,
            'organization_id' => null,
            'project_id' => $project->id,
            'test_session_id' => $session->id,
            'user_id' => $tester->id,
            'test_profile_id' => $profile->id,
            'test_path_id' => $path->id,
            'page_id' => $page->id,
            'section_id' => $section->id,
            'feedback' => 'The checkout action is difficult to find.',
        ]);
        $this->assertDatabaseCount('test_submission_attachments', 2);

        foreach ($submission->attachments as $attachment) {
            Storage::disk('local')->assertExists($attachment->file_path);
            $this->assertStringStartsWith('test-submissions/'.$project->id.'/', $attachment->file_path);
        }
    }

    public function test_tester_cannot_submit_feedback_to_another_users_session(): void
    {
        [$admin, $tester, $project, $profile, $path, $page, $section, $session] = $this->createWorkflow();
        $otherTester = User::factory()->create();
        ProjectMember::create([
            'project_id' => $project->id,
            'user_id' => $otherTester->id,
            'role' => 'TESTER',
        ]);

        $this->actingAs($otherTester)
            ->post(route('test-submissions.store', $session->id), [
                'feedback' => 'Unauthorized feedback.',
                'attachments' => [UploadedFile::fake()->create('evidence.webm', 10, 'video/webm')],
            ])
            ->assertNotFound();

        $this->assertDatabaseCount('test_submissions', 0);
    }

    public function test_screenshot_capture_preference_rejects_video_uploads(): void
    {
        Storage::fake('local');
        [, $tester, $project, , , $page, , $session] = $this->createWorkflow();
        $page->update(['capture_preference' => 'screenshots']);

        $this->actingAs($tester)
            ->from(route('test-sessions.runner', $session->id))
            ->post(route('test-submissions.store', $session->id), [
                'feedback' => 'This screenshot-only page must not accept video.',
                'attachments' => [UploadedFile::fake()->create('recording.webm', 10, 'video/webm')],
            ])
            ->assertSessionHasErrors('attachments.0');

        $this->assertDatabaseCount('test_submissions', 0);
        Storage::disk('local')->assertEmpty();
    }

    public function test_submission_attachment_is_hidden_from_other_testers_but_available_to_project_admins(): void
    {
        Storage::fake('local');
        [$admin, $tester, $project, $profile, $path, $page, $section, $session] = $this->createWorkflow();
        $otherTester = User::factory()->create();
        ProjectMember::create([
            'project_id' => $project->id,
            'user_id' => $otherTester->id,
            'role' => 'TESTER',
        ]);
        $submission = TestSubmission::create([
            'project_id' => $project->id,
            'test_session_id' => $session->id,
            'user_id' => $tester->id,
            'test_profile_id' => $profile->id,
            'test_path_id' => $path->id,
            'page_id' => $page->id,
            'section_id' => $section->id,
            'feedback' => 'Private observation.',
            'submitted_at' => now(),
        ]);
        $pathName = "test-submissions/{$project->id}/evidence.webm";
        Storage::disk('local')->put($pathName, 'video bytes');
        $attachment = TestSubmissionAttachment::create([
            'test_submission_id' => $submission->id,
            'file_path' => $pathName,
            'original_name' => 'evidence.webm',
            'mime_type' => 'video/webm',
            'file_size' => 11,
        ]);

        $this->actingAs($otherTester)
            ->get(route('test-submissions.attachments.show', $attachment->id))
            ->assertNotFound();

        $this->actingAs($admin)
            ->get(route('test-submissions.attachments.show', $attachment->id))
            ->assertOk()
            ->assertHeader('X-Content-Type-Options', 'nosniff');
    }

    public function test_tester_can_delete_their_submission_and_private_attachments(): void
    {
        Storage::fake('local');
        [$admin, $tester, $project, $profile, $path, $page, $section, $session] = $this->createWorkflow();
        $submission = TestSubmission::create([
            'project_id' => $project->id,
            'test_session_id' => $session->id,
            'user_id' => $tester->id,
            'test_profile_id' => $profile->id,
            'test_path_id' => $path->id,
            'page_id' => $page->id,
            'section_id' => $section->id,
            'feedback' => 'Remove this submission.',
            'submitted_at' => now(),
        ]);
        $pathName = "test-submissions/{$project->id}/delete-me.webm";
        Storage::disk('local')->put($pathName, 'video bytes');
        TestSubmissionAttachment::create([
            'test_submission_id' => $submission->id,
            'file_path' => $pathName,
            'original_name' => 'delete-me.webm',
            'mime_type' => 'video/webm',
            'file_size' => 11,
        ]);

        $this->actingAs($tester)
            ->from(route('projects.submissions.index', $project->id))
            ->delete(route('test-submissions.destroy', $submission->id))
            ->assertRedirect(route('projects.submissions.index', $project->id));

        $this->assertDatabaseMissing('test_submissions', ['id' => $submission->id]);
        Storage::disk('local')->assertMissing($pathName);
    }

    /**
     * @return array{0: User, 1: User, 2: Project, 3: TestProfile, 4: TestPath, 5: Page, 6: Section, 7: TestSession}
     */
    private function createWorkflow(): array
    {
        $admin = User::factory()->create();
        $tester = User::factory()->create();
        $project = Project::create([
            'project_code' => 'PRJ-'.strtoupper(str()->random(8)),
            'name' => 'Submission Test Project',
            'created_by_id' => $admin->id,
        ]);
        ProjectMember::create([
            'project_id' => $project->id,
            'user_id' => $admin->id,
            'role' => 'ADMIN',
        ]);
        ProjectMember::create([
            'project_id' => $project->id,
            'user_id' => $tester->id,
            'role' => 'TESTER',
        ]);
        $profile = TestProfile::create([
            'project_id' => $project->id,
            'user_id' => $tester->id,
            'device_type' => 'Laptop',
            'operating_system' => 'Windows',
            'language' => 'English',
            'currency' => 'USD',
        ]);
        $path = TestPath::create([
            'project_id' => $project->id,
            'name' => 'Checkout flow',
        ]);
        $page = Page::create([
            'project_id' => $project->id,
            'title' => 'Checkout',
            'capture_preference' => 'video',
        ]);
        $path->pages()->attach($page->id, ['display_order' => 1]);
        $section = Section::create([
            'page_id' => $page->id,
            'title' => 'Payment form',
        ]);
        $session = TestSession::create([
            'session_code' => 'SES-'.strtoupper(str()->random(8)),
            'project_id' => $project->id,
            'test_path_id' => $path->id,
            'user_id' => $tester->id,
            'test_profile_id' => $profile->id,
            'current_page_id' => $page->id,
            'status' => 'IN_PROGRESS',
            'started_at' => now(),
            'last_activity_at' => now(),
        ]);

        return [$admin, $tester, $project, $profile, $path, $page, $section, $session];
    }
}
