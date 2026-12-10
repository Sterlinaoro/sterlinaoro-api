<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Con utf8mb4_unicode_ci 'mário@x' = 'mario@x': due indirizzi diversi sarebbero la stessa riga. Le email sono ora
     * solo ASCII (validazione), e il confronto binario toglie l'ambiguita anche nel database. Solo MySQL: su SQLite
     * (test) il confronto e' gia esatto e non c'e nulla da fare. L'indice unico di users.email resta.
     */
    public function up(): void
    {
        $this->imposta('utf8mb4_bin');
    }

    public function down(): void
    {
        $this->imposta('utf8mb4_unicode_ci');
    }

    private function imposta(string $collation): void
    {
        if (DB::getDriverName() !== 'mysql') {
            return;
        }

        Schema::table('users', function (Blueprint $table) use ($collation) {
            $table->string('email')->collation($collation)->change();
        });
        Schema::table('login_codes', function (Blueprint $table) use ($collation) {
            $table->string('email')->collation($collation)->change();
        });
    }
};
