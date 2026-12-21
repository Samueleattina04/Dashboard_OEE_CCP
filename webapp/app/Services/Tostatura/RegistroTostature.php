<?php

namespace App\Services\Tostatura;

use App\Domain\ValutazioneTostatura;
use App\Models\AbbinamentoMacchinario;
use App\Models\OperatoreForno;
use App\Models\RicettaTostatura;
use App\Models\Tostatura;
use App\Models\User;
use DateTimeImmutable;
use DateTimeZone;
use Dompdf\Dompdf;
use Dompdf\Options;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

/**
 * Regole delle registrazioni di tostatura. Ogni azione è registrata in tostature_eventi (chi, quando, cosa, perché).
 * Dopo l'approvazione la registrazione e il PDF non sono più modificabili.
 */
class RegistroTostature
{
    public const CAMPI_ORA = [
        'riscaldamento_il' => 'Inizio riscaldamento',
        'ora_x' => 'Ora X – inizio tostatura (ingresso primo prodotto)',
        'ora_y' => 'Ora Y – fine tostatura (uscita ultimo prodotto)',
    ];

    /** Fasi in ordine obbligatorio: si registra solo la fase corrente, dopo l'ultima già registrata. */
    public const FASI = [
        'riscaldamento_il' => 'Inizio Riscaldamento',
        'ora_x' => 'Ingresso Primo Prodotto',
        'ora_y' => 'Uscita Ultimo Prodotto',
        'conferma' => 'Conferma Operatore Tostatura',
    ];

    /**
     * Fase da registrare adesso: quella che segue l'ultima fase già registrata (null se non c'è più nulla da fare).
     * Le registrazioni nate prima della sequenza obbligatoria, con fasi saltate, proseguono dall'ultima registrata.
     */
    public static function faseCorrente(Tostatura $t): ?string
    {
        if ($t->stato !== 'aperta') {
            return null;
        }
        $fasi = array_keys(self::FASI);
        $ultima = -1;
        foreach (array_keys(self::CAMPI_ORA) as $i => $campo) {
            if ($t->getRawOriginal($campo)) {
                $ultima = $i;
            }
        }

        return $fasi[$ultima + 1];
    }

    /** Ultima fase oraria registrata (quella che si può annullare), null se nessuna. */
    public static function ultimaFaseRegistrata(Tostatura $t): ?string
    {
        $ultima = null;
        foreach (array_keys(self::CAMPI_ORA) as $campo) {
            if ($t->getRawOriginal($campo)) {
                $ultima = $campo;
            }
        }

        return $ultima;
    }

    /**
     * Nuova registrazione: lotto e prodotto vengono SOLO da un piano recente non finito del forno nel Google Sheet.
     * Se il piano non ha ancora carichi, il lotto resta da scegliere (tra i lotti del piano) prima della conferma.
     */
    public function crea(array $dati, User $utente): Tostatura
    {
        $ricetta = RicettaTostatura::where('attiva', true)->findOrFail($dati['ricetta_id']);
        $piano = app(ControlloFoglio::class)->pianiRecenti()->firstWhere('id', $dati['gs_piano_id'] ?? null);
        if ($piano === null) {
            throw ValidationException::withMessages(['gs_piano_id' => 'Scegli un piano non finito del '.AbbinamentoMacchinario::gsDi()
                .' tra i "Piani recenti nel Google Sheet".']);
        }
        $lotto = trim((string) ($dati['lotto'] ?? ''));
        if ($piano->lotti !== [] && ! in_array($lotto, $piano->lotti, true)) {
            throw ValidationException::withMessages(['lotto' => 'Scegli uno dei lotti caricati nel piano.']);
        }
        if ($piano->lotti === []) {
            $lotto = '';
        }

        return DB::transaction(function () use ($piano, $lotto, $ricetta, $utente) {
            $t = Tostatura::create([
                'macchina' => config('tostatura.macchina'),
                'lotto' => $lotto,
                'prodotto' => (string) $piano->prodotto,
                'ricetta_id' => $ricetta->id,
                'ricetta' => self::copiaRicetta($ricetta),
                'gs_piano_id' => $piano->id,
                'creata_da' => $utente->id,
            ])->refresh();
            $this->evento($t, $utente, 'creata', ['lotto' => $t->lotto, 'prodotto' => $t->prodotto, 'ricetta' => $ricetta->codice,
                'gs_piano_id' => $t->gs_piano_id]);

            return $t;
        });
    }

