<?php

namespace App\Http\Controllers;

use App\Jobs\ProcessTestSubmissionJob;
use App\Models\ActivityLog;
use App\Models\Notification;
use App\Models\OrganizationMember;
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
use App\Models\TestSubmissionComment;
use App\Services\TestProfileMatcher;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use RuntimeException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Throwable;

class TestSubmissionController extends Controller
{
    public function index(Request $request, Project $project): Response
    {
        $userRole = $project->effectiveRoleFor($request->user());
        if ($userRole === null) {
            abort(404);
        }

        $isReviewer = in_array($userRole, ['ADMIN', 'DEVELOPER'], true);

        $relations = [
            'user:id,name',
            'testProfile:id,name,device_type,operating_system,browser',
            'testPath:id,name',
            'page:id,title',
            'section:id,title',
            'reviewedBy:id,name',
            'comments.user:id,name',
            'attachments',
        ];

        if ($isReviewer) {
            $relations[] = 'issues:id,issue_code,title,status,test_submission_id';
        }

        $query = TestSubmission::with($relations)
            ->withCount('issues')
            ->where('project_id', $project->id);

        if ($userRole === 'TESTER') {
            $query->where('user_id', $request->user()->id);
        }

        if ($request->filled('tag') && in_array($request->input('tag'), ['ISSUE', 'SUCCESS', 'UNCLEAR'], true)) {
            $query->where('tag', $request->input('tag'));
        }

        if ($request->filled('review_status')
            && in_array($request->input('review_status'), ['PENDING_REVIEW', 'REVIEWED', 'ISSUE_RAISED'], true)) {
            $query->where('review_status', $request->input('review_status'));
        }

        $submissions = $query->latest('submitted_at')->paginate(20)->withQueryString();
        $submissions->getCollection()->each(function (TestSubmission $submission): void {
            $submission->attachments->each(function (TestSubmissionAttachment $attachment): void {
                $attachment->setAttribute('url', route('test-submissions.attachments.show', $attachment->id));
            });
        });

        $developers = $userRole === 'ADMIN'
            ? ProjectMember::with('user:id,name,email')
                ->where('project_id', $project->id)
                ->where('role', 'DEVELOPER')
                ->get()
                ->pluck('user')
                ->filter()
                ->values()
            : collect();

        return Inertia::render('Projects/Submissions', [
            'project' => $project,
            'userRole' => $userRole,
            'currentUserId' => $request->user()->id,
            'submissions' => $submissions,
            'developers' => $developers,
            'filters' => $request->only(['tag', 'review_status']),
        ]);
    }

    public function uploadChunk(Request $request, Project $project): JsonResponse
    {
        $user = $request->user();
        $role = $project->effectiveRoleFor($user);
        if ($role === null) {
            abort(404);
        }

        if (! in_array($role, ['ADMIN', 'TESTER'], true)) {
            abort(403, 'Only project admins and testers can upload test recordings.');
        }

        $maxTotalBytes = (int) config('platform.test_submissions.max_attachment_size_kb') * 1024;
        $maxChunkKb = (int) ceil(((int) config('platform.test_submissions.chunk_size_bytes')) / 1024) + 1024;

        $validated = $request->validate([
            'upload_uuid' => ['required', 'string', 'max:64', 'regex:/^[A-Za-z0-9_-]+$/'],
            'chunk_index' => ['required', 'integer', 'min:0'],
            'total_chunks' => ['required', 'integer', 'min:1', 'max:500'],
            'original_name' => ['required', 'string', 'max:255'],
            'client_mime_type' => ['nullable', 'string', 'max:120'],
            'total_size' => ['required', 'integer', 'min:1', 'max:'.$maxTotalBytes],
            'chunk' => ['required', 'file', 'max:'.$maxChunkKb],
        ]);

        $chunkIndex = (int) $validated['chunk_index'];
        $totalChunks = (int) $validated['total_chunks'];
        if ($chunkIndex >= $totalChunks) {
            return response()->json(['message' => 'Chunk index out of bounds.'], 422);
        }

        $upload = StagedSubmissionUpload::where('upload_uuid', $validated['upload_uuid'])->first();
        if ($upload) {
            if ($upload->user_id !== $user->id || $upload->project_id !== $project->id) {
                abort(403, 'Unauthorized upload session.');
            }
            if (! in_array($upload->status, ['UPLOADING', 'UPLOADED'], true)) {
                return response()->json(['message' => 'This upload has already been submitted.'], 422);
            }
        } else {
            $upload = StagedSubmissionUpload::create([
                'upload_uuid' => $validated['upload_uuid'],
                'user_id' => $user->id,
                'project_id' => $project->id,
                'original_name' => $validated['original_name'],
                'client_mime_type' => $validated['client_mime_type'] ?? null,
                'total_chunks' => $totalChunks,
                'received_chunks' => 0,
                'total_size' => (int) $validated['total_size'],
                'status' => 'UPLOADING',
                'temp_directory' => "staged-submissions/{$user->id}/{$validated['upload_uuid']}",
            ]);
        }

        $disk = Storage::disk('local');
        $disk->putFileAs($upload->temp_directory, $request->file('chunk'), "chunk_{$chunkIndex}");

        $presentCount = 0;
        for ($i = 0; $i < $upload->total_chunks; $i++) {
            if ($disk->exists("{$upload->temp_directory}/chunk_{$i}")) {
                $presentCount++;
            }
        }

        $upload->update([
            'received_chunks' => $presentCount,
            'status' => $presentCount >= $upload->total_chunks ? 'UPLOADED' : 'UPLOADING',
        ]);

        return response()->json([
            'upload_id' => $upload->id,
            'upload_uuid' => $upload->upload_uuid,
            'received_chunks' => $upload->received_chunks,
            'total_chunks' => $upload->total_chunks,
            'status' => $upload->status,
        ]);
    }

