<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // What is known about the files of a server, so that nothing has to be read twice.
        Schema::create('market_files', function (Blueprint $table): void {
            $table->id();
            $table->unsignedInteger('server_id');
            $table->char('path_key', 40);
            $table->text('path');
            $table->unsignedBigInteger('size')->default(0);
            $table->string('modified', 64)->default('');
            $table->char('sha1', 40)->nullable();
            $table->json('about')->nullable();
            $table->json('origin')->nullable();
            $table->unsignedBigInteger('change_id')->nullable();
            $table->timestamp('asked_at')->nullable();
            $table->unique(['server_id', 'path_key']);
            $table->foreign('server_id')->references('id')->on('servers')->cascadeOnDelete();
        });

        // Everything Market did to a server, with what is needed to go on after a stop and to take it back.
        Schema::create('market_changes', function (Blueprint $table): void {
            $table->id();
            $table->uuid()->unique();
            $table->unsignedInteger('server_id');
            $table->unsignedInteger('user_id')->nullable();
            $table->string('kind', 16);
            $table->string('status', 16);
            $table->json('about');
            $table->json('trouble')->nullable();
            $table->unsignedSmallInteger('tries')->default(0);
            $table->boolean('kept')->default(true);
            $table->timestamps();
            $table->index(['server_id', 'status']);
            $table->index(['status', 'updated_at']);
            $table->foreign('server_id')->references('id')->on('servers')->cascadeOnDelete();
            $table->foreign('user_id')->references('id')->on('users')->nullOnDelete();
        });

        Schema::create('market_steps', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('change_id')->constrained('market_changes')->cascadeOnDelete();
            $table->unsignedInteger('place');
            $table->string('act', 12);
            $table->text('path');
            $table->json('data');
            $table->boolean('done')->default(false);
            $table->index(['change_id', 'done', 'place']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('market_steps');
        Schema::dropIfExists('market_changes');
        Schema::dropIfExists('market_files');
    }
};
