<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * What a genre sounds like on Toneflix: the unit length average of the style
 * embeddings of tracks filed under it.
 *
 * @property list<float> $centroid
 */
class GenreStyleProfile extends Model
{
    protected $fillable = [
        'genre_id',
        'centroid',
        'samples',
    ];

    protected function casts(): array
    {
        return [
            'centroid' => 'array',
            'samples' => 'integer',
        ];
    }

    public function genre(): BelongsTo
    {
        return $this->belongsTo(Genre::class);
    }
}
