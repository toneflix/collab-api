<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Recording and work codes belong to each track, and the release gets the
     * codes and lines stores ask for. Codes a single-track release had move to
     * its track.
     */
    public function up(): void
    {
        Schema::table('tracks', function (Blueprint $table) {
            $table->string('isrc', 12)->nullable()->index();
            $table->string('iswc', 11)->nullable();
            $table->string('language', 3)->nullable();
        });

        Schema::table('releases', function (Blueprint $table) {
            $table->string('upc', 13)->nullable()->index();
            $table->string('cline')->nullable();
            $table->string('language', 3)->nullable();
        });

        DB::table('releases')
            ->where(fn($q) => $q
                ->whereNotNull('isrc')
                ->orWhereNotNull('iswc'))
            ->orderBy('id')
            ->select(['id', 'isrc', 'iswc'])
            ->chunkById(200, function ($releases) {
                foreach ($releases as $release) {
                    $tracks = DB::table('tracks')
                        ->where('release_id', $release->id)
                        ->limit(2)
                        ->pluck('id');

                    if ($tracks->count() !== 1) {
                        continue;
                    }

                    DB::table('tracks')
                        ->where('id', $tracks->first())
                        ->update([
                            'isrc' => $this->code($release->isrc, 12),
                            'iswc' => $this->code($release->iswc, 11),
                        ]);
                }
            });

        Schema::table('releases', function (Blueprint $table) {
            $table->dropColumn(['isrc', 'iswc']);
        });
    }

    public function down(): void
    {
        Schema::table('releases', function (Blueprint $table) {
            $table->string('isrc')->nullable();
            $table->string('iswc')->nullable();
            $table->dropColumn(['upc', 'cline', 'language']);
        });

        Schema::table('tracks', function (Blueprint $table) {
            $table->dropColumn(['isrc', 'iswc', 'language']);
        });
    }

    /**
     * The code without separators, or null when it can't be one.
     */
    protected function code(?string $value, int $length): ?string
    {
        $code = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', (string) $value));

        return strlen($code) === $length ? $code : null;
    }
};
