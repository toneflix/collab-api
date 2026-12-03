<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphTo;

/**
 * How the style tagger heard a track or a project track's mix: one unit
 * length vector per song.
 *
 * @property list<float> $vector
 */
class StyleEmbedding extends Model
{
    protected $fillable = [
        'embeddable_type',
        'embeddable_id',
        'vector',
    ];

    protected function casts(): array
    {
        return [
            'vector' => 'array',
        ];
    }

    public function embeddable(): MorphTo
    {
        return $this->morphTo();
    }
}
