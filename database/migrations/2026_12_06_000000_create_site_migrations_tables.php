<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('site_migrations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('status')->default('draft')->index();
            $table->string('domain');
            $table->unsignedBigInteger('source_server_id');
            $table->string('source_server_name');
            $table->unsignedBigInteger('source_site_id')->index();
            $table->unsignedBigInteger('target_server_id');
            $table->string('target_server_name');
            $table->unsignedBigInteger('target_site_id')->nullable();
            $table->json('options')->nullable();
            // Encrypted: these hold the site's .env and database credentials.
            $table->longText('snapshot')->nullable();
            $table->longText('state')->nullable();
            $table->json('preflight')->nullable();
            $table->string('source_alert')->nullable();
            $table->timestamp('source_checked_at')->nullable();
            $table->timestamp('rehearsed_at')->nullable();
            $table->timestamp('cut_over_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();
        });

        Schema::create('migration_runs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('site_migration_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('type');
            $table->string('status')->default('pending')->index();
            $table->json('options')->nullable();
            $table->timestamp('heartbeat_at')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();
        });

        Schema::create('migration_steps', function (Blueprint $table) {
            $table->id();
            $table->foreignId('migration_run_id')->constrained()->cascadeOnDelete();
            $table->unsignedInteger('position');
            $table->string('step');
            $table->string('label');
            $table->string('status')->default('pending');
            $table->longText('log')->nullable();
            $table->text('error')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();

            $table->unique(['migration_run_id', 'position']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('migration_steps');
        Schema::dropIfExists('migration_runs');
        Schema::dropIfExists('site_migrations');
    }
};