    public function storeFromPath(
        Request $request,
        Project $project,
        TestPath $path,
        TestProfileMatcher $matcher,
    ): JsonResponse|RedirectResponse {
        if ($path->project_id !== $project->id) {
            abort(404);
        }

        $user = $request->user();
        $role = $project->effectiveRoleFor($user);
        if ($role === null) {
            abort(404);
        }

        if (! in_array($role, ['ADMIN', 'TESTER'], true)) {
            abort(403, 'Only project admins and testers can submit test feedback.');
        }

        $maxAttachments = (int) config('platform.test_submissions.max_attachments');

        $validated = $request->validate([
            'page_id' => ['required', 'integer', Rule::exists('pages', 'id')->where('project_id', $project->id)],
            'test_profile_id' => ['required', 'integer', Rule::exists('test_profiles', 'id')->where('project_id', $project->id)],
            'tester_profile_id' => [
                $role === 'TESTER' ? 'required' : 'nullable',
                'integer',
                Rule::exists('tester_profiles', 'id')->where('user_id', $user->id),
            ],
            'detected_screen_width' => ['nullable', 'integer', 'min:100', 'max:10000'],
            'detected_screen_height' => ['nullable', 'integer', 'min:100', 'max:10000'],
            'started_at' => ['nullable', 'date'],
            'feedback' => ['required', 'string', 'max:10000'],
            'tag' => ['sometimes', 'string', 'in:ISSUE,SUCCESS,UNCLEAR'],
            'section_id' => ['nullable', 'integer'],
            'staged_upload_ids' => ['required', 'array', 'min:1', 'max:'.$maxAttachments],
            'staged_upload_ids.*' => ['required', 'integer', 'distinct'],
        ]);

        $page = $path->pages()->where('pages.id', $validated['page_id'])->first();
        if (! $page) {
            abort(404, 'The selected page does not belong to this testing path.');
        }

        if (! empty($validated['section_id'])) {
            $request->validate([
                'section_id' => [Rule::exists('sections', 'id')->where('page_id', $page->id)],
            ]);
        }

        $projectProfile = TestProfile::where('project_id', $project->id)
            ->findOrFail($validated['test_profile_id']);
        $testerProfile = ! empty($validated['tester_profile_id'])
            ? TesterProfile::where('user_id', $user->id)->findOrFail($validated['tester_profile_id'])
            : null;
        $detectedWidth = isset($validated['detected_screen_width']) ? (int) $validated['detected_screen_width'] : null;
        $detectedHeight = isset($validated['detected_screen_height']) ? (int) $validated['detected_screen_height'] : null;

        if ($role === 'TESTER' || $testerProfile !== null) {
            if (! $testerProfile) {
                return $this->errorResponse($request, 'tester_profile_id', 'Select a matching device profile before submitting.');
            }

            $mismatches = $matcher->mismatchReasons(
                $projectProfile,
                $testerProfile,
                $detectedWidth,
                $detectedHeight,
                $matcher->hasScreenSizeRequirement($projectProfile),
            );

            if ($mismatches !== []) {
                return $this->errorResponse($request, 'tester_profile_id', implode(' ', $mismatches));
            }
        }

        $uploadIds = array_map('intval', $validated['staged_upload_ids']);

        $result = DB::transaction(function () use (
            $project,
            $path,
            $page,
            $user,
            $projectProfile,
            $testerProfile,
            $detectedWidth,
            $detectedHeight,
            $validated,
            $uploadIds,
        ): ?array {
            $uploads = StagedSubmissionUpload::query()
                ->whereIn('id', $uploadIds)
                ->where('user_id', $user->id)
                ->where('project_id', $project->id)
                ->where('status', 'UPLOADED')
                ->whereNull('test_submission_id')
                ->lockForUpdate()
                ->get();

            if ($uploads->count() !== count($uploadIds)) {
                return null;
            }

            $now = now();
            $startedAt = ! empty($validated['started_at']) ? Carbon::parse($validated['started_at']) : $now;
            if ($startedAt->gt($now)) {
                $startedAt = $now;
            }

            $sessionCode = 'SES-'.Str::upper(Str::random(8));
            $session = TestSession::create([
                'session_code' => $sessionCode,
                'project_id' => $project->id,
                'test_path_id' => $path->id,
                'user_id' => $user->id,
                'test_profile_id' => $projectProfile->id,
                'tester_profile_id' => $testerProfile?->id,
                'detected_screen_width' => $detectedWidth,
                'detected_screen_height' => $detectedHeight,
                'current_page_id' => $page->id,
                'status' => 'COMPLETED',
                'started_at' => $startedAt,
                'last_activity_at' => $now,
                'completed_at' => $now,
            ]);

            $submission = TestSubmission::create([
                'organization_id' => $project->organization_id,
                'project_id' => $project->id,
                'test_session_id' => $session->id,
                'user_id' => $user->id,
                'test_profile_id' => $projectProfile->id,
                'test_path_id' => $path->id,
                'page_id' => $page->id,
                'section_id' => $validated['section_id'] ?? null,
                'feedback' => $validated['feedback'],
                'tag' => $validated['tag'] ?? 'ISSUE',
                'review_status' => 'PENDING_REVIEW',
                'processing_status' => 'PROCESSING',
                'detected_screen_width' => $detectedWidth,
                'detected_screen_height' => $detectedHeight,
                'submitted_at' => $now,
            ]);

            StagedSubmissionUpload::query()
                ->whereIn('id', $uploadIds)
                ->update([
                    'test_submission_id' => $submission->id,
                    'status' => 'PROCESSING',
                ]);

            ActivityLog::create([
                'project_id' => $project->id,
                'user_id' => $user->id,
                'message' => "Completed test on {$page->title} ({$sessionCode})",
            ]);

            ProcessTestSubmissionJob::dispatch($submission->id, $uploadIds)->afterCommit();

            return [
                'submission' => $submission,
                'session' => $session,
            ];
        });

        if ($result === null) {
            return $this->errorResponse(
                $request,
                'staged_upload_ids',
                'One or more uploaded files are incomplete or already submitted. Please try again.',
            );
        }

        /** @var TestSubmission $submission */
        $submission = $result['submission'];
        /** @var TestSession $session */
        $session = $result['session'];

        if ($request->expectsJson()) {
            return response()->json([
                'submission_id' => $submission->id,
                'session_code' => $session->session_code,
                'processing_status' => $submission->processing_status,
                'message' => 'Test submitted! Your recording is being finalized in the background.',
            ], 202);
        }

        return redirect()->back()->with('success', 'Test submitted! Your recording is being finalized in the background.');
    }

