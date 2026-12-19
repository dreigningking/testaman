<?php

namespace Tests\Feature;

use App\Models\Issue;
use App\Models\Notification;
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

    public function test_submission_supports_tags_review_status_and_two_way_feedback_comments(): void
    {
        Storage::fake('local');
        [$admin, $tester, $project, $profile, $path, $page, $section, $session] = $this->createWorkflow();
        $developer = User::factory()->create();
        ProjectMember::create([
            'project_id' => $project->id,
            'user_id' => $developer->id,
            'role' => 'DEVELOPER',
        ]);

        $this->actingAs($tester)->post(route('test-submissions.store', $session->id), [
            'tag' => 'UNCLEAR',
            'feedback' => 'Not sure whether shipping discount applies before tax.',
            'section_id' => $section->id,
            'attachments' => [UploadedFile::fake()->create('unclear-step.webm', 10, 'video/webm')],
        ])->assertRedirect();

        $submission = TestSubmission::firstOrFail();
        $this->assertEquals('UNCLEAR', $submission->tag);
        $this->assertEquals('PENDING_REVIEW', $submission->review_status);

        // Developer posts feedback comment -> notifies tester
        $this->actingAs($developer)->post(route('test-submissions.comments.store', $submission->id), [
            'body' => 'Could you retry with coupon SAVE10?',
        ])->assertRedirect();

        $this->assertDatabaseHas('test_submission_comments', [
            'test_submission_id' => $submission->id,
            'user_id' => $developer->id,
            'body' => 'Could you retry with coupon SAVE10?',
        ]);
        $this->assertTrue(
            Notification::where('user_id', $tester->id)->where('title', 'Feedback on Your Test Submission')->exists()
        );

        // Tester replies -> notifies admin and developer
        $this->actingAs($tester)->post(route('test-submissions.comments.store', $submission->id), [
            'body' => 'Yes, SAVE10 works after refreshing.',
        ])->assertRedirect();

        $this->assertTrue(
            Notification::where('user_id', $admin->id)->where('title', 'Tester Replied on Submission')->exists()
        );
        $this->assertTrue(
            Notification::where('user_id', $developer->id)->where('title', 'Tester Replied on Submission')->exists()
        );

        // Admin marks submission as reviewed
        $this->actingAs($admin)->post(route('test-submissions.review', $submission->id))
            ->assertRedirect();

        $submission->refresh();
        $this->assertEquals('REVIEWED', $submission->review_status);
        $this->assertEquals($admin->id, $submission->reviewed_by_id);

        // Tester cannot mark reviewed
        $this->actingAs($tester)->post(route('test-submissions.review', $submission->id))
            ->assertForbidden();
    }

    public function test_submission_cannot_be_deleted_once_an_issue_is_raised_from_it(): void
    {
        [$admin, $tester, $project, $profile, $path, $page, $section, $session] = $this->createWorkflow();
        $submission = TestSubmission::create([
            'project_id' => $project->id,
            'test_session_id' => $session->id,
            'user_id' => $tester->id,
            'test_profile_id' => $profile->id,
            'test_path_id' => $path->id,
            'page_id' => $page->id,
            'section_id' => $section->id,
            'tag' => 'ISSUE',
            'review_status' => 'ISSUE_RAISED',
            'feedback' => 'Crash on checkout.',
            'submitted_at' => now(),
        ]);

        Issue::create([
            'issue_code' => 'ISS-LOCKED1',
            'project_id' => $project->id,
            'test_session_id' => $session->id,
            'test_submission_id' => $submission->id,
            'reported_by_id' => $admin->id,
            'page_id' => $page->id,
            'test_profile_id' => $profile->id,
            'title' => 'Checkout crash',
            'description' => 'Linked to submission.',
            'status' => 'PENDING',
        ]);

        $this->actingAs($tester)
            ->from(route('projects.submissions.index', $project->id))
            ->delete(route('test-submissions.destroy', $submission->id))
            ->assertSessionHasErrors('submission');

        $this->assertDatabaseHas('test_submissions', ['id' => $submission->id]);
    }

    public function test_removed_tester_cannot_download_or_delete_previous_submission(): void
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
            'feedback' => 'Old submission.',
            'submitted_at' => now(),
        ]);
        $pathName = "test-submissions/{$project->id}/former-member.webm";
        Storage::disk('local')->put($pathName, 'video bytes');
        $attachment = TestSubmissionAttachment::create([
            'test_submission_id' => $submission->id,
            'file_path' => $pathName,
            'original_name' => 'former-member.webm',
            'mime_type' => 'video/webm',
            'file_size' => 11,
        ]);

        ProjectMember::where('project_id', $project->id)->where('user_id', $tester->id)->delete();

        $this->actingAs($tester)
            ->get(route('test-submissions.attachments.show', $attachment->id))
            ->assertNotFound();

        $this->actingAs($tester)
            ->delete(route('test-submissions.destroy', $submission->id))
            ->assertNotFound();
    }

    public function test_webm_recording_sniffed_as_matroska_is_accepted_and_normalized_to_video_webm(): void
    {
        Storage::fake('local');
        [, $tester, , , , , , $session] = $this->createWorkflow();

        $response = $this->actingAs($tester)->post(route('test-submissions.store', $session->id), [
            'tag' => 'ISSUE',
            'feedback' => 'Chrome MediaRecorder clip.',
            'attachments' => [
                UploadedFile::fake()->create('screen-recording-123.webm', 50, 'video/x-matroska'),
            ],
        ]);

        $response->assertRedirect(route('test-sessions.runner', $session->id));
        $attachment = TestSubmissionAttachment::firstOrFail();
        $this->assertSame('video/webm', $attachment->mime_type);

        $this->actingAs($tester)
            ->get(route('test-submissions.attachments.show', $attachment->id))
            ->assertOk()
            ->assertHeader('Content-Type', 'video/webm');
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
