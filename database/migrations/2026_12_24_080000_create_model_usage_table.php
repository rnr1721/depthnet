<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * One row per finished model call: what it used and what it cost.
 *
 *   preset_id     the agent the call was made for (the cycle's preset, so the
 *                 agent also pays for its voices, RAG queries and compressor);
 *                 outside a cycle: the preset whose engine was called
 *   preset_name   kept, so spend survives a deleted preset or a killed spawn
 *   cycle_id      calls of one thinking cycle share it; NULL outside a cycle
 *   phase         innermost status phase (generate, rag_query, voice, compact…),
 *                 "background" outside a cycle
 *   input         ALL prompt tokens, cached ones included
 *   cache_read    part of input served from the cache; NULL = the provider
 *   cache_write   did not say (which is not the same as 0)
 *   reasoning     part of output
 *   cost          USD; NULL = unknown (no price set), never "free"
 *   cost_source   "price" (our price table) or "provider" (reported by the API)
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('model_usage', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('preset_id')->nullable();
            $table->string('preset_name', 255)->nullable();
            $table->string('cycle_id', 26)->nullable();
            $table->string('phase', 40);
            $table->string('provider', 60);
            $table->string('model', 191);
            $table->unsignedInteger('input')->default(0);
            $table->unsignedInteger('output')->default(0);
            $table->unsignedInteger('reasoning')->default(0);
            $table->unsignedInteger('cache_read')->nullable();
            $table->unsignedInteger('cache_write')->nullable();
            $table->decimal('cost', 14, 8)->nullable();
            $table->string('cost_source', 20)->nullable();
            $table->boolean('is_peak')->default(false);
            $table->timestamp('created_at')->useCurrent();

            $table->foreign('preset_id')->references('id')->on('ai_presets')->nullOnDelete();
            $table->index('created_at');
            $table->index(['preset_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('model_usage');
    }
};
