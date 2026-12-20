<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Machines reached over SSH that serve as sandboxes ("ssh:<name>").
 *
 *   name          slug, the sandbox id after "ssh:" — [a-z0-9-], unique
 *   host/port     where to connect
 *   username      the account commands run as; never root
 *   private_key   OpenSSH private key DepthNet generated for this host,
 *                 encrypted with APP_KEY (cast)
 *   public_key    its public half, for the host's authorized_keys
 *   host_keys     the host's keys as pinned when the host was added
 *                 ("type base64" per line); a different key refuses to connect
 *   home          $HOME of username, detected on first use
 *   enabled       listed and usable by agents
 *   last_check    result of the last requirements check (JSON)
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sandbox_ssh_hosts', function (Blueprint $table) {
            $table->id();
            $table->string('name', 40)->unique();
            $table->text('description')->nullable();
            $table->string('host', 255);
            $table->unsignedInteger('port')->default(22);
            $table->string('username', 64);
            $table->text('private_key');
            $table->text('public_key');
            $table->text('host_keys');
            $table->string('home', 1024)->nullable();
            $table->boolean('enabled')->default(true);
            $table->json('last_check')->nullable();
            $table->timestamp('last_check_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sandbox_ssh_hosts');
    }
};
