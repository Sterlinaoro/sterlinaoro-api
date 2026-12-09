<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('quote_requests', function (Blueprint $table) {
            // Impronta SHA-256 della chiave casuale inviata dall'app: mai il contenuto della richiesta.
            // I valori NULL (richieste senza chiave) non confliggono nell'indice unico.
            $table->char('idempotency_key_hash', 64)->nullable();
            $table->unique(['user_id', 'idempotency_key_hash']);
        });
    }

    public function down(): void
    {
        Schema::table('quote_requests', function (Blueprint $table) {
            $table->dropUnique(['user_id', 'idempotency_key_hash']);
            $table->dropColumn('idempotency_key_hash');
        });
    }
};
