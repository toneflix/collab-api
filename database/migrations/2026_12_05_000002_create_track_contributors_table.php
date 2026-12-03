<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The people credited on a track by role, like composer or producer.
     * Tracks start with their release's composer.
     */
    public function up(): void
    {
        Schema::create('track_contributors', function (Blueprint $table) {
            $table->id();
            $table->foreignId('track_id')->constrained('tracks')->cascadeOnUpdate()->cascadeOnDelete();
            $table->string('name', 120);
            $table->string('role', 40)->index();
            $table->unsignedSmallInteger('position')->default(0);
            $table->timestamps();
            $table->index(['track_id', 'position']);
        });

        DB::table('tracks')
            ->join('releases', 'releases.id', '=', 'tracks.release_id')
            ->whereNotNull('releases.composer')
            ->where('releases.composer', '!=', '')
            ->select(['tracks.id', 'releases.composer'])
            ->chunkById(500, function ($tracks) {
                $now = now();

                $rows = $tracks
                    ->map(fn($track) => [
                        'track_id' => $track->id,
                        'name' => mb_substr(trim($track->composer), 0, 120),
                        'role' => 'composer',
                        'position' => 0,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ])
                    ->all();

                DB::table('track_contributors')->insert($rows);
            }, 'tracks.id', 'id');
    }

    public function down(): void
    {
        Schema::dropIfExists('track_contributors');
    }
};
