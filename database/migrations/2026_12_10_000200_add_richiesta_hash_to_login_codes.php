<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // HMAC della richiesta a cui il codice e' legato. Le righe precedenti (null) non verificano piu: scadono
        // comunque in 10 minuti.
        Schema::table('login_codes', function (Blueprint $table) {
            $table->string('richiesta_hash', 64)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('login_codes', function (Blueprint $table) {
            $table->dropColumn('richiesta_hash');
        });
    }
};