    public function store(Request $request, TestSession $session): RedirectResponse
    {
        $session = TestSession::whereKey($session->id)
            ->where('user_id', $request->user()->id)
            ->where('status', 'IN_PROGRESS')
            ->firstOrFail();

        $project = Project::findOrFail($session->project_id);
        $userRole = $project->effectiveRoleFor($request->user());
        if ($userRole === null) {
            abort(404);
        }

        if (! in_array($userRole, ['ADMIN', 'TESTER'], true)) {
            abort(403, 'Only project admins and testers can submit test feedback.');
        }

        $page = Page::where('project_id', $project->id)->findOrFail($session->current_page_id);
        $profile = $session->testProfile;

        if ($profile->project_id !== $project->id) {
            abort(404);
        }

        if ($session->test_path_id
            && ! $session->testPath()->firstOrFail()->pages()->where('pages.id', $page->id)->exists()) {
            abort(404);
        }

        $attachmentMimeRule = $page->capture_preference === 'screenshots'
            ? 'mimes:jpg,jpeg,png,webp'
            : 'mimes:jpg,jpeg,png,webp,mp4,webm,mov,mkv';

        $validated = $request->validate([
            'feedback' => ['required', 'string', 'max:10000'],
            'tag' => ['sometimes', 'string', 'in:ISSUE,SUCCESS,UNCLEAR'],
            'section_id' => [
                'nullable',
                'integer',
                Rule::exists('sections', 'id')->where('page_id', $page->id),
            ],
            'attachments' => ['required', 'array', 'min:1', 'max:'.config('platform.test_submissions.max_attachments')],
            'attachments.*' => [
                'required',
                'file',
                $attachmentMimeRule,
                'max:'.config('platform.test_submissions.max_attachment_size_kb'),
            ],
        ]);

        $storedPaths = [];

        try {
            DB::transaction(function () use ($validated, $request, $session, $project, $profile, $page, &$storedPaths): void {
                $submission = TestSubmission::create([
                    'organization_id' => $project->organization_id,
                    'project_id' => $project->id,
                    'test_session_id' => $session->id,
                    'user_id' => $request->user()->id,
                    'test_profile_id' => $profile->id,
                    'test_path_id' => $session->test_path_id,
                    'page_id' => $page->id,
                    'section_id' => $validated['section_id'] ?? null,
                    'feedback' => $validated['feedback'],
                    'tag' => $validated['tag'] ?? 'ISSUE',
                    'review_status' => 'PENDING_REVIEW',
                    'detected_screen_width' => $session->detected_screen_width,
                    'detected_screen_height' => $session->detected_screen_height,
                    'submitted_at' => now(),
                ]);

                foreach ($validated['attachments'] as $file) {
                    $path = $file->store("test-submissions/{$project->id}", 'local');
                    if ($path === false) {
                        throw new RuntimeException('A test submission attachment could not be stored.');
                    }

                    $storedPaths[] = $path;
                    $originalName = $file->getClientOriginalName();
                    $mimeType = $file->getMimeType() ?: 'application/octet-stream';
                    if ($mimeType === 'video/x-matroska' && str_ends_with(mb_strtolower($originalName), '.webm')) {
                        $mimeType = 'video/webm';
                    }

                    $submission->attachments()->create([
                        'file_path' => $path,
                        'original_name' => $originalName,
                        'mime_type' => $mimeType,
                        'file_size' => $file->getSize(),
                    ]);
                }
            });
        } catch (Throwable $exception) {
            Storage::disk('local')->delete($storedPaths);

            throw $exception;
        }

        return redirect()->route('test-sessions.runner', $session->id)
            ->with('success', 'Your test feedback was submitted.');
    }

