<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class OssAnnouncement extends Model
{
    protected $table = 'oss_announcements';
    protected $primaryKey = 'id';
    public $incrementing = false;
    protected $keyType = 'string';

    protected $fillable = [
        'id', 'title', 'content', 'image_path', 'status', 'is_pinned', 'publish_at', 'expires_at',
        'created_by', 'published_by', 'updated_by',
    ];

    protected function casts(): array
    {
        return ['is_pinned' => 'boolean', 'publish_at' => 'immutable_datetime', 'expires_at' => 'immutable_datetime'];
    }
}
