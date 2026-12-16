<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class TestSubmissionAttachment extends Model
{
    protected $fillable = [
        'test_submission_id',
        'file_path',
        'original_name',
        'mime_type',
        'file_size',
    ];

    protected $hidden = [
        'file_path',
    ];

    public function submission()
    {
        return $this->belongsTo(TestSubmission::class, 'test_submission_id');
    }
}