    public function markReviewed(Request $request, TestSubmission $submission): RedirectResponse
    {
        $project = $submission->project;
        $userRole = $project->effectiveRoleFor($request->user());
        if ($userRole === null) {
            abort(404);
        }

        if (! in_array($userRole, ['ADMIN', 'DEVELOPER'], true)) {
            abort(403, 'Only project admins and developers can review test submissions.');
        }

        if ($submission->review_status !== 'ISSUE_RAISED') {
            $submission->update([
                'review_status' => 'REVIEWED',
                'reviewed_by_id' => $request->user()->id,
                'reviewed_at' => now(),
            ]);
        }

        return redirect()->back()->with('success', 'Submission marked as reviewed.');
    }

    public function storeComment(Request $request, TestSubmission $submission): RedirectResponse
    {
        $project = $submission->project;
        $user = $request->user();
        $userRole = $project->effectiveRoleFor($user);
        if ($userRole === null) {
            abort(404);
        }

        if ($userRole === 'TESTER' && $submission->user_id !== $user->id) {
            abort(403, 'You can only comment on your own test submissions.');
        }

        $validated = $request->validate([
            'body' => ['required', 'string', 'max:5000'],
        ]);

        TestSubmissionComment::create([
            'test_submission_id' => $submission->id,
            'user_id' => $user->id,
            'body' => $validated['body'],
        ]);

        $link = route('projects.submissions.index', $project->id);
        $now = now();

        if ($user->id !== $submission->user_id) {
            if ($project->effectiveRoleFor($submission->user) !== null) {
                Notification::create([
                    'user_id' => $submission->user_id,
                    'title' => 'Feedback on Your Test Submission',
                    'message' => "{$user->name} commented on your submission in {$project->name}.",
                    'link' => $link,
                ]);
            }
        } else {
            $activeProjectMemberIds = ProjectMember::query()
                ->where('project_id', $project->id)
                ->pluck('user_id');

            $orgManagerIds = $project->organization_id !== null
                ? OrganizationMember::query()
                    ->where('organization_id', $project->organization_id)
                    ->whereIn('role', ['ADMIN', 'PROJECT_MANAGER'])
                    ->pluck('user_id')
                : collect();

            $activeAllowedIds = $activeProjectMemberIds->merge($orgManagerIds)->unique();

            $recipientIds = ProjectMember::query()
                ->where('project_id', $project->id)
                ->where('role', 'ADMIN')
                ->pluck('user_id')
                ->merge($orgManagerIds)
                ->merge(
                    $submission->comments()->pluck('user_id')->intersect($activeAllowedIds),
                )
                ->unique()
                ->reject(fn (int $id): bool => $id === $user->id);

            $rows = $recipientIds->map(fn (int $recipientId): array => [
                'user_id' => $recipientId,
                'title' => 'Tester Replied on Submission',
                'message' => "{$user->name} replied on a test submission in {$project->name}.",
                'is_read' => false,
                'link' => $link,
                'created_at' => $now,
                'updated_at' => $now,
            ])->values()->all();

            if ($rows !== []) {
                Notification::insert($rows);
            }
        }

        return redirect()->back()->with('success', 'Feedback comment posted.');
    }

