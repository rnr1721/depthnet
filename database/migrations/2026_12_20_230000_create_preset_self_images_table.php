<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * How an agent chose to appear — its self-image — and every earlier one.
 *
 * Only the agent sets it, from a picture it drew itself (agent_drawings).
 * The file is a copy, so the self-image outlives the drawing. The current
 * one is the row without ended_at.
 *
 *   caption    what the agent said about it, if anything
 *   ended_by   replaced (a new one was chosen) | agent (it took it down) |
 *              admin (removed by an administrator — moderation, not authorship)
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('preset_self_images', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('preset_id');
            $table->unsignedBigInteger('drawing_id')->nullable();
            $table->string('file', 255);
            $table->string('mime', 40);
            $table->text('caption')->nullable();
            $table->timestamp('ended_at')->nullable();
            $table->string('ended_by', 20)->nullable();
            $table->timestamps();

            $table->foreign('preset_id')->references('id')->on('ai_presets')->onDelete('cascade');
            $table->foreign('drawing_id')->references('id')->on('agent_drawings')->nullOnDelete();
            $table->index(['preset_id', 'ended_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('preset_self_images');
    }
};
