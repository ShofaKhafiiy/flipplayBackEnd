<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class MediaProposal extends Model
{
    use HasFactory;

    public const MAX_PER_USER = 3;

    public const ALLOWED_TYPES = [
        'Anime',
        'Manga',
        'Drama',
        'Light Novel',
    ];

    protected $table = 'media_proposals';

    protected $fillable = [
        'user_id',
        'title',
        'type',
        'reason',
    ];

    /**
     * Pengguna yang mengirimkan usulan media ini.
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