    /** Registra un orario: "adesso" (pulsante) oppure inserito a mano, con motivo obbligatorio. */
    public function registraOra(Tostatura $t, string $campo, User $utente, ?DateTimeImmutable $manuale = null, ?string $motivo = null): void
    {
        $this->richiediAperta($t);
        if (! isset(self::CAMPI_ORA[$campo])) {
            throw ValidationException::withMessages(['campo' => 'Orario non valido.']);
        }
        $precedente = $t->istante($campo);
        $corrente = self::faseCorrente($t);
        $ordine = array_keys(self::FASI);
        if ($manuale === null && $precedente === null && $campo !== $corrente) {
            // Pulsante premuto fuori sequenza
            throw ValidationException::withMessages(['campo' => 'Fase non ancora disponibile: prima registra "'.self::FASI[$corrente].'".']);
        }
        if ($precedente === null && array_search($campo, $ordine, true) > array_search($corrente, $ordine, true)) {
            // A mano si può correggere una fase già registrata o completarne una precedente, non anticipare le successive
            throw ValidationException::withMessages(['campo' => 'Non si può inserire "'.self::FASI[$campo].'" prima di "'.self::FASI[$corrente].'".']);
        }
        if (($manuale !== null || $precedente !== null) && blank($motivo)) {
            throw ValidationException::withMessages(['motivo' => 'Indica il motivo: l\'orario è inserito a mano o ne sostituisce uno già registrato.']);
        }
        $adesso = now()->utc()->toDateTimeImmutable();
        $valore = ($manuale ?? $adesso)->setTimezone(new DateTimeZone('UTC'));
        if ($valore > $adesso->modify('+1 minute')) {
            throw ValidationException::withMessages(['ora' => 'L\'orario non può essere nel futuro.']);
        }
        $ore = ['riscaldamento_il' => $t->istante('riscaldamento_il'), 'ora_x' => $t->istante('ora_x'), 'ora_y' => $t->istante('ora_y')];
        $ore[$campo] = $valore;
        if ($ore['ora_x'] && $ore['ora_y'] && $ore['ora_y'] <= $ore['ora_x']) {
            throw ValidationException::withMessages(['ora' => 'L\'ora Y (fine) deve essere successiva all\'ora X (inizio).']);
        }
        if ($ore['riscaldamento_il'] && $ore['ora_x'] && $ore['riscaldamento_il'] > $ore['ora_x']) {
            throw ValidationException::withMessages(['ora' => 'L\'inizio del riscaldamento deve precedere l\'ora X.']);
        }
        if ($campo === 'ora_y' && ! $ore['ora_x']) {
            throw ValidationException::withMessages(['ora' => 'Registra prima l\'ora X (inizio tostatura).']);
        }

        DB::transaction(function () use ($t, $campo, $valore, $precedente, $utente, $manuale, $motivo) {
            $t->forceFill([$campo => $valore->format('Y-m-d H:i:s')])->save();
            $this->evento($t, $utente, $campo, [
                'valore' => $valore->format('Y-m-d H:i:s'),
                'precedente' => $precedente?->format('Y-m-d H:i:s'),
                'modo' => $manuale ? 'manuale' : 'pulsante',
            ], $motivo);
        });
    }

