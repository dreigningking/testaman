<?php

namespace Tests\Feature;

use App\Jobs\ProcessTestSubmissionJob;
use App\Models\Notification;
use App\Models\Page;
use App\Models\Project;
use App\Models\ProjectMember;
use App\Models\StagedSubmissionUpload;
use App\Models\TesterProfile;
use App\Models\TestPath;
use App\Models\TestProfile;
use App\Models\TestSession;
use App\Models\TestSubmission;
use App\Models\TestSubmissionAttachment;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class PathWorkspaceSubmissionTest extends TestCase
{
    use RefreshDatabase;

    public function test_opening_path_workspace_does_not_create_a_test_session_and_exposes_credentials(): void
    {
        [$admin, $tester, $project, $projectProfile, $testerProfile, $path, $page] = $this->createSetup();

        $this->actingAs($tester)
            ->get(route('projects.paths.workspace', [
                'project' => $project->id,
                'path' => $path->id,
                'test_profile_id' => $projectProfile->id,
                'tester_profile_id' => $testerProfile->id,
            ]))
            ->assertOk()
            ->assertInertia(fn (Assert $inertia) => $inertia
                ->component('Projects/PathWorkspace')
                ->where('currentPage.id', $page->id)
                ->where('projectProfile.test_credentials.email', 'qa@example.com')
                ->where('submissionLimits.max_attachment_size_mb', 250)
            );

        $this->assertDatabaseCount('test_sessions', 0);
    }

    public function test_opening_path_workspace_rejects_mismatched_tester_profile(): void
    {
        [, $tester, $project, $projectProfile, , $path] = $this->createSetup();
        $wrongProfile = TesterProfile::create([
            'user_id' => $tester->id,
            'name' => 'iPhone',
            'device_type' => 'Mobile Phone',
            'operating_system' => 'iOS',
            'browser' => 'Safari',
            'language' => 'English',
            'currency' => 'USD',
            'screen_width' => 390,
            'screen_height' => 844,
        ]);

        $this->actingAs($tester)
            ->get(route('projects.paths.workspace', [
                'project' => $project->id,
                'path' => $path->id,
                'test_profile_id' => $projectProfile->id,
                'tester_profile_id' => $wrongProfile->id,
            ]))
            ->assertRedirect(route('projects.paths.index', $project->id))
            ->assertSessionHasErrors('tester_profile_id');
    }

    public function test_chunked_upload_and_background_job_completes_session_and_normalizes_webm(): void
    {
        Storage::fake('local');
        Queue::fake();

        [$admin, $tester, $project, $projectProfile, $testerProfile, $path, $page] = $this->createSetup();
        $otherTester = User::factory()->create();
        ProjectMember::create([
            'project_id' => $project->id,
            'user_id' => $otherTester->id,
            'role' => 'TESTER',
        ]);

        // Valid WebM EBML header split across 2 chunks
        $webmBytes = hex2bin('1a45dfa39f4286810142f7810142f2810442f381084282847765626d4287810242858102').str_repeat('A', 64);
        $chunk0 = substr($webmBytes, 0, 40);
        $chunk1 = substr($webmBytes, 40);
        $uuid = 'upload_chunk_test_001';

        $res0 = $this->actingAs($tester)->post(route('projects.submissions.upload-chunk', $project->id), [
            'upload_uuid' => $uuid,
            'chunk_index' => 0,
            'total_chunks' => 2,
            'original_name' => 'screen-recording-001.webm',
            'client_mime_type' => 'video/webm',
            'total_size' => strlen($webmBytes),
            'chunk' => UploadedFile::fake()->createWithContent('chunk_0', $chunk0),
        ]);
        $res0->assertOk()->assertJson(['status' => 'UPLOADING', 'received_chunks' => 1]);

        // Another user cannot hijack the same upload_uuid
        $this->actingAs($otherTester)->post(route('projects.submissions.upload-chunk', $project->id), [
            'upload_uuid' => $uuid,
            'chunk_index' => 1,
            'total_chunks' => 2,
            'original_name' => 'hijack.webm',
            'client_mime_type' => 'video/webm',
            'total_size' => strlen($webmBytes),
            'chunk' => UploadedFile::fake()->createWithContent('chunk_1', $chunk1),
        ])->assertForbidden();

        $res1 = $this->actingAs($tester)->post(route('projects.submissions.upload-chunk', $project->id), [
            'upload_uuid' => $uuid,
            'chunk_index' => 1,
            'total_chunks' => 2,
            'original_name' => 'screen-recording-001.webm',
            'client_mime_type' => 'video/webm',
            'total_size' => strlen($webmBytes),
            'chunk' => UploadedFile::fake()->createWithContent('chunk_1', $chunk1),
        ]);
        $res1->assertOk()->assertJson(['status' => 'UPLOADED', 'received_chunks' => 2]);
        $uploadId = (int) $res1->json('upload_id');

        // Submit test from Path Workspace
        $submitRes = $this->actingAs($tester)->postJson(
            route('projects.paths.submissions.store', [$project->id, $path->id]),
            [
                'page_id' => $page->id,
                'test_profile_id' => $projectProfile->id,
                'tester_profile_id' => $testerProfile->id,
                'detected_screen_width' => 1440,
                'detected_screen_height' => 900,
                'started_at' => now()->subSeconds(45)->toIso8601String(),
                'tag' => 'ISSUE',
                'feedback' => 'Submit button spun forever after clicking.',
                'staged_upload_ids' => [$uploadId],
            ],
        );

        $submitRes->assertStatus(202)->assertJson(['processing_status' => 'PROCESSING']);

        $session = TestSession::firstOrFail();
        $this->assertSame('COMPLETED', $session->status);
        $this->assertNotNull($session->completed_at);

        $submission = TestSubmission::firstOrFail();
        $this->assertSame('PROCESSING', $submission->processing_status);

        Queue::assertPushed(ProcessTestSubmissionJob::class, function (ProcessTestSubmissionJob $job) use ($submission, $uploadId): bool {
            return $job->testSubmissionId === $submission->id && $job->stagedUploadIds === [$uploadId];
        });

        // Cannot raise an Issue or delete submission while still PROCESSING
        $this->actingAs($admin)
            ->from(route('projects.submissions.index', $project->id))
            ->post(route('issues.store'), [
                'test_submission_id' => $submission->id,
                'title' => 'Premature issue',
                'description' => 'Should wait for processing.',
            ])
            ->assertSessionHasErrors('test_submission_id');

        $this->actingAs($tester)
            ->from(route('projects.submissions.index', $project->id))
            ->delete(route('test-submissions.destroy', $submission->id))
            ->assertSessionHasErrors('submission');

        // Run the background job directly to verify assembly, normalization, cleanup, and reviewer notification
        $staged = StagedSubmissionUpload::findOrFail($uploadId);
        (new ProcessTestSubmissionJob($submission->id, [$uploadId]))->handle();

        $submission->refresh();
        $this->assertSame('READY', $submission->processing_status);
        $this->assertNull($submission->processing_error);

        $attachment = TestSubmissionAttachment::firstOrFail();
        $this->assertSame('video/webm', $attachment->mime_type);
        $this->assertSame(strlen($webmBytes), $attachment->file_size);
        Storage::disk('local')->assertExists($attachment->file_path);
        Storage::disk('local')->assertMissing("{$staged->temp_directory}/chunk_0");

        $this->assertTrue(
            Notification::where('user_id', $admin->id)->where('title', 'New Test Submission Ready')->exists()
        );
    }

    public function test_background_job_marks_submission_failed_when_video_is_submitted_to_screenshots_only_page(): void
    {
        Storage::fake('local');

        [, $tester, $project, $projectProfile, $testerProfile, $path, $page] = $this->createSetup();
        $page->update(['capture_preference' => 'screenshots']);

        $webmBytes = hex2bin('1a45dfa39f4286810142f7810142f2810442f381084282847765626d4287810242858102').str_repeat('B', 32);

        $res = $this->actingAs($tester)->post(route('projects.submissions.upload-chunk', $project->id), [
            'upload_uuid' => 'upload_wrong_type_001',
            'chunk_index' => 0,
            'total_chunks' => 1,
            'original_name' => 'clip.webm',
            'client_mime_type' => 'video/webm',
            'total_size' => strlen($webmBytes),
            'chunk' => UploadedFile::fake()->createWithContent('chunk_0', $webmBytes),
        ]);
        $uploadId = (int) $res->json('upload_id');

        Queue::fake();
        $this->actingAs($tester)->postJson(
            route('projects.paths.submissions.store', [$project->id, $path->id]),
            [
                'page_id' => $page->id,
                'test_profile_id' => $projectProfile->id,
                'tester_profile_id' => $testerProfile->id,
                'detected_screen_width' => 1440,
                'detected_screen_height' => 900,
                'tag' => 'SUCCESS',
                'feedback' => 'Trying video on screenshot-only page.',
                'staged_upload_ids' => [$uploadId],
            ],
        )->assertStatus(202);

        $submission = TestSubmission::firstOrFail();
        (new ProcessTestSubmissionJob($submission->id, [$uploadId]))->handle();

        $submission->refresh();
        $this->assertSame('FAILED', $submission->processing_status);
        $this->assertStringContainsString('Unsupported file type', (string) $submission->processing_error);
        $this->assertDatabaseCount('test_submission_attachments', 0);
    }

    /**
     * @return array{0: User, 1: User, 2: Project, 3: TestProfile, 4: TesterProfile, 5: TestPath, 6: Page}
     */
    private function createSetup(): array
    {
        $admin = User::factory()->create();
        $tester = User::factory()->create();

        $project = Project::create([
            'project_code' => 'PRJ-'.strtoupper(str()->random(8)),
            'name' => 'Workspace Test Project',
            'created_by_id' => $admin->id,
        ]);
        ProjectMember::create(['project_id' => $project->id, 'user_id' => $admin->id, 'role' => 'ADMIN']);
        ProjectMember::create(['project_id' => $project->id, 'user_id' => $tester->id, 'role' => 'TESTER']);

        $projectProfile = TestProfile::create([
            'project_id' => $project->id,
            'user_id' => $admin->id,
            'name' => 'Windows Chrome Desktop',
            'device_type' => 'Laptop',
            'operating_system' => 'Windows',
            'browser' => 'Chrome',
            'language' => 'English',
            'currency' => 'USD',
            'min_screen_width' => 1280,
            'test_credentials' => ['email' => 'qa@example.com', 'password' => 'Pass123!'],
        ]);

        $testerProfile = TesterProfile::create([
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

        $path = TestPath::create([
            'project_id' => $project->id,
            'name' => 'Checkout Journey',
        ]);
        $page = Page::create([
            'project_id' => $project->id,
            'title' => 'Cart Summary',
            'capture_preference' => 'video',
        ]);
        $path->pages()->attach($page->id, ['display_order' => 1]);

        return [$admin, $tester, $project, $projectProfile, $testerProfile, $path, $page];
    }
}
