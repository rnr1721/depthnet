<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What models cost, USD per 1M tokens.
 *
 *   provider        engine name (deepseek, claude, openrouter…)
 *   model           exact model id, or "*" for every model of the provider
 *   effective_from  the price applies to calls from this moment until a newer
 *                   row for the same model: a price change is a new row, so
 *                   history keeps the price it was actually billed at
 *   cache_read,     NULL = the provider has no separate price, billed as input
 *   cache_write
 *   peak            NULL, or JSON {timezone, days [1=Mon..7], windows
 *                   [["01:00","04:00"]…], except ["YYYY-MM-DD"…], multiplier}
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('model_prices', function (Blueprint $table) {
            $table->id();
            $table->string('provider', 60);
            $table->string('model', 191);
            $table->dateTime('effective_from');
            $table->decimal('input', 12, 6);
            $table->decimal('output', 12, 6);
            $table->decimal('cache_read', 12, 6)->nullable();
            $table->decimal('cache_write', 12, 6)->nullable();
            $table->json('peak')->nullable();
            $table->timestamps();

            $table->unique(['provider', 'model', 'effective_from']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('model_prices');
    }
};