    public function modificaDati(Tostatura $t, array $dati, User $utente, ?string $motivo): void
    {
        $this->richiediAperta($t);
        $ricetta = RicettaTostatura::findOrFail($dati['ricetta_id']);
        $prima = ['lotto' => $t->lotto, 'prodotto' => $t->prodotto, 'ricetta' => $t->ricetta['codice'] ?? null];
        $dopo = ['lotto' => trim((string) ($dati['lotto'] ?? '')), 'prodotto' => trim((string) ($dati['prodotto'] ?? '')), 'ricetta' => $ricetta->codice];
        if ($t->gs_piano_id) {
            // Registrazione legata a un piano: prodotto dal piano, lotto solo tra quelli caricati nel piano
            $dopo['prodotto'] = $t->prodotto;
            if (! in_array($dopo['lotto'], app(ControlloFoglio::class)->lottiDelPiano($t->gs_piano_id), true)) {
                throw ValidationException::withMessages(['lotto' => 'Scegli uno dei lotti caricati nel piano del Google Sheet.']);
            }
        }
        if ($dopo['lotto'] === '' || $dopo['prodotto'] === '') {
            throw ValidationException::withMessages(['lotto' => 'Lotto e prodotto sono obbligatori.']);
        }
        if ($prima === $dopo) {
            return;
        }
        $primaScelta = $prima['lotto'] === '' && $prima['prodotto'] === $dopo['prodotto'] && $prima['ricetta'] === $dopo['ricetta'];
        if (blank($motivo) && ! $primaScelta) {   // la prima scelta del lotto non è una correzione
            throw ValidationException::withMessages(['motivo' => 'Indica il motivo della modifica.']);
        }
        DB::transaction(function () use ($t, $ricetta, $utente, $prima, $dopo, $motivo) {
            $t->forceFill(['lotto' => $dopo['lotto'], 'prodotto' => $dopo['prodotto'], 'ricetta_id' => $ricetta->id,
                'ricetta' => $ricetta->id === $t->ricetta_id ? $t->ricetta : self::copiaRicetta($ricetta)])->save();
            $this->evento($t, $utente, 'dati_modificati', ['prima' => $prima, 'dopo' => $dopo], $motivo);
        });
    }

    /**
     * Conferma dell'operatore di tostatura: con accesso personale vale l'utente; da una postazione (link senza
     * credenziali) l'operatore sceglie il suo nome dall'elenco, che viene registrato come dichiarato.
     */
    public function conferma(Tostatura $t, User $utente, ?string $nomeOperatore = null): void
    {
        if ($utente->ePostazione()) {
            $nomeOperatore = trim((string) $nomeOperatore);
            if ($nomeOperatore === '' || ! OperatoreForno::where('attivo', true)->where('nome', $nomeOperatore)->exists()) {
                throw ValidationException::withMessages(['operatore_nome' => 'Scegli il tuo nome dall\'elenco degli operatori.']);
            }
        } else {
            $nomeOperatore = null;
        }
        $this->richiediAperta($t);
        if (! $t->ora_x || ! $t->ora_y || self::faseCorrente($t) !== 'conferma') {
            throw ValidationException::withMessages(['conferma' => 'Per confermare servono prima Ingresso Primo Prodotto e Uscita Ultimo Prodotto.']);
        }
        if (blank($t->lotto)) {
            throw ValidationException::withMessages(['conferma' => 'Scegli prima il lotto (tra quelli caricati nel piano).']);
        }
        DB::transaction(function () use ($t, $utente, $nomeOperatore) {
            $t->forceFill(['stato' => 'confermata', 'operatore_id' => $utente->id, 'operatore_nome' => $nomeOperatore, 'confermata_il' => now()->utc()])->save();
            $this->evento($t, $utente, 'confermata', array_filter(['esito' => $this->valuta($t)['riepilogo']['esito'], 'operatore_dichiarato' => $nomeOperatore]));
        });
    }

    /** Annulla l'ultima fase registrata (orario tolto, valore precedente conservato nello storico). */
    public function annullaUltimaFase(Tostatura $t, User $utente, ?string $motivo): void
    {
        $this->richiediAperta($t);
        $campo = self::ultimaFaseRegistrata($t);
        if ($campo === null) {
            throw ValidationException::withMessages(['fase' => 'Non ci sono fasi da annullare.']);
        }
        if (blank($motivo)) {
            throw ValidationException::withMessages(['motivo' => 'Indica il motivo dell\'annullamento.']);
        }
        DB::transaction(function () use ($t, $campo, $utente, $motivo) {
            $precedente = $t->getRawOriginal($campo);
            $t->forceFill([$campo => null])->save();
            $this->evento($t, $utente, 'fase_annullata', ['campo' => $campo, 'precedente' => $precedente], $motivo);
        });
    }

    /** Eliminazione logica (Admin/SuperAdmin): non per le approvate, che hanno il PDF archiviato. */
    public function elimina(Tostatura $t, User $utente, ?string $motivo): void
    {
        if ($t->stato === 'approvata') {
            throw ValidationException::withMessages(['stato' => 'Una registrazione approvata (PDF archiviato) non si può eliminare.']);
        }
        if (blank($motivo)) {
            throw ValidationException::withMessages(['motivo' => 'Indica il motivo dell\'eliminazione.']);
        }
        DB::transaction(function () use ($t, $utente, $motivo) {
            $t->forceFill(['eliminata_da' => $utente->id, 'eliminata_motivo' => mb_substr(trim($motivo), 0, 500)])->save();
            $this->evento($t, $utente, 'eliminata', ['stato' => $t->stato], $motivo);
            $t->delete();
        });
    }

