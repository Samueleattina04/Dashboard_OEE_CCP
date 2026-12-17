<?php

namespace App\Console\Commands;

use App\Services\Tostatura\CampionatoreForno;
use Illuminate\Console\Command;
use Throwable;

class CampionaForno extends Command
{
    protected $signature = 'forno:campiona';

    protected $description = 'Lettura al minuto (sola lettura, FIOLINES) delle temperature del forno per il report di tostatura CCP2';

    public function handle(CampionatoreForno $campionatore): int
    {
        try {
            $r = $campionatore->campiona();
        } catch (Throwable $e) {
            $this->error('Forno: lettura non riuscita - '.$e->getMessage());

            return self::FAILURE;
        }
        if ($r['ferma'] !== null) {
            $this->warn("Forno: minuto non registrato ({$r['ferma']})");

            return self::SUCCESS;
        }
        $this->info("Forno: {$r['salvate']} letture salvate ({$r['valide']} valide, {$r['gia_presenti']} già presenti per questo minuto)");

        return self::SUCCESS;
    }
}