    public function destroy(Request $request, TestSubmission $submission): RedirectResponse
    {
        $role = $submission->project->effectiveRoleFor($request->user());
        if ($role === null) {
            abort(404);
        }

        if ($submission->user_id !== $request->user()->id) {
            abort(403, 'You can only delete your own test submissions.');
        }

        $deleteOutcome = DB::transaction(function () use ($submission): string {
            $lockedSubmission = TestSubmission::whereKey($submission->id)->lockForUpdate()->firstOrFail();

            if ($lockedSubmission->processing_status === 'PROCESSING') {
                return 'processing';
            }

            if ($lockedSubmission->issues()->exists()) {
                return 'has_issues';
            }

            $paths = $lockedSubmission->attachments()->pluck('file_path')->all();
            $lockedSubmission->delete();

            if ($paths !== []) {
                DB::afterCommit(function () use ($paths): void {
                    Storage::disk('local')->delete($paths);
                });
            }

            return 'deleted';
        });

        if ($deleteOutcome === 'processing') {
            return redirect()->back()->withErrors([
                'submission' => 'This submission is currently being processed in the background. Wait a moment before deleting it.',
            ]);
        }

        if ($deleteOutcome === 'has_issues') {
            return redirect()->back()->withErrors([
                'submission' => 'This submission cannot be deleted because an issue has been raised from it.',
            ]);
        }

        return redirect()->back()->with('success', 'Test submission deleted.');
    }

    private function errorResponse(Request $request, string $field, string $message): JsonResponse|RedirectResponse
    {
        if ($request->expectsJson()) {
            return response()->json([
                'message' => $message,
                'errors' => [$field => [$message]],
            ], 422);
        }

        return redirect()->back()->withErrors([$field => $message]);
    }

    public function showAttachment(Request $request, TestSubmissionAttachment $attachment): BinaryFileResponse
    {
        $submission = $attachment->submission;
        $role = $submission->project->effectiveRoleFor($request->user());
        if ($role === null) {
            abort(404);
        }

        if ($role === 'TESTER' && $submission->user_id !== $request->user()->id) {
            abort(404);
        }

        $disk = Storage::disk('local');
        if (! $disk->exists($attachment->file_path)) {
            abort(404);
        }

        $contentType = $attachment->mime_type;
        if ($contentType === 'video/x-matroska' && str_ends_with(mb_strtolower($attachment->original_name), '.webm')) {
            $contentType = 'video/webm';
        }

        return response()->file($disk->path($attachment->file_path), [
            'Content-Type' => $contentType,
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "default-src 'none'; sandbox",
        ]);
    }
}
