<?php

namespace App\Models\Studio;

use App\Models\Reel\Reel;
use App\Models\Reel\Series;
use App\Models\Square\Post;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class StudioPost extends Model
{
    use HasFactory;

    protected $table = 'studio_posts';

    protected $fillable = [
        'account_id',
        'created_by_id',
        'type',
        'caption',
        'hashtags',
        'media',
        'sound_id',
        'series_id',
        'episode_number',
        'ai_generated',
        'scheduled_at',
        'decalage_max_minutes',
        'effective_scheduled_at',
        'status',
        'published_at',
        'published_post_id',
        'published_reel_id',
        'error_message',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'hashtags' => 'array',
            'media' => 'array',
            'ai_generated' => 'boolean',
            'episode_number' => 'integer',
            'decalage_max_minutes' => 'integer',
            'scheduled_at' => 'datetime',
            'effective_scheduled_at' => 'datetime',
            'published_at' => 'datetime',
        ];
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(User::class, 'account_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_id');
    }

    public function series(): BelongsTo
    {
        return $this->belongsTo(Series::class, 'series_id');
    }

    public function publishedPost(): BelongsTo
    {
        return $this->belongsTo(Post::class, 'published_post_id');
    }

    public function publishedReel(): BelongsTo
    {
        return $this->belongsTo(Reel::class, 'published_reel_id');
    }
}
