<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Installazione anonima: nessun riferimento a users (separazione account / soglie) e nessun orario che permetta di
// collegarla a un account confrontando i tempi: id casuale (non un ULID, che contiene l'ora di creazione), niente
// created_at/updated_at, ultimo contatto solo come data.
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('installations', function (Blueprint $table) {
            $table->char('id', 32)->primary(); // bin2hex(random_bytes(16))
            $table->string('secret_hash', 64);
            $table->string('push_token')->nullable();
            $table->string('platform', 10); // ios | android
            $table->date('last_seen_on'); // data UTC dell'ultimo contatto
        });

        Schema::create('thresholds', function (Blueprint $table) {
            $table->char('installation_id', 32);
            $table->string('kind', 3); // min | max
            $table->decimal('price_eur_g', 8, 2);
            $table->boolean('active')->default(true);
            $table->timestamp('triggered_at')->nullable(); // dipende dal prezzo, non da un'azione dell'utente
            $table->primary(['installation_id', 'kind']);
            $table->foreign('installation_id')->references('id')->on('installations')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('thresholds');
        Schema::dropIfExists('installations');
    }
};
