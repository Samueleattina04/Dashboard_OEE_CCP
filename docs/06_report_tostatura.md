# Report di tostatura per lotto – CCP2 (rif. IO-80)

Sezione **Tostatura CCP2** della dashboard. Produce il report per lotto con la stessa impaginazione del fac-simile
(`Facsimile_report_tostatura_forno.pdf`), per il forno **FORNOKING500 (Brovind King 500)**.

## 1. Da dove arriva ogni dato del report

| Campo del report | Fonte | Note |
|---|---|---|
| Forno (ID / matricola) | Configurazione (`.env`) | Matricola da inserire in `TOSTATURA_FORNO_MATRICOLA` |
| Lotto | Operatore, precompilato dal **Google Sheet** (`LOTTO_OMNI` dei CARICO del piano) | Modificabile, ogni modifica è tracciata |
| Prodotto | Operatore, precompilato dal **Google Sheet** (`ProdottoOmogeneoInSelezione` del piano) | |
| Ricetta impostata | Operatore, da elenco **Ricette e limiti** gestito dalla Qualità | Né il MES né il Google Sheet contengono la ricetta |
| Limite critico | Ricetta (Qualità) | Copiato nella registrazione al momento della creazione |
| Inizio riscaldamento | Operatore, pulsante | Facoltativo |
| Ora X (ingresso primo prodotto) | Operatore, pulsante | Ora del server, non scritta a mano |
| Ora Y (uscita ultimo prodotto) | Operatore, pulsante | |
| Letture al minuto | **NetPro, `FIOLINES`** (`FORNOKING500.TTOST`), lette dalla dashboard ogni minuto | Vedi §2 |
| Durata, T° minima, n. letture sotto il limite | Calcolati | |
| Operatore / Responsabile / Decisione | Conferma e approvazione nell'app (firma elettronica con accesso personale) | |

