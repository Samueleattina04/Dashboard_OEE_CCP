<?php

namespace App\Console\Commands;

use App\GoogleSheet\ClientGoogleSheets;
use App\GoogleSheet\FileXlsx;
use App\GoogleSheet\ImportatoreFoglio;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Throwable;

class ImportaGoogleSheet extends Command
{
    protected $signature = 'gsheet:importa
        {--file= : Importa da un file .xlsx scaricato dal Google Sheet invece che dalle API}
        {--da-capo : Rilegge tutto il foglio (prima importazione)}';

    protected $description = 'Importa (sola lettura) piani e movimenti dei forni dal Google Sheet Madero Tracking Omni';

    public function handle(): int
    {
        ini_set('memory_limit', '1536M');
        $file = $this->option('file');
        $importatore = new ImportatoreFoglio($file ? new FileXlsx($file) : app(ClientGoogleSheets::class));
        // Stesso blocco delle letture su richiesta (ingresso operatore, pulsante Aggiorna): mai due letture insieme
        $lock = Cache::lock('gsheet_importazione', 900);
        if (! $lock->get()) {
            $this->warn('Google Sheet: lettura già in corso, salto.');

            return self::SUCCESS;
        }
        try {
            $r = $importatore->importa($this->option('da-capo') || (bool) $file);
        } catch (Throwable $e) {
            $this->error('Google Sheet: importazione non riuscita - '.$e->getMessage());

            return self::FAILURE;
        } finally {
            $lock->release();
        }
        foreach ($r as $nome => $x) {
            $this->info("Google Sheet {$nome}: {$x['lette']} righe lette, {$x['importate']} dei forni importate (ultima riga {$x['ultima_riga']})");
        }

        return self::SUCCESS;
    }
}
