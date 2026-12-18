<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Stamp every stored vector with the model that produced it, and give skill
 * items embeddings like the other memory stores.
 *
 * embedding_model = "driver:model" (EmbeddingServiceInterface::modelKey()).
 * Existing rows keep NULL = "unknown, assumed current model".
 */
return new class extends Migration
{
    private const TABLES = ['vector_memories', 'agent_journal', 'person_memories'];

    public function up(): void
    {
        foreach (self::TABLES as $table) {
            Schema::table($table, function (Blueprint $t) {
                $t->string('embedding_model', 191)->nullable()->after('embedding_dim');
            });
        }

        Schema::table('agent_skill_items', function (Blueprint $t) {
            $t->json('embedding')->nullable()->after('tfidf_vector');
            $t->unsignedSmallInteger('embedding_dim')->nullable()->after('embedding');
            $t->string('embedding_model', 191)->nullable()->after('embedding_dim');
        });
    }

    public function down(): void
    {
        foreach (self::TABLES as $table) {
            Schema::table($table, function (Blueprint $t) {
                $t->dropColumn('embedding_model');
            });
        }

        Schema::table('agent_skill_items', function (Blueprint $t) {
            $t->dropColumn(['embedding', 'embedding_dim', 'embedding_model']);
        });
    }
};
