<?php

namespace Tests\Feature;

use App\Enums\ContributorRole;
use App\Models\Artist;
use App\Models\Genre;
use App\Models\Release;
use App\Models\Track;
use App\Models\User;
use App\Services\Releases\StoreCodes;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Queue;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class StoreReadyReleaseTest extends TestCase
{
    use DatabaseTransactions;

    protected User $owner;

    protected Release $release;

    protected Track $track;

    protected function setUp(): void
    {
        parent::setUp();

        Queue::fake();

        $this->owner = User::factory()
            ->create();
        $this->release = Release::factory()
            ->create([
                'user_id' => $this->owner->id,
                'artist_id' => Artist::factory()->create()->id,
                'genre_id' => Genre::factory()->create()->id,
                'upc' => null,
                'cline' => null,
                'language' => null,
                'image' => 'cover.jpg',
            ]);
        $this->track = Track::factory()
            ->create([
                'release_id' => $this->release->id,
                'audio' => 'song.mp3',
            ]);
    }

    protected function form(array $extra = [], array $track = []): array
    {
        return [
            'title' => $this->release->title,
            'genre_id' => (string) $this->release->genre_id,
            'artist_id' => (string) $this->release->artist_id,
            'draft' => true,
            'tracks' => [[
                'id' => $this->track->id,
                'title' => $this->track->title,
                'genre_id' => (string) $this->release->genre_id,
                'artist_id' => (string) $this->release->artist_id,
                ...$track,
            ]],
            ...$extra,
        ];
    }

    public function test_store_codes_are_checked(): void
    {
        $this->assertTrue(StoreCodes::valid(StoreCodes::ISRC, 'US-S1Z-26-00001'));
        $this->assertFalse(StoreCodes::valid(StoreCodes::ISRC, 'US-S1Z-26-0001'));
        $this->assertTrue(StoreCodes::valid(StoreCodes::UPC, '036000291452'));
        $this->assertTrue(StoreCodes::valid(StoreCodes::UPC, '4006381333931'));
        $this->assertFalse(StoreCodes::valid(StoreCodes::UPC, '036000291453'));
        $this->assertTrue(StoreCodes::valid(StoreCodes::ISWC, 'T-034.524.680-1'));
        $this->assertFalse(StoreCodes::valid(StoreCodes::ISWC, 'T-034.524.680-2'));
    }

    public function test_release_keeps_store_details_and_track_credits(): void
    {
        Sanctum::actingAs($this->owner);

        $this
            ->putJson("/api/creator/releases/{$this->release->id}", $this->form([
                'upc' => '0360-0029-1452',
                'cline' => '2026 ABC Music',
                'language' => 'en',
            ], [
                'isrc' => 'us-s1z-26-00001',
                'iswc' => 'T-034.524.680-1',
                'language' => 'yo',
                'contributors' => [
                    ['name' => 'Ada Obi', 'role' => 'composer'],
                    ['name' => 'Kemi Ade', 'role' => 'producer'],
                ],
            ]))
            ->assertAccepted()
            ->assertJsonPath('data.upc', '036000291452')
            ->assertJsonPath('data.cline', '2026 ABC Music')
            ->assertJsonPath('data.language', 'en');

        $this->track->refresh();

        $this->assertSame('USS1Z2600001', $this->track->isrc);
        $this->assertSame('T0345246801', $this->track->iswc);
        $this->assertSame('yo', $this->track->language);
        $this->assertSame(
            [['Ada Obi', ContributorRole::COMPOSER], ['Kemi Ade', ContributorRole::PRODUCER]],
            $this->track
                ->contributors
                ->map(fn($contributor) => [$contributor->name, $contributor->role])
                ->all(),
        );

        $this
            ->getJson("/api/tracks/{$this->track->id}/credits")
            ->assertOk()
            ->assertJsonPath('data.contributors.1', ['name' => 'Kemi Ade', 'role' => 'Producer'])
            ->assertJsonPath('data.details.isrc', 'USS1Z2600001');
    }

    public function test_tracks_keep_their_credits_when_the_form_leaves_them_out(): void
    {
        Sanctum::actingAs($this->owner);

        $this->track->setContributors([['name' => 'Ada Obi', 'role' => 'composer']]);

        $this
            ->putJson("/api/creator/releases/{$this->release->id}", $this->form())
            ->assertAccepted();

        $this->assertSame(1, $this->track
            ->contributors()
            ->count());
    }

    public function test_an_empty_credits_field_clears_them(): void
    {
        Sanctum::actingAs($this->owner);

        $this->track->setContributors([['name' => 'Ada Obi', 'role' => 'composer']]);

        $this
            ->putJson("/api/creator/releases/{$this->release->id}", $this->form([], ['contributors' => '']))
            ->assertAccepted();

        $this->assertSame(0, $this->track
            ->contributors()
            ->count());
    }

    public function test_bad_codes_and_roles_are_refused(): void
    {
        Sanctum::actingAs($this->owner);

        $this
            ->putJson("/api/creator/releases/{$this->release->id}", $this->form(['upc' => '036000291453']))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['upc']);

        $this
            ->putJson("/api/creator/releases/{$this->release->id}", $this->form([], [
                'isrc' => 'NOTANISRC',
                'contributors' => [['name' => 'Ada', 'role' => 'dj']],
            ]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['tracks.0.isrc', 'tracks.0.contributors.0.role']);
    }

    public function test_a_upc_belongs_to_one_release(): void
    {
        Sanctum::actingAs($this->owner);

        Release::factory()
            ->create(['upc' => '036000291452']);

        $this
            ->putJson("/api/creator/releases/{$this->release->id}", $this->form(['upc' => '036000291452']))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['upc']);
    }

    public function test_readiness_lists_what_stores_still_need(): void
    {
        Sanctum::actingAs($this->owner);

        $response = $this
            ->getJson("/api/creator/releases/{$this->release->id}/store-readiness")
            ->assertOk()
            ->assertJsonPath('data.ready', false);

        $failing = collect($response->json('data.checks'))
            ->where('passed', false)
            ->map(fn($check) => $check['trackId'] ? "track:{$check['key']}" : $check['key'])
            ->values()
            ->all();

        $this->assertEqualsCanonicalizing(['cline', 'language', 'upc', 'track:isrc', 'track:composer'], $failing);
    }

    public function test_a_complete_release_is_store_ready(): void
    {
        Sanctum::actingAs($this->owner);

        $this->release->update([
            'upc' => '036000291452',
            'cline' => '2026 ABC Music',
            'language' => 'en',
        ]);
        $this->track->update(['isrc' => 'USS1Z2600001']);
        $this->track->setContributors([['name' => 'Ada Obi', 'role' => 'composer']]);

        $this
            ->getJson("/api/creator/releases/{$this->release->id}/store-readiness")
            ->assertOk()
            ->assertJsonPath('data.ready', true);
    }

    public function test_readiness_flags_isrcs_used_elsewhere(): void
    {
        Sanctum::actingAs($this->owner);

        $this->track->update(['isrc' => 'USS1Z2600001']);

        $other = Release::factory()
            ->create();
        Track::factory()
            ->create(['release_id' => $other->id, 'isrc' => 'USS1Z2600001']);

        $check = collect($this
            ->getJson("/api/creator/releases/{$this->release->id}/store-readiness")
            ->json('data.checks'))
            ->firstWhere('key', 'isrc');

        $this->assertFalse($check['passed']);
        $this->assertSame('Another account already uses this ISRC.', $check['hint']);
        $this->assertSame($this->track->id, $check['trackId']);
    }

    public function test_readiness_is_only_for_the_owner(): void
    {
        Sanctum::actingAs(User::factory()->create());

        $this
            ->getJson("/api/creator/releases/{$this->release->id}/store-readiness")
            ->assertNotFound();
    }
}
