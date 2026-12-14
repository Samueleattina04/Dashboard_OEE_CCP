<?php

namespace App\GoogleSheet;

interface SorgenteFoglio
{
    /**
     * Righe da $da ad $a (numeri di riga del foglio, 1 = intestazione), colonne da A a $ultimaColonna.
     * Le righe vuote finali possono mancare. Date e ore: numero seriale (come Excel) oppure testo.
     *
     * @return list<list<mixed>>
     */
    public function righe(string $scheda, int $da, int $a, string $ultimaColonna): array;
}
