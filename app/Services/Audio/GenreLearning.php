<?php

namespace App\Services\Audio;

/**
 * What a round of genre learning found: how many genres got a profile, and
 * how often the profiles and the text prompts named a left-out track's own
 * genre.
 */
class GenreLearning
{
    public function __construct(
        public int $genres,
        public int $samples,
        public int $tested,
        public int $learnedRight,
        public int $heardRight,
    ) {}

    public function learnedAccuracy(): ?float
    {
        return $this->tested ? round($this->learnedRight / $this->tested, 3) : null;
    }

    public function heardAccuracy(): ?float
    {
        return $this->tested ? round($this->heardRight / $this->tested, 3) : null;
    }
}
