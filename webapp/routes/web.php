<?php

use App\Http\Controllers\AccessoController;
use App\Http\Controllers\Admin\ConfigurazioneController;
use App\Http\Controllers\Admin\PostazioniController;
use App\Http\Controllers\Admin\UtentiController;
use App\Http\Controllers\ExportController;
use App\Http\Controllers\MacchinaController;
use App\Http\Controllers\NetProLiveController;
use App\Http\Controllers\OperatoriController;
use App\Http\Controllers\PanoramicaController;
use App\Http\Controllers\QualitaDatoController;
use App\Http\Controllers\StatoMacchineController;
use App\Http\Controllers\StoricoController;
use App\Http\Controllers\TostaturaController;
use Illuminate\Support\Facades\Route;

// Accesso (pubblico). La pagina di login è raggiungibile anche da un browser rimasto sulla postazione operatori.
Route::get('/login', [AccessoController::class, 'mostraLogin'])->name('login');
Route::middleware('guest')->group(function () {
    Route::post('/login', [AccessoController::class, 'login'])->middleware('throttle:5,1');
    Route::get('/invito/{token}', [AccessoController::class, 'mostraInvito'])->name('invito.mostra');
    Route::post('/invito/{token}', [AccessoController::class, 'accettaInvito'])->middleware('throttle:10,1')->name('invito.accetta');
    Route::get('/password-dimenticata', [AccessoController::class, 'mostraPasswordDimenticata'])->name('password.dimenticata');
    Route::post('/password-dimenticata', [AccessoController::class, 'richiediReset'])->middleware('throttle:3,10');
    Route::get('/reimposta/{token}', [AccessoController::class, 'mostraReset'])->name('reset.mostra');
    Route::post('/reimposta/{token}', [AccessoController::class, 'applicaReset'])->middleware('throttle:10,1')->name('reset.applica');
});
Route::post('/logout', [AccessoController::class, 'logout'])->middleware('auth')->name('logout');

// Viste OEE: Qualità in lettura + export; Direzione tutte le viste + export (non gli operatori di reparto)
Route::middleware(['auth', 'ruolo:superadmin,admin,direzione,qualita'])->group(function () {
    Route::get('/', PanoramicaController::class)->name('panoramica');
    Route::get('/stato', StatoMacchineController::class)->name('stato');
    Route::get('/macchine/{codice}', MacchinaController::class)->name('macchina');
    Route::get('/storico', StoricoController::class)->name('storico');
    Route::get('/qualita-dato', QualitaDatoController::class)->name('qualita_dato');
    Route::get('/netpro-live', NetProLiveController::class)->name('netpro_live');
    Route::get('/export/giornaliero.{formato}', [ExportController::class, 'giornaliero'])->name('export.giornaliero');
    Route::get('/export/confronto.{formato}', [ExportController::class, 'confronto'])->name('export.confronto');
});

// Configurazione: Admin e SuperAdmin
Route::middleware(['auth', 'ruolo:superadmin,admin'])->prefix('admin')->name('admin.')->group(function () {
    $c = ConfigurazioneController::class;
    Route::get('/configurazione', [$c, 'index'])->name('configurazione');
    Route::get('/storico-modifiche', [$c, 'audit'])->name('audit');
    Route::post('/macchine/{macchina}/regola', [$c, 'aggiornaRegola'])->name('regola');
    Route::post('/macchine/{macchina}/attiva', [$c, 'impostaAttiva'])->name('macchina.attiva');
    Route::post('/macchine/aggiungi', [$c, 'aggiungiMacchina'])->name('macchina.aggiungi');
    Route::post('/macchine/{macchina}/capacita', [$c, 'aggiungiCapacita'])->name('capacita');
    Route::post('/macchine/{macchina}/target', [$c, 'aggiungiTarget'])->name('target');
    Route::post('/macchine/{macchina}/calendario', [$c, 'assegnaCalendario'])->name('assegna_calendario');
    Route::post('/calendari', [$c, 'creaCalendario'])->name('calendario.crea');
    Route::post('/calendari/{calendario}/turni', [$c, 'aggiungiTurno'])->name('turno.aggiungi');
    Route::delete('/turni/{turno}', [$c, 'eliminaTurno'])->name('turno.elimina');
    Route::post('/calendari/{calendario}/eccezioni', [$c, 'aggiungiEccezione'])->name('eccezione.aggiungi');
    Route::delete('/eccezioni/{eccezione}', [$c, 'eliminaEccezione'])->name('eccezione.elimina');
    Route::post('/importa-ora', [$c, 'importaOra'])->name('importa_ora');
    Route::post('/macchinari-google-sheet', [$c, 'salvaAbbinamento'])->name('abbinamento.salva');
    Route::delete('/macchinari-google-sheet/{abbinamento}', [$c, 'eliminaAbbinamento'])->name('abbinamento.elimina');
    Route::post('/ricalcola', [$c, 'ricalcola'])->name('ricalcola');
    // Postazione operatori: link dei tablet ed elenco nomi (Admin e SuperAdmin)
    Route::get('/postazioni', [PostazioniController::class, 'index'])->name('postazioni');
    Route::post('/postazioni', [PostazioniController::class, 'crea'])->name('postazioni.crea');
    Route::post('/postazioni/{postazione}/rigenera', [PostazioniController::class, 'rigenera'])->name('postazioni.rigenera');
    Route::post('/postazioni/{postazione}/attiva', [PostazioniController::class, 'attiva'])->name('postazioni.attiva');
    Route::post('/operatori-forno', [PostazioniController::class, 'aggiungiOperatore'])->name('operatori_forno.aggiungi');
    Route::post('/operatori-forno/{operatore}/attivo', [PostazioniController::class, 'attivoOperatore'])->name('operatori_forno.attivo');
});

