<?php

namespace App\Services\Audio;

use App\Models\GenreStyleProfile;
use App\Models\StyleEmbedding;
use App\Models\Track;
use Illuminate\Support\Facades\Cache;

/**
 * Learns what each genre sounds like on Toneflix from the tracks creators
 * filed under it, and scores a song's style embedding against those genres.
 * A genre gets a profile once enough tracks in it have been heard.
 */
class GenreProfiles
{
    /** Heard tracks a genre needs before it gets a profile */
    public const MIN_SAMPLES = 8;

    /** How sharply the scores favour the closest genre */
    public const SCALE = 40;

    /** Genre scores kept per song */
    public const KEEP = 5;

    protected const CACHE_KEY = 'styles::genre-profiles';

    /**
     * The learned genres, as genre ID => centroid.
     *
     * @return array<int, list<float>>
     */
    public function centroids(): array
    {
        return Cache::remember(self::CACHE_KEY, now()->addDay(), fn() => GenreStyleProfile::query()
            ->pluck('centroid', 'genre_id')
            ->map(fn($centroid) => is_string($centroid) ? json_decode($centroid, true) : $centroid)
            ->all());
    }

    /**
     * How much a song sounds like each learned genre, strongest first. The
     * scores of every learned genre add up to 1; only the top few are kept.
     * Empty while fewer than two genres are learned.
     *
     * @param  list<float>|null  $vector
     * @return array<int, float>
     */
    public function scores(?array $vector): array
    {
        $centroids = $this->centroids();

        if (! $vector || count($centroids) < 2) {
            return [];
        }

        return $this->softmax(array_map(fn(array $centroid) => $this->dot($vector, $centroid), $centroids));
    }

    /**
     * Rebuild every genre's profile from the heard tracks filed under it, and
     * measure how often the profiles name a track's own genre when that track
     * is left out of them.
     */
    public function learn(): GenreLearning
    {
        [$sums, $counts] = $this->sums();

        $profiled = array_filter($counts, fn(int $count) => $count >= self::MIN_SAMPLES);

        GenreStyleProfile::query()
            ->whereNotIn('genre_id', array_keys($profiled))
            ->delete();

        foreach ($profiled as $genreId => $count) {
            GenreStyleProfile::query()
                ->updateOrCreate(
                    ['genre_id' => $genreId],
                    ['centroid' => $this->normalize($sums[$genreId]), 'samples' => $count],
                );
        }

        Cache::forget(self::CACHE_KEY);

        return $this->measure($sums, $profiled);
    }

    /**
     * Sum the embeddings of heard tracks per genre.
     *
     * @return array{0: array<int, list<float>>, 1: array<int, int>}
     */
    protected function sums(): array
    {
        $sums = [];
        $counts = [];

        $this
            ->samples()
            ->chunkById(500, function ($rows) use (&$sums, &$counts) {
                foreach ($rows as $row) {
                    $genreId = (int) $row->genre_id;
                    $sums[$genreId] = $this->add($sums[$genreId] ?? null, $row->vector);
                    $counts[$genreId] = ($counts[$genreId] ?? 0) + 1;
                }
            }, 'style_embeddings.id', 'id');

        return [$sums, $counts];
    }

    /**
     * Leave each heard track out of its genre's profile in turn and check
     * which genre the profiles, and the text prompts it was first heard
     * against, name for it.
     *
     * @param  array<int, list<float>>  $sums
     * @param  array<int, int>  $profiled
     */
    protected function measure(array $sums, array $profiled): GenreLearning
    {
        $centroids = [];

        foreach (array_keys($profiled) as $genreId) {
            $centroids[$genreId] = $this->normalize($sums[$genreId]);
        }

        $learned = 0;
        $heard = 0;
        $total = 0;

        if (count($centroids) >= 2) {
            $this
                ->samples()
                ->addSelect('tracks.style_scores')
                ->whereIn('tracks.genre_id', array_keys($centroids))
                ->chunkById(500, function ($rows) use ($sums, $centroids, &$learned, &$heard, &$total) {
                    foreach ($rows as $row) {
                        $genreId = (int) $row->genre_id;
                        $own = $this->normalize($this->add($sums[$genreId], $row->vector, -1));
                        $closest = $this->closest($row->vector, [...$centroids, $genreId => $own]);
                        $prompts = (array) (json_decode((string) $row->style_scores, true)['genre'] ?? []);

                        arsort($prompts);

                        $learned += $closest === $genreId ? 1 : 0;
                        $heard += (int) array_key_first($prompts) === $genreId ? 1 : 0;
                        $total++;
                    }
                }, 'style_embeddings.id', 'id');
        }

        return new GenreLearning(
            genres: count($centroids),
            samples: array_sum($profiled),
            tested: $total,
            learnedRight: $learned,
            heardRight: $heard,
        );
    }

    /**
     * Released tracks with a genre and an embedding, one row each.
     */
    protected function samples()
    {
        return StyleEmbedding::query()
            ->join('tracks', 'tracks.id', '=', 'style_embeddings.embeddable_id')
            ->where('style_embeddings.embeddable_type', (new Track)->getMorphClass())
            ->whereNotNull('tracks.genre_id')
            ->select(['style_embeddings.id', 'style_embeddings.vector', 'tracks.genre_id']);
    }

    /**
     * @param  list<float>  $vector
     * @param  array<int, list<float>>  $centroids
     */
    protected function closest(array $vector, array $centroids): ?int
    {
        $sims = array_map(fn(array $centroid) => $this->dot($vector, $centroid), $centroids);

        arsort($sims);

        return array_key_first($sims);
    }

    /**
     * @param  array<int, float>  $sims
     * @return array<int, float>
     */
    protected function softmax(array $sims): array
    {
        $max = max($sims);
        $exp = array_map(fn(float $sim) => exp(self::SCALE * ($sim - $max)), $sims);
        $sum = array_sum($exp);

        $scores = array_map(fn(float $value) => round($value / $sum, 4), $exp);

        arsort($scores);

        return array_slice($scores, 0, self::KEEP, true);
    }

    /**
     * @param  list<float>|null  $sum
     * @param  list<float>  $vector
     * @return list<float>
     */
    protected function add(?array $sum, array $vector, int $sign = 1): array
    {
        $sum ??= array_fill(0, count($vector), 0.0);

        foreach ($vector as $i => $value) {
            $sum[$i] += $sign * $value;
        }

        return $sum;
    }

    /**
     * @param  list<float>  $a
     * @param  list<float>  $b
     */
    protected function dot(array $a, array $b): float
    {
        $sum = 0.0;

        foreach ($a as $i => $value) {
            $sum += $value * ($b[$i] ?? 0.0);
        }

        return $sum;
    }

    /**
     * @param  list<float>  $vector
     * @return list<float>
     */
    protected function normalize(array $vector): array
    {
        $length = sqrt($this->dot($vector, $vector)) ?: 1.0;

        return array_map(fn(float $value) => round($value / $length, 6), $vector);
    }
}
