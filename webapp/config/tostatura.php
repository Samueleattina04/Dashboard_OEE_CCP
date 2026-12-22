<?php

/*
 * Report di tostatura per lotto (CCP2, rif. IO-80). Vedi docs/06_report_tostatura.md.
 */
return [
    // Forno collegato al MES (FIOLINES) e segnali letti ogni minuto. Il segnale CCP è la temperatura camera di tostatura.
    'macchina' => env('TOSTATURA_MACCHINA', 'FORNOKING500'),
    'forno_descrizione' => env('TOSTATURA_FORNO_DESCRIZIONE', 'Brovind King 500'),
    'forno_matricola' => env('TOSTATURA_FORNO_MATRICOLA', ''),
    'segnale_ccp' => env('TOSTATURA_SEGNALE_CCP', 'TTOST'),
    'segnali_minuto' => array_filter(array_map('trim', explode(',', env('TOSTATURA_SEGNALI_MINUTO', 'TTOST,TDRY,TCOOL,TCYCL,TPRO1,TPRO2')))),

    // Una lettura è valida solo se il PLC l'ha aggiornata da non più di questi secondi (FIOLINES.FREADDATE).
    'lettura_valida_secondi' => (int) env('TOSTATURA_LETTURA_VALIDA_SECONDI', 120),

    // La lettura al minuto si ferma quando il piano dell'ultima registrazione è chiuso nel Google Sheet:
    // Finito = vero, ultimo movimento SCARICO e saldo (kg caricati - kg scaricati) entro questa tolleranza.
    'saldo_tolleranza_kg' => (float) env('OEE_SALDO_TOLLERANZA_KG', 50),

    // Righe in grigio mostrate nel report prima di X (riscaldamento) e dopo Y (svuotamento).
    'minuti_prima_x' => 10,
    'minuti_dopo_y' => 5,

    // Google Sheet "Madero Tracking Omni" (sola lettura). Credenziali: file JSON del service account, FUORI da public/.
    'google' => [
        'foglio_id' => env('GOOGLE_SHEETS_ID'),
        'credenziali' => env('GOOGLE_SHEETS_CREDENZIALI'),
        'scheda_movimenti' => env('GOOGLE_SHEETS_SCHEDA_MOVIMENTI', 'Selezione e cernita'),
        'scheda_piani' => env('GOOGLE_SHEETS_SCHEDA_PIANI', 'PianificazioneSelezione'),
        // Righe rilette a ogni importazione (correzioni fatte dagli operatori sulle righe recenti).
        'righe_rilette' => 3000,
        // Lettura automatica: ogni quanti minuti (5-59 = ogni N minuti; 60, 120, ... = ogni N ore; 0 = mai,
        // solo all'ingresso dell'operatore e con il pulsante Aggiorna).
        'minuti' => (int) env('GOOGLE_SHEETS_MINUTI', 0),
        // Letture su richiesta (ingresso operatore, pulsante Aggiorna): al massimo una ogni N secondi.
        'minimo_secondi' => (int) env('GOOGLE_SHEETS_MINIMO_SECONDI', 60),
        'righe_per_blocco' => 10000,
    ],

    // Macchinari del Google Sheet importati (solo forni) e quale corrisponde al forno del MES.
    'gs_macchinari' => array_filter(array_map('trim', explode(',', env('TOSTATURA_GS_MACCHINARI', 'FORNO GRANDE,FORNO GRANDE 2,FORNO PICCOLO')))),
    'gs_macchinario_forno' => env('TOSTATURA_GS_MACCHINARIO', 'FORNO GRANDE'),

    // Dove salvare i PDF approvati (disco "local" = storage/app/private).
    'cartella_pdf' => 'ccp/tostatura',
];