// Utenti: solo SuperAdmin
Route::middleware(['auth', 'ruolo:superadmin'])->prefix('admin')->name('admin.')->group(function () {
    Route::get('/utenti', [UtentiController::class, 'index'])->name('utenti');
    Route::post('/utenti/invita', [UtentiController::class, 'invita'])->name('utenti.invita');
    Route::post('/utenti/{utente}', [UtentiController::class, 'aggiorna'])->name('utenti.aggiorna');
    Route::delete('/inviti/{id}', [UtentiController::class, 'revocaInvito'])->name('inviti.revoca');
    Route::post('/utenti/{utente}/reimposta-password', [UtentiController::class, 'reimpostaPassword'])->name('utenti.reset');
    Route::post('/richieste-reset/{id}/archivia', [UtentiController::class, 'ignoraRichiesta'])->name('richieste.archivia');
});

// Report di tostatura per lotto (CCP2): consultazione per tutti i ruoli; registrazione per operatori e Qualità;
// approvazione, riapertura e ricette per Qualità e amministratori (controlli nel controller).
Route::middleware(['auth', 'ruolo'])->prefix('tostatura')->name('tostatura.')->group(function () {
    $c = TostaturaController::class;
    Route::get('/', [$c, 'index'])->name('index');
    Route::get('/nuova', [$c, 'nuova'])->name('nuova');
    Route::post('/aggiorna-piani', [$c, 'aggiornaPiani'])->middleware('throttle:10,1')->name('aggiorna_piani');
    Route::post('/', [$c, 'crea'])->name('crea');
    Route::get('/ricette', [$c, 'ricette'])->name('ricette');
    Route::post('/ricette', [$c, 'salvaRicetta'])->name('ricette.salva');
    Route::get('/{tostatura}', [$c, 'mostra'])->whereNumber('tostatura')->name('mostra');
    Route::post('/{tostatura}/ora', [$c, 'ora'])->whereNumber('tostatura')->name('ora');
    Route::post('/{tostatura}/dati', [$c, 'dati'])->whereNumber('tostatura')->name('dati');
    Route::post('/{tostatura}/annulla-fase', [$c, 'annullaFase'])->whereNumber('tostatura')->name('annulla_fase');
    Route::post('/{tostatura}/conferma', [$c, 'conferma'])->whereNumber('tostatura')->name('conferma');
    Route::post('/{tostatura}/riapri', [$c, 'riapri'])->whereNumber('tostatura')->name('riapri');
    Route::post('/{tostatura}/approva', [$c, 'approva'])->whereNumber('tostatura')->name('approva');
    Route::delete('/{tostatura}', [$c, 'elimina'])->whereNumber('tostatura')->name('elimina');
    Route::get('/{tostatura}/pdf', [$c, 'pdf'])->whereNumber('tostatura')->name('pdf');
});

// Postazione operatori: link senza username e password (generato dal SuperAdmin), solo registrazione delle tostature
Route::get('/postazione/{codice}', [OperatoriController::class, 'entra'])->middleware('throttle:20,1')->name('postazione.entra');
Route::middleware('postazione')->prefix('operatori')->name('operatori.')->group(function () {
    $c = OperatoriController::class;
    Route::get('/', [$c, 'index'])->name('index');
    Route::post('/esci', [$c, 'esci'])->name('esci');
    Route::get('/chi', [$c, 'chi'])->name('chi');
    Route::post('/chi', [$c, 'salvaChi'])->name('chi.salva');
    Route::post('/aggiorna-piani', [$c, 'aggiornaPiani'])->middleware('throttle:10,1')->name('aggiorna_piani');
    Route::get('/nuova', [$c, 'nuova'])->name('nuova');
    Route::post('/', [$c, 'crea'])->name('crea');
    Route::get('/{tostatura}', [$c, 'mostra'])->whereNumber('tostatura')->name('mostra');
    Route::post('/{tostatura}/ora', [$c, 'ora'])->whereNumber('tostatura')->name('ora');
    Route::post('/{tostatura}/annulla-fase', [$c, 'annullaFase'])->whereNumber('tostatura')->name('annulla_fase');
    Route::post('/{tostatura}/lotto', [$c, 'lotto'])->whereNumber('tostatura')->name('lotto');
    Route::post('/{tostatura}/conferma', [$c, 'conferma'])->whereNumber('tostatura')->name('conferma');
});
