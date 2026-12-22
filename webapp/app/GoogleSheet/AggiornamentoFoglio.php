<?php

namespace App\GoogleSheet;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Lettura del Google Sheet su richiesta: all'ingresso dell'operatore ("Chi sei?" → Entra) e con il pulsante Aggiorna.
 * Due letture ravvicinate non partono: se l'ultima è riuscita da meno di `minimo_secondi`, si usa quella
 * (le API di Google non sono illimitate). Una lettura già in corso (anche quella pianificata) non viene duplicata.
 */
class AggiornamentoFoglio
{
    public function __construct(private readonly SorgenteFoglio $sorgente) {}

    /** @return array{eseguito: bool, ok: bool, messaggio: string, dettaglio?: string} */
    public function aggiorna(): array
    {
        if (blank(config('tostatura.google.foglio_id')) || blank(config('tostatura.google.credenziali'))) {
            return ['eseguito' => false, 'ok' => false, 'messaggio' => 'Google Sheet non configurato sul server (GOOGLE_SHEETS_ID).'];
        }
        $recente = self::ultimoAggiornamento();
        $minimo = (int) config('tostatura.google.minimo_secondi', 60);
        if ($recente !== null && $recente->diffInSeconds(now(), true) < $minimo) {
            return ['eseguito' => false, 'ok' => true, 'messaggio' => 'Piani già aggiornati '.self::quando($recente).'.'];
        }
        $lock = Cache::lock('gsheet_importazione', 300);
        if (! $lock->get()) {
            return ['eseguito' => false, 'ok' => true, 'messaggio' => 'Lettura del Google Sheet già in corso: riprova tra qualche secondo.'];
        }
        try {
            ini_set('memory_limit', '1536M');
            set_time_limit(300);
            (new ImportatoreFoglio($this->sorgente))->importa();

            return ['eseguito' => true, 'ok' => true, 'messaggio' => 'Piani aggiornati dal Google Sheet adesso.'];
        } catch (Throwable $e) {
            Log::warning('Google Sheet: lettura su richiesta non riuscita - '.$e->getMessage());

            return ['eseguito' => true, 'ok' => false, 'messaggio' => 'Lettura del Google Sheet non riuscita: si usano i dati letti '
                .($recente ? self::quando($recente) : 'in precedenza').'.', 'dettaglio' => mb_substr($e->getMessage(), 0, 300)];
        } finally {
            $lock->release();
        }
    }

    /** Ultima lettura riuscita di entrambe le schede (la meno recente delle due). */
    public static function ultimoAggiornamento(): ?Carbon
    {
        $righe = DB::table('gs_sync')->pluck('ultimo_successo');
        if ($righe->isEmpty() || $righe->contains(null)) {
            return null;
        }

        return Carbon::parse($righe->min(), 'UTC');
    }

    public static function quando(?Carbon $c): string
    {
        if ($c === null) {
            return 'mai';
        }
        $locale = $c->copy()->setTimezone(config('dashboard.timezone_locale', 'Europe/Rome'));

        return $locale->isToday() ? 'alle '.$locale->format('H:i') : 'il '.$locale->format('d/m H:i');
    }
}
