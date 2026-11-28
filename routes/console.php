<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

// Ogni comando pianificato ha un lock anti-sovrapposizione di 10 minuti: con il predefinito (24 ore) un'esecuzione
// interrotta senza rilasciare il lock bloccherebbe il comando per un giorno intero.
Schedule::command('prices:import')->everyTwoMinutes()->withoutOverlapping(10);
Schedule::command('login-codes:prune')->everyFifteenMinutes()->withoutOverlapping(10);
Schedule::command('installations:prune')->dailyAt('03:00')->withoutOverlapping(10);
Schedule::command('prices:prune')->dailyAt('03:15')->withoutOverlapping(10);

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');
