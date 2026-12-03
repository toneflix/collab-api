<?php

namespace App\Console\Commands;

use App\Models\StyleEmbedding;
use App\Services\Audio\GenreProfiles;
use App\Services\Audio\StyleTagger;
use Illuminate\Console\Command;

class LearnGenres extends Command
{
    protected $signature = 'tags:learn-genres';

    protected $description = 'Learn what each genre sounds like from heard tracks, then suggest genres again';

    public function handle(GenreProfiles $profiles, StyleTagger $tagger): int
    {
        $learning = $profiles->learn();

        $this->info("Learned {$learning->genres} genres from {$learning->samples} tracks.");

        if ($learning->tested) {
            $this->line(sprintf(
                'Left-out tracks given their own genre: %d%% by the learned genres, %d%% by the text prompts (%d tracks).',
                $learning->learnedAccuracy() * 100,
                $learning->heardAccuracy() * 100,
                $learning->tested,
            ));
        }

        $rescored = 0;

        StyleEmbedding::query()
            ->with('embeddable')
            ->chunkById(200, function ($embeddings) use ($tagger, &$rescored) {
                foreach ($embeddings as $embedding) {
                    $owner = $embedding->embeddable?->setRelation('styleEmbedding', $embedding);

                    if ($owner && $tagger->relearn($owner)) {
                        $rescored++;
                    }
                }
            });

        $this->info("Scored {$rescored} songs against the learned genres.");

        return self::SUCCESS;
    }
}