Il **Google Sheet** serve a precompilare lotto e prodotto e come **controllo incrociato**: nella pagina della registrazione
si vedono i CARICO/SCARICO del forno e degli avvisi (lotto non presente nel foglio, primo carico dopo l'ora X, ultimo
scarico prima dell'ora Y). Dal foglio si importano solo le righe dei forni (`FORNO GRANDE`, `FORNO GRANDE 2`, `FORNO PICCOLO`),
escluse foto e testo OCR.

## 2. Letture al minuto

- Il MES storicizza il forno ogni **15 minuti** (FDI `TIMERHIST`): non basta per un CCP valutato "per tutto l'intervallo".
- La dashboard legge ogni minuto `FIOLINES` (valore attuale, aggiornato dal PLC ogni ~3 s) e salva i segnali del forno
  nella tabella `forno_letture` (comando `forno:campiona`, pianificato ogni minuto). È una sola query piccola (~60 righe).
- Una lettura vale solo se il PLC l'ha aggiornata da non più di 120 s (`FREADDATE`); altrimenti è salvata come **non valida**.
- Un minuto senza lettura valida tra X e Y rende il report **"letture incomplete"**: non è conforme né non conforme, e per
  rilasciare il lotto serve una motivazione scritta della Qualità.
- **Questo storico esiste solo nella dashboard**: il backup giornaliero di `dashboard_oee` è quindi obbligatorio.
- Resta valida la richiesta a Qualitas di portare lo storico FDI del forno a 1 minuto: a quel punto si potrà confrontare.
- **Arresto della lettura a piano chiuso.** Prima di ogni minuto `forno:campiona` guarda l'ultima registrazione del forno.
  Se ha un piano del Google Sheet e quel piano ha **tutte** queste condizioni, la lettura si ferma:
  `Finito` = vero, ultimo movimento = `SCARICO`, saldo (kg CARICO − kg SCARICO) entro `OEE_SALDO_TOLLERANZA_KG` (50 kg).
  Il minuto e il motivo vengono salvati sulla registrazione (banda rossa nella sua pagina, evento nello storico) e ogni minuto
  non registrato è scritto in `storage\logs\forno-AAAA-MM-GG.log`. La lettura riparte quando si crea una nuova registrazione
  con un piano aperto. Le registrazioni senza piano (precedenti a questa regola) non fermano la lettura.
  La chiusura del piano si vede solo dopo la lettura successiva del Google Sheet (ingresso operatore, pulsante Aggiorna
  o lettura automatica se `GOOGLE_SHEETS_MINUTI` > 0).

## 3. Flusso di lavoro

1. **Operatore** (ruolo *Operatore forno*, oppure Qualità): *Nuova tostatura* → **Utilizza** su un piano dei
   *Piani recenti nel Google Sheet* (solo piani **non finiti** del macchinario collegato al forno in *Configurazione →
   Macchinari MES e Google Sheet*) → lotto tra quelli caricati nel piano, prodotto dal piano (non modificabili a mano) →
   ricetta → *Crea e registra Inizio Riscaldamento*. Se il piano non ha ancora carichi, il lotto si sceglie dopo (prima della conferma).
2. Le fasi si registrano **in ordine** (anche il server rifiuta una fase fuori sequenza): 1. *Inizio Riscaldamento* →
   2. *Ingresso Primo Prodotto* (ora X) → 3. *Uscita Ultimo Prodotto* (ora Y) → 4. *Conferma Operatore Tostatura*.
   Un orario dimenticato o da correggere si inserisce a mano con **motivo obbligatorio**; l'ultima fase si può **annullare**
   con motivo (il valore annullato resta nello storico). Le registrazioni nate prima di questa regola proseguono dall'ultima
   fase registrata.
3. Se il forno si ferma (es. di notte) e poi riparte, si chiude la registrazione con Y e se ne apre una nuova per lo stesso lotto:
   ogni report copre un solo ciclo continuo X → Y.
4. **Conferma Operatore Tostatura** = firma dell'operatore. Da qui la registrazione non è più modificabile.
5. **Qualità (CQ-FG)**: controlla esito e letture, poi *Lotto RILASCIATO* o *Lotto BLOCCATO* (con n. NC). Può anche
   restituire la registrazione all'operatore con un motivo. L'approvatore deve essere **diverso** dall'operatore.
6. All'approvazione il PDF viene **generato una volta e archiviato** (`storage\app\private\ccp\tostatura`) con l'impronta
   SHA-256: quando lo si riscarica, la dashboard verifica che sia identico. Prima dell'approvazione il PDF è una *BOZZA*.

Regole di valutazione: valori confrontati **come registrati** (nessun arrotondamento); un valore **pari al limite è conforme**;
un valore come 139,96 °C viene stampato con due decimali per non sembrare "140,0".

## 3-bis. Postazione operatori (link senza username e password)

- Admin o SuperAdmin, da **Postazione operatori**, crea la postazione (es. "Tablet forno") e copia il link
  `https://dashboard-oee.ase.intranet.nutkao.it/postazione/<codice>`: è mostrato **una sola volta**, va aperto sul tablet
  e salvato nei preferiti. Nel database c'è solo l'impronta SHA-256 del codice.
- Sul tablet un cookie cifrato tiene aperta la postazione (1 anno): se la sessione scade si riapre da sola.
  **Nuovo link** o **Disattiva** chiudono subito l'accesso su tutti i tablet.
- Aperto il link, la prima schermata è **Chi sei?**: l'operatore tocca il proprio nome dall'elenco *Operatori del forno*.
  Il nome resta sul dispositivo (in alto, con **Cambia**) e viene scritto in **ogni evento** registrato (creazione, fasi,
  lotto, annullamenti, conferma) come `operatore_dichiarato`; nello storico del dettaglio compare come "Chi".
  Se la pagina viene chiusa (scheda o browser), la sessione scade o il nome viene disattivato, si torna a *Chi sei?*. Ogni scelta è nel log accessi (`operatore_postazione`).
- La postazione vede solo: le tostature **in corso** + *Nuova tostatura*. In *Nuova tostatura*: **Utilizza** sul piano,
  ricetta, un solo pulsante **Inizia** (crea la registrazione e registra Inizio Riscaldamento). Poi le fasi in ordine.
- Alla **Conferma Operatore Tostatura** il nome è già proposto (quello scelto in *Chi sei?*, modificabile dall'elenco
  *Operatori del forno*, gestito da Admin e SuperAdmin nella stessa pagina). Il nome è **dichiarato, non verificato**: nel dettaglio e nel PDF compare
  "nome scelto dall'elenco su postazione operatori". L'approvazione della Qualità resta con accesso personale.
- Ogni apertura della postazione è registrata nel log accessi (`login_postazione`); un link non valido come `postazione_negata`.

## 4. Ruoli

| | Operatore forno | Qualità | Direzione | Admin / SuperAdmin |
|---|---|---|---|---|
| Viste OEE | — | ✔ | ✔ | ✔ |
| Vedere tostature e PDF | ✔ | ✔ | ✔ | ✔ |
| Creare, segnare orari, confermare | ✔ | ✔ | — | ✔ |
| Approvare, riaprire, ricette e limiti | — | ✔ | — | ✔ |

Gli operatori si invitano dal menu *Utenti* con il ruolo **Operatore forno** (serve un indirizzo email personale).

## 5. Installazione sul server (dopo `git pull`)

1. Procedura standard di aggiornamento (`docs/03_installazione.md`): `composer install` (nuova libreria **dompdf**),
   `php artisan migrate --force`, cache, riavvio del pool.
2. Inserire nel `.env` le variabili `TOSTATURA_*` (vedi `.env.example`).
3. Verificare la lettura al minuto: `php artisan forno:campiona` (deve dire "6 letture salvate (6 valide …)").
4. **Utilità di pianificazione**: il task "Dashboard OEE - scheduler" è impostato con *se già in esecuzione non avviare
   una nuova istanza*. Per questo i comandi lunghi ora girano in background: verificare dopo un'ora che nella pagina
   Tostatura risultino **60/60** letture valide nell'ultima ora.
5. Google Sheet:
   - creare un **service account** in Google Cloud, abilitare *Google Sheets API*, scaricare la chiave JSON;
   - **condividere il foglio** con l'email del service account come *Visualizzatore*;
   - copiare il JSON in `C:\ASE\segreti\` (fuori da `webapp\public`), permessi solo per Administrators e SYSTEM;
   - impostare `GOOGLE_SHEETS_ID` (dall'URL del foglio) e `GOOGLE_SHEETS_CREDENZIALI` nel `.env`;
   - il server deve poter raggiungere `oauth2.googleapis.com` e `sheets.googleapis.com` (HTTPS 443);
   - prima importazione: `php artisan gsheet:importa --da-capo`.
   - Poi il foglio si legge **quando l'operatore entra** nella postazione (*Chi sei?* → Entra) e con il pulsante
     **⟳ Aggiorna** in *Nuova tostatura* (postazione e sezione Tostatura CCP2). Al massimo una lettura ogni
     `GOOGLE_SHEETS_MINIMO_SECONDI` (predefinito 60): una richiesta più ravvicinata usa i dati appena letti.
     Ogni lettura sono circa 4 richieste API. Se le API non rispondono compare un avviso e si usano i dati già letti.
   - Lettura automatica in più: `GOOGLE_SHEETS_MINUTI` (predefinito 0 = mai; es. 60 = ogni ora).
   - In alternativa, senza API: `php artisan gsheet:importa --file=C:\percorso\Madero_Tracking_Omni.xlsx`.
6. Verificare quale forno del foglio è il King 500: `php artisan tostatura:verifica-forno` e impostare `TOSTATURA_GS_MACCHINARIO`.
7. La Qualità inserisce le **ricette** con il limite critico (*Tostatura CCP2 → Ricette e limiti*).

## 6. Punti da decidere con la Qualità

- Elenco ricette e limiti critici (oggi nessuna ricetta è precaricata, di proposito).
- Il ciclo X → Y "continuo" (una registrazione per ciclo) va bene per l'IO-80?
- La firma elettronica con accesso personale sostituisce la firma a mano? In alternativa si stampa e si firma il PDF.
- Conservazione dei PDF e delle letture al minuto (quanti anni?).
