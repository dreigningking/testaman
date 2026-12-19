<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TestSubmissionComment extends Model
{
    use HasFactory;

    protected $fillable = [
        'test_submission_id',
        'user_id',
        'body',
    ];

    public function submission(): BelongsTo
    {
        return $this->belongsTo(TestSubmission::class, 'test_submission_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
