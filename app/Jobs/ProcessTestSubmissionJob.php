<?php

namespace App\Jobs;

use App\Models\Notification;
use App\Models\OrganizationMember;
use App\Models\ProjectMember;
use App\Models\StagedSubmissionUpload;
use App\Models\TestSubmission;
use finfo;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

class ProcessTestSubmissionJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $timeout = 300;

    /**
     * @param  list<int>  $stagedUploadIds
     */
    public function __construct(
        public int $testSubmissionId,
        public array $stagedUploadIds,
    ) {}

    public function handle(): void
    {
        $disk = Storage::disk('local');

        $submission = TestSubmission::with(['project', 'page', 'user'])
            ->find($this->testSubmissionId);

        $uploads = StagedSubmissionUpload::query()
            ->whereIn('id', $this->stagedUploadIds)
            ->orderBy('id')
            ->get();

        if (! $submission) {
            foreach ($uploads as $upload) {
                $disk->deleteDirectory($upload->temp_directory);
            }

            return;
        }

        $allowedMimes = $submission->page?->capture_preference === 'screenshots'
            ? ['image/jpeg', 'image/png', 'image/webp']
            : ['image/jpeg', 'image/png', 'image/webp', 'video/mp4', 'video/webm', 'video/quicktime', 'video/x-matroska'];

        $maxBytes = (int) config('platform.test_submissions.max_attachment_size_kb') * 1024;
        $createdPaths = [];
        $attachmentPayloads = [];

        try {
            if ($uploads->isEmpty()) {
                throw new InvalidArgumentException('No uploaded files were found for this submission.');
            }

            $targetDir = "test-submissions/{$submission->project_id}";
            $disk->makeDirectory($targetDir);

            foreach ($uploads as $upload) {
                if ($upload->user_id !== $submission->user_id || $upload->project_id !== $submission->project_id) {
                    throw new InvalidArgumentException('An uploaded file did not belong to this submission.');
                }

                $extension = $this->safeExtension($upload->original_name, $upload->client_mime_type);
                $finalRelativePath = "{$targetDir}/".Str::random(40).($extension !== '' ? ".{$extension}" : '');
                $finalAbsolutePath = $disk->path($finalRelativePath);

                $outputHandle = fopen($finalAbsolutePath, 'wb');
                if ($outputHandle === false) {
                    throw new RuntimeException('Could not open destination file for submission attachment.');
                }

                $createdPaths[] = $finalRelativePath;
                $assembledBytes = 0;

                try {
                    for ($chunkIndex = 0; $chunkIndex < $upload->total_chunks; $chunkIndex++) {
                        $chunkRelative = "{$upload->temp_directory}/chunk_{$chunkIndex}";
                        if (! $disk->exists($chunkRelative)) {
                            throw new InvalidArgumentException("Upload chunk #{$chunkIndex} is missing for {$upload->original_name}.");
                        }

                        $chunkHandle = fopen($disk->path($chunkRelative), 'rb');
                        if ($chunkHandle === false) {
                            throw new RuntimeException("Could not read upload chunk #{$chunkIndex}.");
                        }

                        $copied = stream_copy_to_stream($chunkHandle, $outputHandle);
                        fclose($chunkHandle);

                        if ($copied === false) {
                            throw new RuntimeException("Failed copying chunk #{$chunkIndex}.");
                        }

                        $assembledBytes += $copied;
                        if ($assembledBytes > $maxBytes) {
                            $maxMb = (int) round($maxBytes / (1024 * 1024));

                            throw new InvalidArgumentException("{$upload->original_name} exceeds the maximum size of {$maxMb} MB.");
                        }
                    }
                } finally {
                    fclose($outputHandle);
                }

                if ($assembledBytes <= 0) {
                    throw new InvalidArgumentException("{$upload->original_name} is empty.");
                }

                $finfo = new finfo(FILEINFO_MIME_TYPE);
                $detectedMime = (string) ($finfo->file($finalAbsolutePath) ?: 'application/octet-stream');

                if ($this->isWebmFile($finalAbsolutePath, $upload->original_name, $detectedMime)) {
                    $detectedMime = 'video/webm';
                } elseif ($detectedMime === 'application/octet-stream'
                    && is_string($upload->client_mime_type)
                    && in_array($upload->client_mime_type, $allowedMimes, true)
                    && str_starts_with($upload->client_mime_type, 'video/')) {
                    // Fallback only if magic bytes match MP4/QuickTime ftyp box
                    if ($this->hasIsoBmffHeader($finalAbsolutePath)) {
                        $detectedMime = $upload->client_mime_type === 'video/quicktime' ? 'video/quicktime' : 'video/mp4';
                    }
                }

                if (! in_array($detectedMime, $allowedMimes, true)) {
                    throw new InvalidArgumentException("Unsupported file type ({$detectedMime}) for {$upload->original_name}.");
                }

                $attachmentPayloads[] = [
                    'file_path' => $finalRelativePath,
                    'original_name' => $upload->original_name,
                    'mime_type' => $detectedMime,
                    'file_size' => $assembledBytes,
                ];
            }

            DB::transaction(function () use ($submission, $uploads, $attachmentPayloads): void {
                foreach ($attachmentPayloads as $payload) {
                    $submission->attachments()->create($payload);
                }

                $submission->update([
                    'processing_status' => 'READY',
                    'processing_error' => null,
                ]);

                StagedSubmissionUpload::query()
                    ->whereIn('id', $uploads->pluck('id'))
                    ->update(['status' => 'COMPLETED']);
            });

            foreach ($uploads as $upload) {
                $disk->deleteDirectory($upload->temp_directory);
            }

            $this->notifyReviewers($submission);
        } catch (InvalidArgumentException $exception) {
            if ($createdPaths !== []) {
                $disk->delete($createdPaths);
            }

            $this->markFailed($submission, $uploads->pluck('id')->all(), $exception->getMessage());

            foreach ($uploads as $upload) {
                $disk->deleteDirectory($upload->temp_directory);
            }
        } catch (Throwable $exception) {
            if ($createdPaths !== []) {
                $disk->delete($createdPaths);
            }

            Log::error('Failed processing test submission upload.', [
                'test_submission_id' => $this->testSubmissionId,
                'error' => $exception->getMessage(),
            ]);

            throw $exception;
        }
    }

    public function failed(?Throwable $exception): void
    {
        $disk = Storage::disk('local');
        $submission = TestSubmission::find($this->testSubmissionId);
        $uploads = StagedSubmissionUpload::query()
            ->whereIn('id', $this->stagedUploadIds)
            ->get();

        if ($submission && $submission->processing_status !== 'READY') {
            $this->markFailed(
                $submission,
                $uploads->pluck('id')->all(),
                $exception?->getMessage() ?: 'Processing failed after multiple attempts.',
            );
        }

        foreach ($uploads as $upload) {
            $disk->deleteDirectory($upload->temp_directory);
        }
    }

    /**
     * @param  list<int>  $uploadIds
     */
    private function markFailed(TestSubmission $submission, array $uploadIds, string $reason): void
    {
        $submission->update([
            'processing_status' => 'FAILED',
            'processing_error' => Str::limit($reason, 500),
        ]);

        if ($uploadIds !== []) {
            StagedSubmissionUpload::query()
                ->whereIn('id', $uploadIds)
                ->update(['status' => 'FAILED']);
        }
    }

    private function notifyReviewers(TestSubmission $submission): void
    {
        $project = $submission->project;
        if (! $project) {
            return;
        }

        $projectAdminIds = ProjectMember::query()
            ->where('project_id', $project->id)
            ->where('role', 'ADMIN')
            ->pluck('user_id');

        $orgManagerIds = $project->organization_id !== null
            ? OrganizationMember::query()
                ->where('organization_id', $project->organization_id)
                ->whereIn('role', ['ADMIN', 'PROJECT_MANAGER'])
                ->pluck('user_id')
            : collect();

        $recipientIds = $projectAdminIds
            ->merge($orgManagerIds)
            ->unique()
            ->reject(fn (int $id): bool => $id === $submission->user_id)
            ->values();

        if ($recipientIds->isEmpty()) {
            return;
        }

        $now = now();
        $testerName = $submission->user?->name ?? 'A tester';
        $pageTitle = $submission->page?->title ?? 'a page';
        $link = route('projects.submissions.index', $project->id);

        $rows = $recipientIds->map(fn (int $recipientId): array => [
            'user_id' => $recipientId,
            'title' => 'New Test Submission Ready',
            'message' => "{$testerName} submitted a test for \"{$pageTitle}\" in {$project->name}.",
            'is_read' => false,
            'link' => $link,
            'created_at' => $now,
            'updated_at' => $now,
        ])->all();

        Notification::insert($rows);
    }

    private function safeExtension(string $originalName, ?string $clientMime): string
    {
        $ext = mb_strtolower(pathinfo($originalName, PATHINFO_EXTENSION));
        if (in_array($ext, ['jpg', 'jpeg', 'png', 'webp', 'mp4', 'webm', 'mov', 'mkv'], true)) {
            return $ext === 'mkv' ? 'webm' : $ext;
        }

        return match ($clientMime) {
            'image/jpeg' => 'jpg',
            'image/png' => 'png',
            'image/webp' => 'webp',
            'video/mp4' => 'mp4',
            'video/quicktime' => 'mov',
            'video/webm', 'video/x-matroska' => 'webm',
            default => '',
        };
    }

    private function isWebmFile(string $absolutePath, string $originalName, string $detectedMime): bool
    {
        if ($detectedMime === 'video/webm') {
            return true;
        }

        $endsWithWebm = str_ends_with(mb_strtolower($originalName), '.webm');
        if ($detectedMime === 'video/x-matroska' && $endsWithWebm) {
            return true;
        }

        if ($endsWithWebm && $detectedMime === 'application/octet-stream') {
            $header = file_get_contents($absolutePath, false, null, 0, 4);

            return $header !== false && bin2hex($header) === '1a45dfa3';
        }

        return false;
    }

    private function hasIsoBmffHeader(string $absolutePath): bool
    {
        $header = file_get_contents($absolutePath, false, null, 4, 4);

        return $header === 'ftyp';
    }
}
