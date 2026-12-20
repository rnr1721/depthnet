<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Pictures an agent made with the draw tool — its own gallery.
 *
 *   source   "svg" (drawn as code) or "<driver>:<model>" (generated)
 *   prompt   what was asked for (generated pictures)
 *   svg      the agent's own SVG source, kept so it can look at and rework it
 *   file     path on the local disk (drawings/<preset>/<uuid>.<ext>)
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('agent_drawings', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('preset_id');
            $table->string('source', 120);
            $table->text('prompt')->nullable();
            $table->mediumText('svg')->nullable();
            $table->string('file', 255);
            $table->string('mime', 40);
            $table->unsignedInteger('width')->nullable();
            $table->unsignedInteger('height')->nullable();
            $table->unsignedInteger('bytes');
            $table->timestamps();

            $table->foreign('preset_id')->references('id')->on('ai_presets')->onDelete('cascade');
            $table->index(['preset_id', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('agent_drawings');
    }
};
