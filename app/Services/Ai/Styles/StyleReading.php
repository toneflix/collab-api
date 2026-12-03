<?php

namespace App\Services\Ai\Styles;

/**
 * What the style model heard in a song: label scores per group, and the
 * song's unit length embedding when the model sends one.
 */
class StyleReading
{
    /**
     * @param  array<string, array<int|string, float>>  $scores
     * @param  list<float>|null  $embedding
     */
    public function __construct(
        public array $scores,
        public ?array $embedding = null,
    ) {}
}
