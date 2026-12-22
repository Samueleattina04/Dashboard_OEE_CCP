<?php

use Illuminate\Support\Facades\Schedule;

/*
 * Pianificazione (su Windows: Utilità di pianificazione esegue "php artisan schedule:run" ogni minuto, con
 * "se già in esecuzione non avviare una nuova istanza"). Per questo i comandi lunghi girano in background:
 * schedule:run deve terminare entro il minuto, altrimenti il minuto successivo (e la lettura del forno) salta.
 */

// CCP2: temperature del forno ogni minuto (prima di tutto, così non aspetta gli altri comandi)
Schedule::command('forno:campiona')
    ->everyMinute()
    ->withoutOverlapping(2);

// Il MES viene letto UNA volta ogni 15 minuti per macchina (decisione 05/11/2026, docs/02 §12).
Schedule::command('mes:importa')
    ->everyFifteenMinutes()
    ->withoutOverlapping(30)
    ->runInBackground();

// Google Sheet "Madero Tracking Omni" (movimenti dei forni), sola lettura. Si legge all'ingresso dell'operatore e con il
// pulsante Aggiorna; in più, se GOOGLE_SHEETS_MINUTI > 0, ogni N minuti (ogni importazione usa circa 4 richieste alle API).
$minutiFoglio = max(5, (int) config('tostatura.google.minuti', 0));
Schedule::command('gsheet:importa')
    ->cron($minutiFoglio < 60 ? "*/{$minutiFoglio} * * * *" : '0 */'.max(1, intdiv($minutiFoglio, 60)).' * * *')
    ->withoutOverlapping(30)
    ->runInBackground()
    ->when(fn () => (int) config('tostatura.google.minuti', 0) > 0
        && filled(config('tostatura.google.foglio_id')) && filled(config('tostatura.google.credenziali')));

// Ricalcolo notturno degli ultimi giorni dal solo DB applicativo (righe in ritardo, regole modificate)
Schedule::command('kpi:ricalcola')
    ->dailyAt('02:10')
    ->timezone('Europe/Rome')
    ->withoutOverlapping(120)
    ->runInBackground();

// NetPro live: stato di tutte le macchine e segnali in tempo reale, ogni 2 minuti (2 letture piccole: MACCHINE, FIOLINES)
Schedule::command('netpro:campiona')
    ->everyTwoMinutes()
    ->withoutOverlapping(5);
