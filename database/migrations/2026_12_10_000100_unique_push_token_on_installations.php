<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Per ogni codice doppio resta la riga con last_seen_on più recente (a parità, l'id maggiore): alle altre
        // il codice diventa null. Query builder e non SQL specifico, per funzionare su MySQL e su SQLite.
        $duplicates = DB::table('installations')
            ->whereNotNull('push_token')
            ->groupBy('push_token')
            ->havingRaw('count(*) > 1')
            ->pluck('push_token');

        foreach ($duplicates as $token) {
            $keep = DB::table('installations')
                ->where('push_token', $token)
                ->orderByDesc('last_seen_on')
                ->orderByDesc('id')
                ->value('id');

            DB::table('installations')
                ->where('push_token', $token)
                ->where('id', '!=', $keep)
                ->update(['push_token' => null]);
        }

        Schema::table('installations', function (Blueprint $table) {
            // I NULL non confliggono nell'indice unico.
            $table->unique('push_token');
        });
    }

    public function down(): void
    {
        // push_token non ha chiavi esterne: l'indice non serve ad altro, si può togliere.
        Schema::table('installations', function (Blueprint $table) {
            $table->dropUnique(['push_token']);
        });
    }
};
