<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The style tagger's embedding of each song it heard, and the average
     * embedding of every genre, learned from the songs creators filed under it.
     */
    public function up(): void
    {
        Schema::create('style_embeddings', function (Blueprint $table) {
            $table->id();
            $table->morphs('embeddable');
            $table->jsonb('vector');
            $table->timestampsTz();

            $table->unique(['embeddable_type', 'embeddable_id']);
        });

        Schema::create('genre_style_profiles', function (Blueprint $table) {
            $table->id();
            $table->foreignId('genre_id')->unique()->constrained('genres')->cascadeOnDelete();
            $table->jsonb('centroid');
            $table->unsignedInteger('samples');
            $table->timestampsTz();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('genre_style_profiles');
        Schema::dropIfExists('style_embeddings');
    }
};
