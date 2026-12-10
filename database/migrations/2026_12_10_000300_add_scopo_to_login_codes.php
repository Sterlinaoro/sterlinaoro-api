<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // 'accesso' o 'cancellazione': ogni scopo ha le sue righe e il suo tetto di errori. Le righe precedenti (null)
        // non verificano piu: scadono comunque in 10 minuti.
        Schema::table('login_codes', function (Blueprint $table) {
            $table->string('scopo', 16)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('login_codes', function (Blueprint $table) {
            $table->dropColumn('scopo');
        });
    }
};