    /** La lettura al minuto si ferma per questa registrazione (azione di sistema, senza utente). */
    public function interrompiRegistrazione(Tostatura $t, DateTimeImmutable $minuto, string $motivo): void
    {
        DB::transaction(function () use ($t, $minuto, $motivo) {
            $t->forceFill(['registrazione_interrotta_il' => $minuto->format('Y-m-d H:i:s'), 'registrazione_motivo' => mb_substr($motivo, 0, 500)])->save();
            $t->eventi()->create(['user_id' => null, 'azione' => 'registrazione_interrotta', 'dettagli' => ['minuto' => $minuto->format('Y-m-d H:i:s')],
                'motivo' => mb_substr($motivo, 0, 500), 'creato_il' => now()->utc()->format('Y-m-d H:i:s.v')]);
        });
    }

    /** Restituisce all'operatore una registrazione confermata ma non ancora approvata. */
    public function riapri(Tostatura $t, User $utente, ?string $motivo): void
    {
        if ($t->stato !== 'confermata') {
            throw ValidationException::withMessages(['stato' => 'Si può riaprire solo una registrazione confermata e non approvata.']);
        }
        if (blank($motivo)) {
            throw ValidationException::withMessages(['motivo' => 'Indica il motivo della riapertura.']);
        }
        DB::transaction(function () use ($t, $utente, $motivo) {
            $t->forceFill(['stato' => 'aperta', 'operatore_id' => null, 'operatore_nome' => null, 'confermata_il' => null])->save();
            $this->evento($t, $utente, 'riaperta', null, $motivo);
        });
    }

    /** Approvazione del Responsabile (CQ-FG): decisione sul lotto, PDF archiviato con impronta SHA-256. */
    public function approva(Tostatura $t, User $utente, string $decisione, ?string $nc, ?string $note): void
    {
        if ($t->stato !== 'confermata') {
            throw ValidationException::withMessages(['stato' => 'Si può approvare solo una registrazione confermata dall\'operatore.']);
        }
        if (! in_array($decisione, ['rilasciato', 'bloccato'], true)) {
            throw ValidationException::withMessages(['decisione' => 'Scegli: lotto rilasciato o bloccato.']);
        }
        if ($t->operatore_id === $utente->id) {
            throw ValidationException::withMessages(['decisione' => 'L\'approvazione deve essere fatta da una persona diversa dall\'operatore che ha confermato.']);
        }
        $valutazione = $this->valuta($t);
        $esito = $valutazione['riepilogo']['esito'];
        if ($decisione === 'bloccato' && blank($nc)) {
            throw ValidationException::withMessages(['nc_numero' => 'Per un lotto bloccato indica il numero della non conformità (IO-80 §5).']);
        }
        if ($decisione === 'rilasciato' && $esito !== ValutazioneTostatura::CONFORME && blank($note)) {
            throw ValidationException::withMessages(['note' => 'Il CCP non risulta conforme o le letture sono incomplete: per rilasciare il lotto serve una motivazione nelle note.']);
        }

        DB::transaction(function () use ($t, $utente, $decisione, $nc, $note, $valutazione) {
            $t->forceFill([
                'stato' => 'approvata', 'approvatore_id' => $utente->id, 'approvata_il' => now()->utc(),
                'decisione' => $decisione, 'nc_numero' => $nc ?: null, 'note' => $note ?: $t->note, 'esito' => $valutazione,
            ])->save();
            $pdf = $this->pdf($t->fresh());
            $percorso = trim(config('tostatura.cartella_pdf'), '/').'/'.sprintf('tostatura_%06d_%s.pdf', $t->id,
                preg_replace('/[^A-Za-z0-9._-]+/', '-', $t->lotto));
            Storage::disk('local')->put($percorso, $pdf);
            $t->forceFill(['pdf_percorso' => $percorso, 'pdf_sha256' => hash('sha256', $pdf)])->save();
            $this->evento($t, $utente, 'approvata', ['decisione' => $decisione, 'nc_numero' => $nc, 'esito' => $valutazione['riepilogo']['esito'],
                'pdf_sha256' => $t->pdf_sha256]);
        });
    }

