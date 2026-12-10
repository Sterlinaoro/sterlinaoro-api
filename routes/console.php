<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

// Ogni comando pianificato ha un lock anti-sovrapposizione di 10 minuti: con il predefinito (24 ore) un'esecuzione
// interrotta senza rilasciare il lock bloccherebbe il comando per un giorno intero.
// Orari giornalieri su minuti pari: girano anche con il cron di riserva ogni 2 minuti (docs/rilascio.md §3).
Schedule::command('prices:import')->everyTwoMinutes()->withoutOverlapping(10);
Schedule::command('login-codes:prune')->everyFifteenMinutes()->withoutOverlapping(10);
// Righe scadute di limiter, lock e sessioni (contengono impronte di email e IP): lo store database non le toglie da solo.
Schedule::command('expired-records:prune')->hourly()->withoutOverlapping(10);
Schedule::command('installations:prune')->dailyAt('03:00')->withoutOverlapping(10);
Schedule::command('tokens:prune')->dailyAt('03:20')->withoutOverlapping(10);
Schedule::command('prices:prune')->dailyAt('03:10')->withoutOverlapping(10);

// Nessun worker permanente sull'hosting: la coda (codici della pagina di cancellazione) la svuota lo scheduler.
Schedule::command('queue:work --stop-when-empty --max-time=50 --tries=3 --queue=default')
    ->everyMinute()->withoutOverlapping(10);
Schedule::command('queue:prune-failed --hours=24')->daily()->withoutOverlapping(10);

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');
