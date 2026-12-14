<?php

namespace App\GoogleSheet;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Lettura del Google Sheet con un service account e ambito SOLO LETTURA (spreadsheets.readonly).
 * Il file JSON delle credenziali resta sul server, fuori da public/ (percorso in GOOGLE_SHEETS_CREDENZIALI):
 * il suo contenuto non viene mai scritto nei log.
 */
class ClientGoogleSheets implements SorgenteFoglio
{
    private const AMBITO = 'https://www.googleapis.com/auth/spreadsheets.readonly';

    public function righe(string $scheda, int $da, int $a, string $ultimaColonna): array
    {
        $id = (string) config('tostatura.google.foglio_id');
        if ($id === '') {
            throw new RuntimeException('GOOGLE_SHEETS_ID non configurato nel file .env.');
        }
        $intervallo = "'".str_replace("'", "''", $scheda)."'!A{$da}:{$ultimaColonna}{$a}";
        $risposta = Http::withToken($this->token())->timeout(60)->retry(2, 2000, throw: false)
            ->get('https://sheets.googleapis.com/v4/spreadsheets/'.rawurlencode($id).'/values/'.rawurlencode($intervallo), [
                'majorDimension' => 'ROWS',
                'valueRenderOption' => 'UNFORMATTED_VALUE',
                'dateTimeRenderOption' => 'SERIAL_NUMBER',
            ]);
        if (! $risposta->successful()) {
            throw new RuntimeException("Google Sheets: lettura di {$intervallo} non riuscita (HTTP {$risposta->status()}): "
                .substr((string) $risposta->json('error.message', $risposta->body()), 0, 300));
        }

        return $risposta->json('values', []);
    }

    private function token(): string
    {
        return Cache::remember('google_sheets_token', now()->addMinutes(50), function () {
            $percorso = (string) config('tostatura.google.credenziali');
            if ($percorso === '' || ! is_readable($percorso)) {
                throw new RuntimeException('File delle credenziali Google non trovato o non leggibile (GOOGLE_SHEETS_CREDENZIALI).');
            }
            $cred = json_decode((string) file_get_contents($percorso), true);
            if (($cred['type'] ?? null) !== 'service_account' || empty($cred['private_key']) || empty($cred['client_email'])) {
                throw new RuntimeException('Il file delle credenziali Google non è di un service account (type = service_account).');
            }
            $uri = $cred['token_uri'] ?? 'https://oauth2.googleapis.com/token';
            $ora = time();
            $b64 = fn (string $s) => rtrim(strtr(base64_encode($s), '+/', '-_'), '=');
            $testo = $b64(json_encode(['alg' => 'RS256', 'typ' => 'JWT'])).'.'.$b64(json_encode([
                'iss' => $cred['client_email'], 'scope' => self::AMBITO, 'aud' => $uri, 'iat' => $ora, 'exp' => $ora + 3600,
            ]));
            if (! openssl_sign($testo, $firma, $cred['private_key'], OPENSSL_ALGO_SHA256)) {
                throw new RuntimeException('Chiave privata del service account non valida.');
            }
            $risposta = Http::asForm()->timeout(30)->post($uri, [
                'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
                'assertion' => $testo.'.'.$b64($firma),
            ]);
            if (! $risposta->successful() || ! $risposta->json('access_token')) {
                throw new RuntimeException('Google: autenticazione del service account non riuscita (HTTP '.$risposta->status().').');
            }

            return (string) $risposta->json('access_token');
        });
    }
}
