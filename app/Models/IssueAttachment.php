<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class IssueAttachment extends Model
{
    use HasFactory;

    protected $fillable = [
        'issue_id',
        'file_type',
        'file_url',
        'file_name',
        'file_size',
    ];

    public function issue()
    {
        return $this->belongsTo(Issue::class);
    }
}
