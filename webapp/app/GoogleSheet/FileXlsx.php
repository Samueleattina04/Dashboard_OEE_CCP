<?php

namespace App\GoogleSheet;

use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use RuntimeException;
use XMLReader;
use ZipArchive;

/**
 * Stesso contenuto del Google Sheet scaricato come .xlsx (File → Scarica): importazione manuale o di prova.
 * Lettura in streaming (ZipArchive + XMLReader): il foglio ha decine di migliaia di righe con testi OCR lunghi.
 * Le date restano numeri seriali, come dalle API con dateTimeRenderOption=SERIAL_NUMBER.
 */
class FileXlsx implements SorgenteFoglio
{
    /** @var array<string, list<list<mixed>>> */
    private array $schede = [];

    private ?array $condivise = null;

    public function __construct(private readonly string $percorso) {}

    public function righe(string $scheda, int $da, int $a, string $ultimaColonna): array
    {
        if (! isset($this->schede[$scheda])) {
            $this->schede[$scheda] = $this->leggi($scheda, Coordinate::columnIndexFromString($ultimaColonna === 'ZZ' ? 'AZ' : $ultimaColonna));
        }

        return array_slice($this->schede[$scheda], $da - 1, $a - $da + 1);
    }

    /** @return list<list<mixed>> */
    private function leggi(string $scheda, int $limite): array
    {
        $zip = new ZipArchive;
        if ($zip->open($this->percorso) !== true) {
            throw new RuntimeException("File .xlsx non leggibile: {$this->percorso}");
        }
        try {
            $parte = $this->percorsoScheda($zip, $scheda);
            $this->condivise ??= $this->stringheCondivise($zip);
            $xml = new XMLReader;
            $xml->XML((string) $zip->getFromName($parte), null, LIBXML_PARSEHUGE | LIBXML_NONET);
            $righe = [];
            $riga = null;
            $numero = 0;
            while ($xml->read()) {
                if ($xml->nodeType === XMLReader::ELEMENT && $xml->localName === 'row') {
                    $numero = (int) $xml->getAttribute('r') ?: $numero + 1;
                    $riga = [];
                    if ($xml->isEmptyElement) {
                        $righe[$numero] = [];
                    }
                } elseif ($xml->nodeType === XMLReader::END_ELEMENT && $xml->localName === 'row') {
                    $righe[$numero] = $riga;
                } elseif ($xml->nodeType === XMLReader::ELEMENT && $xml->localName === 'c' && $riga !== null) {
                    $rif = (string) $xml->getAttribute('r');
                    $colonna = Coordinate::columnIndexFromString(preg_replace('/\d+/', '', $rif) ?: 'A');
                    $tipo = (string) $xml->getAttribute('t');
                    $nodo = $xml->isEmptyElement ? null : simplexml_load_string($xml->readOuterXml());
                    if ($colonna <= $limite && $nodo !== null) {
                        $riga[$colonna - 1] = $this->valore($nodo, $tipo);
                    }
                }
            }
            $xml->close();
        } finally {
            $zip->close();
        }
        if (! $righe) {
            return [];
        }
        $esito = [];
        for ($n = 1, $max = max(array_keys($righe)); $n <= $max; $n++) {
            $r = $righe[$n] ?? [];
            $lista = [];
            for ($i = 0, $fine = $r ? max(array_keys($r)) : -1; $i <= $fine; $i++) {
                $lista[] = $r[$i] ?? null;
            }
            $esito[] = $lista;
        }

        return $esito;
    }

    private function valore(\SimpleXMLElement $c, string $tipo): mixed
    {
        $v = isset($c->v) ? (string) $c->v : null;

        return match ($tipo) {
            's' => $this->condivise[(int) $v] ?? null,
            'inlineStr' => $this->testo($c->is),
            'b' => $v === '1',
            'str', 'e' => $v,
            default => $v === null ? null : (is_numeric($v) ? $v + 0 : $v),
        };
    }

    private function testo(?\SimpleXMLElement $si): string
    {
        if ($si === null) {
            return '';
        }
        if (isset($si->t)) {
            return (string) $si->t;
        }
        $s = '';
        foreach ($si->r as $r) {
            $s .= (string) $r->t;
        }

        return $s;
    }

    private function stringheCondivise(ZipArchive $zip): array
    {
        $contenuto = $zip->getFromName('xl/sharedStrings.xml');
        if ($contenuto === false) {
            return [];
        }
        $xml = new XMLReader;
        $xml->XML($contenuto, null, LIBXML_PARSEHUGE | LIBXML_NONET);
        $elenco = [];
        while ($xml->read()) {
            if ($xml->nodeType === XMLReader::ELEMENT && $xml->localName === 'si') {
                $elenco[] = $this->testo(simplexml_load_string($xml->readOuterXml()));
            }
        }

        return $elenco;
    }

    private function percorsoScheda(ZipArchive $zip, string $scheda): string
    {
        $libro = simplexml_load_string((string) $zip->getFromName('xl/workbook.xml'));
        $rels = simplexml_load_string((string) $zip->getFromName('xl/_rels/workbook.xml.rels'));
        $idRel = null;
        foreach ($libro->sheets->sheet as $s) {
            if ((string) $s['name'] === $scheda) {
                $idRel = (string) $s->attributes('http://schemas.openxmlformats.org/officeDocument/2006/relationships')['id'];
            }
        }
        if ($idRel === null) {
            throw new RuntimeException("Scheda \"{$scheda}\" non trovata nel file.");
        }
        foreach ($rels->Relationship as $r) {
            if ((string) $r['Id'] === $idRel) {
                $t = ltrim((string) $r['Target'], '/');

                return str_starts_with($t, 'xl/') ? $t : 'xl/'.$t;
            }
        }
        throw new RuntimeException("Scheda \"{$scheda}\": percorso non trovato nel file.");
    }
}
