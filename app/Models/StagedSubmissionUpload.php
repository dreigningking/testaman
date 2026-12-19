<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class StagedSubmissionUpload extends Model
{
    protected $fillable = [
        'upload_uuid',
        'user_id',
        'project_id',
        'test_submission_id',
        'original_name',
        'client_mime_type',
        'total_chunks',
        'received_chunks',
        'total_size',
        'status',
        'temp_directory',
    ];

    protected function casts(): array
    {
        return [
            'total_chunks' => 'integer',
            'received_chunks' => 'integer',
            'total_size' => 'integer',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    public function submission(): BelongsTo
    {
        return $this->belongsTo(TestSubmission::class, 'test_submission_id');
    }
}
