<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Installazione anonima: nessun riferimento a users (separazione account / soglie).
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('installations', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->string('secret_hash', 64);
            $table->string('push_token')->nullable();
            $table->string('platform', 10); // ios | android
            $table->timestamp('last_seen_at')->nullable();
            $table->timestamps();
        });

        Schema::create('thresholds', function (Blueprint $table) {
            $table->id();
            $table->foreignUlid('installation_id')->constrained('installations')->cascadeOnDelete();
            $table->string('kind', 3); // min | max
            $table->decimal('price_eur_g', 8, 2);
            $table->boolean('active')->default(true);
            $table->timestamp('triggered_at')->nullable();
            $table->timestamps();
            $table->unique(['installation_id', 'kind']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('thresholds');
        Schema::dropIfExists('installations');
    }
};
