<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // What a modpack brought to a server: needed to update it, to take it off again, and to find the way back to what ran before.
        Schema::create('market_packs', function (Blueprint $table): void {
            $table->id();
            $table->unsignedInteger('server_id');
            $table->foreignId('change_id')->nullable()->constrained('market_changes')->nullOnDelete();
            $table->unsignedBigInteger('gone_by')->nullable();
            $table->json('about');
            $table->longText('files');
            $table->timestamps();
            $table->index(['server_id', 'gone_by']);
            $table->foreign('server_id')->references('id')->on('servers')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('market_packs');
    }
};
