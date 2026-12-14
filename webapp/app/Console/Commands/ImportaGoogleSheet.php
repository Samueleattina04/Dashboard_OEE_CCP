<?php

namespace App\Console\Commands;

use App\GoogleSheet\ClientGoogleSheets;
use App\GoogleSheet\FileXlsx;
use App\GoogleSheet\ImportatoreFoglio;
use Illuminate\Console\Command;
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
        try {
            $r = $importatore->importa($this->option('da-capo') || (bool) $file);
        } catch (Throwable $e) {
            $this->error('Google Sheet: importazione non riuscita - '.$e->getMessage());

            return self::FAILURE;
        }
        foreach ($r as $nome => $x) {
            $this->info("Google Sheet {$nome}: {$x['lette']} righe lette, {$x['importate']} dei forni importate (ultima riga {$x['ultima_riga']})");
        }

        return self::SUCCESS;
    }
}
