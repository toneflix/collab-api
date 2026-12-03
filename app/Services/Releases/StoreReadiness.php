<?php

namespace App\Services\Releases;

use App\Enums\ContributorRole;
use App\Models\Release;
use App\Models\Track;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * What a release still needs before music stores would take it: the codes,
 * rights lines and credits they ask for. It doesn't hold back publishing
 * on Toneflix Music.
 */
class StoreReadiness
{
    /** Tracks checked per query */
    public const BATCH = 100;

    /** @var Collection<int, StoreCheck>|null */
    protected ?Collection $checks = null;

    public function __construct(
        protected Release $release,
    ) {}

    /**
     * @return Collection<int, StoreCheck>
     */
    public function checks(): Collection
    {
        return $this->checks ??= $this
            ->releaseChecks()
            ->concat($this->trackChecks());
    }

    public function ready(): bool
    {
        return $this
            ->checks()
            ->every(fn(StoreCheck $check) => $check->passed);
    }

    /**
     * @return Collection<int, StoreCheck>
     */
    protected function releaseChecks(): Collection
    {
        $release = $this->release;

        $upcTaken = $release->upc && Release::query()
            ->withoutGlobalScopes()
            ->where('upc', $release->upc)
            ->whereKeyNot($release->id)
            ->exists();

        return collect([
            new StoreCheck('title', 'Release title', filled($release->title), 'basic'),
            new StoreCheck('artist', 'Primary artist', (bool) $release->artist_id, 'basic'),
            new StoreCheck('genre', 'Genre', (bool) $release->genre_id, 'basic'),
            new StoreCheck('artwork', 'Artwork', $this->hasArtwork(), 'basic'),
            new StoreCheck('label', 'Record label', filled($release->record_label), 'meta'),
            new StoreCheck('pline', '℗ line', filled($release->pline), 'meta', 'Who owns the sound recording, like 2026 ABC Music.'),
            new StoreCheck('cline', '© line', filled($release->cline), 'meta', 'Who owns the artwork and release text, like 2026 ABC Music.'),
            new StoreCheck('releaseDate', 'Release date', $release->release_date !== null, 'meta'),
            new StoreCheck('language', 'Language', filled($release->language), 'meta'),
            new StoreCheck(
                'upc',
                'UPC',
                StoreCodes::valid(StoreCodes::UPC, $release->upc) && ! $upcTaken,
                'meta',
                $upcTaken ? 'Another release already uses this UPC.' : 'The release barcode, 12 or 13 digits.',
            ),
            new StoreCheck('tracks', 'At least one track', (int) $release->tracks_count > 0, 'tracks'),
        ]);
    }

    /**
     * @return Collection<int, StoreCheck>
     */
    protected function trackChecks(): Collection
    {
        $checks = collect();
        $seen = [];

        $this->release
            ->tracks()
            ->select(['id', 'title', 'audio', 'isrc', 'release_id', 'project_track_id'])
            ->withExists([
                'contributors as has_composer' => fn(Builder $q) => $q->where('role', ContributorRole::COMPOSER),
                'projectTrack as has_preview' => fn(Builder $q) => $q
                    ->withoutGlobalScopes()
                    ->whereNotNull('preview'),
            ])
            ->chunkById(self::BATCH, function (Collection $tracks) use ($checks, &$seen) {
                $taken = $this->isrcsOfOthers($tracks);

                foreach ($tracks as $track) {
                    $checks->push(...$this->forTrack($track, $taken, $seen));
                }
            });

        return $checks;
    }

    /**
     * @param  list<string>  $taken  ISRCs other accounts use
     * @param  array<string, true>  $seen  ISRCs earlier tracks of the release use
     * @return list<StoreCheck>
     */
    protected function forTrack(Track $track, array $taken, array &$seen): array
    {
        $isrc = $track->isrc;
        $hint = match (true) {
            ! $isrc => 'The recording code, like USS1Z2600001.',
            ! StoreCodes::valid(StoreCodes::ISRC, $isrc) => 'This ISRC isn\'t valid.',
            in_array($isrc, $taken, true) => 'Another account already uses this ISRC.',
            isset($seen[$isrc]) => 'Another track on this release uses this ISRC.',
            default => '',
        };

        if ($isrc) {
            $seen[$isrc] = true;
        }

        return [
            $this->trackCheck($track, 'isrc', 'ISRC', $hint === '', $hint),
            $this->trackCheck($track, 'composer', 'Composer credit', (bool) $track->has_composer),
            $this->trackCheck($track, 'audio', 'Audio', (bool) $track->audio || (bool) $track->has_preview),
        ];
    }

    protected function trackCheck(Track $track, string $key, string $label, bool $passed, string $hint = ''): StoreCheck
    {
        return new StoreCheck($key, $label, $passed, 'tracks', $hint, (int) $track->id, (string) $track->title);
    }

    /**
     * ISRCs of these tracks that tracks outside the owner's releases use.
     *
     * @param  Collection<int, Track>  $tracks
     * @return list<string>
     */
    protected function isrcsOfOthers(Collection $tracks): array
    {
        $codes = $tracks
            ->pluck('isrc')
            ->filter()
            ->unique()
            ->values();

        if ($codes->isEmpty()) {
            return [];
        }

        return Track::query()
            ->withoutGlobalScopes()
            ->whereIn('isrc', $codes)
            ->whereDoesntHave('release', fn(Builder $q) => $q
                ->withoutGlobalScopes()
                ->where('user_id', $this->release->user_id))
            ->distinct()
            ->pluck('isrc')
            ->all();
    }

    protected function hasArtwork(): bool
    {
        if ($this->release->image) {
            return true;
        }

        return (bool) $this->release->project?->image;
    }
}
