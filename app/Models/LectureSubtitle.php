<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class LectureSubtitle extends Model
{
    use HasFactory;

    protected $fillable = [
        'lecture_video_id',
        'created_by',
        'language_code',
        'language_label',
        'original_filename',
        'file_path',
        'source_format',
        'size_bytes',
    ];

    protected $casts = [
        'size_bytes' => 'integer',
    ];

    public function lecture()
    {
        return $this->belongsTo(LectureVideo::class, 'lecture_video_id');
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
