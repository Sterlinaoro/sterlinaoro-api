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
            // Su MySQL l'indice unico (user_id, ...) puo aver sostituito l'indice implicito della chiave esterna
            // user_id: senza questo indice dropUnique fallirebbe (errore 1553, indice richiesto dalla FK).
            // Solo se manca: un secondo ciclo rollback/migrate non deve ricreare l'indice lasciato dal primo rollback.
            if (! Schema::hasIndex('quote_requests', ['user_id'])) {
                $table->index('user_id');
            }
            $table->dropUnique(['user_id', 'idempotency_key_hash']);
            $table->dropColumn('idempotency_key_hash');
        });
    }
};
