<?php

namespace App\Http\Controllers;

use App\Models\Page;
use App\Models\Project;
use App\Models\ProjectMember;
use App\Models\TestSession;
use App\Models\TestSubmission;
use App\Models\TestSubmissionAttachment;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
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
        $member = ProjectMember::where('project_id', $project->id)
            ->where('user_id', $request->user()->id)
            ->firstOrFail();

        $query = TestSubmission::with([
            'user:id,name',
            'testProfile:id,device_type,operating_system,browser',
            'testPath:id,name',
            'page:id,title',
            'section:id,title',
            'attachments',
        ])->where('project_id', $project->id);

        if ($member->role === 'TESTER') {
            $query->where('user_id', $request->user()->id);
        }

        $submissions = $query->latest('submitted_at')->paginate(20)->withQueryString();
        $submissions->getCollection()->each(function (TestSubmission $submission): void {
            $submission->attachments->each(function (TestSubmissionAttachment $attachment): void {
                $attachment->setAttribute('url', route('test-submissions.attachments.show', $attachment->id));
            });
        });

        return Inertia::render('Projects/Submissions', [
            'project' => $project,
            'userRole' => $member->role,
            'currentUserId' => $request->user()->id,
            'submissions' => $submissions,
        ]);
    }

    public function store(Request $request, TestSession $session): RedirectResponse
    {
        $session = TestSession::whereKey($session->id)
            ->where('user_id', $request->user()->id)
            ->where('status', 'IN_PROGRESS')
            ->firstOrFail();

        $member = ProjectMember::where('project_id', $session->project_id)
            ->where('user_id', $request->user()->id)
            ->firstOrFail();

        if (! in_array($member->role, ['ADMIN', 'TESTER'], true)) {
            abort(403, 'Only project admins and testers can submit test feedback.');
        }

        $project = Project::findOrFail($session->project_id);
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
            : 'mimes:jpg,jpeg,png,webp,mp4,webm,mov';

        $validated = $request->validate([
            'feedback' => ['required', 'string', 'max:10000'],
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
                    'submitted_at' => now(),
                ]);

                foreach ($validated['attachments'] as $file) {
                    $path = $file->store("test-submissions/{$project->id}", 'local');
                    if ($path === false) {
                        throw new RuntimeException('A test submission attachment could not be stored.');
                    }

                    $storedPaths[] = $path;
                    $submission->attachments()->create([
                        'file_path' => $path,
                        'original_name' => $file->getClientOriginalName(),
                        'mime_type' => $file->getMimeType(),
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

    public function destroy(Request $request, TestSubmission $submission): RedirectResponse
    {
        if ($submission->user_id !== $request->user()->id) {
            abort(403, 'You can only delete your own test submissions.');
        }

        $paths = $submission->attachments()->pluck('file_path')->all();
        $submission->delete();

        if ($paths !== [] && ! Storage::disk('local')->delete($paths)) {
            throw new RuntimeException('The submission was deleted, but one or more stored attachments could not be removed.');
        }

        return redirect()->back()->with('success', 'Test submission deleted.');
    }

    public function showAttachment(Request $request, TestSubmissionAttachment $attachment): BinaryFileResponse
    {
        $submission = $attachment->submission;
        if ($submission->user_id !== $request->user()->id) {
            $member = ProjectMember::where('project_id', $submission->project_id)
                ->where('user_id', $request->user()->id)
                ->firstOrFail();

            if (! in_array($member->role, ['ADMIN', 'DEVELOPER'], true)) {
                abort(404);
            }
        }

        $disk = Storage::disk('local');
        if (! $disk->exists($attachment->file_path)) {
            abort(404);
        }

        return response()->file($disk->path($attachment->file_path), [
            'Content-Type' => $attachment->mime_type,
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "default-src 'none'; sandbox",
        ]);
    }
}