    /** Valutazione: congelata se approvata, altrimenti calcolata dalle letture al minuto. */
    public function valuta(Tostatura $t): ?array
    {
        if ($t->stato === 'approvata' && $t->esito) {
            return $t->esito;
        }
        $x = $t->istante('ora_x');
        $y = $t->istante('ora_y');
        if (! $x) {
            return null;
        }
        $fineProvvisoria = $y ?? now()->utc()->toDateTimeImmutable();
        if ($fineProvvisoria <= $x) {
            $fineProvvisoria = $x->modify('+1 minute');
        }

        return ValutazioneTostatura::calcola(
            $this->letture($t->macchina, $x->modify('-1 day'), $fineProvvisoria->modify('+1 hour')),
            $x, $fineProvvisoria, $t->istante('riscaldamento_il'), $t->limite(),
            (int) config('tostatura.minuti_prima_x', 10), $y ? (int) config('tostatura.minuti_dopo_y', 5) : 0,
        );
    }

    /** @return array<string, array{valore: ?float, valida: bool}> */
    public function letture(string $macchina, DateTimeImmutable $da, DateTimeImmutable $a): array
    {
        $esito = [];
        DB::table('forno_letture')->where('macchina', $macchina)->where('segnale', config('tostatura.segnale_ccp'))
            ->whereBetween('minuto', [$da->format('Y-m-d H:i:s'), $a->format('Y-m-d H:i:s')])
            ->orderBy('minuto')->get(['minuto', 'valore', 'valida'])
            ->each(function ($r) use (&$esito) {
                $esito[substr((string) $r->minuto, 0, 16)] = ['valore' => $r->valore === null ? null : (float) $r->valore, 'valida' => (bool) $r->valida];
            });

        return $esito;
    }

    public function pdf(Tostatura $t, bool $bozza = false): string
    {
        // Cartelle di lavoro dentro storage/ (scrivibile dal pool IIS): la cartella temporanea di sistema e vendor/
        // possono non esserlo per l'utente del sito.
        $temp = storage_path('app/dompdf/tmp');
        $font = storage_path('app/dompdf/font');
        foreach ([$temp, $font] as $cartella) {
            if (! is_dir($cartella)) {
                mkdir($cartella, 0775, true);
            }
        }
        $opzioni = new Options;
        $opzioni->set('defaultFont', 'DejaVu Sans');
        $opzioni->set('isRemoteEnabled', false);
        $opzioni->setTempDir($temp);
        $opzioni->setFontCache($font);
        $opzioni->setChroot([base_path(), $temp, $font]);
        $dompdf = new Dompdf($opzioni);
        $dompdf->setPaper('A4');
        $dompdf->loadHtml(view('tostatura.pdf', ['t' => $t, 'v' => $this->valuta($t), 'bozza' => $bozza])->render());
        $dompdf->render();

        return $dompdf->output();
    }

    public static function copiaRicetta(RicettaTostatura $r): array
    {
        return ['id' => $r->id, 'codice' => $r->codice, 'descrizione' => $r->descrizione, 'temperatura_c' => (float) $r->temperatura_c,
            'permanenza_min' => (int) $r->permanenza_min, 'limite_critico_c' => (float) $r->limite_critico_c];
    }

    private function richiediAperta(Tostatura $t): void
    {
        if (! $t->modificabile()) {
            throw ValidationException::withMessages(['stato' => 'La registrazione è già confermata o approvata: non è più modificabile.']);
        }
    }

    /** Nome dell'operatore scelto sulla postazione operatori: viene scritto in ogni evento registrato da qui in poi. */
    private ?string $operatoreDichiarato = null;

    public function perOperatore(?string $nome): static
    {
        $this->operatoreDichiarato = $nome !== null && trim($nome) !== '' ? trim($nome) : null;

        return $this;
    }

    private function evento(Tostatura $t, User $utente, string $azione, ?array $dettagli = null, ?string $motivo = null): void
    {
        if ($this->operatoreDichiarato !== null && ! isset($dettagli['operatore_dichiarato'])) {
            $dettagli = ($dettagli ?? []) + ['operatore_dichiarato' => $this->operatoreDichiarato];
        }
        $t->eventi()->create(['user_id' => $utente->id, 'azione' => $azione, 'dettagli' => $dettagli,
            'motivo' => $motivo ? mb_substr(trim($motivo), 0, 500) : null, 'creato_il' => now()->utc()->format('Y-m-d H:i:s.v')]);
    }
}
