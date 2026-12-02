<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command('deadlines:send-reminders')->weeklyOn(1, '08:00');

// Mezz'ora prima del digest scadenze, stesso giorno: i lavaggi della settimana
// vanno organizzati il lunedi' mattina, prima di distribuire i giri ai tecnici.
// Destinatari in Notifiche > "Lavaggi da programmare" (notify_lavaggio_emails):
// se la lista e' vuota il comando non manda niente, non ripiega sullo staff.
Schedule::command('lavaggi:send-reminders')->weeklyOn(1, '07:30');

Schedule::command('gestionale:sync')->dailyAt('03:00');

// gestionale:sync (sopra) aggiorna ogni notte MachineUnit.eureka_billing_customer_code
// (id_intestatario_fattura_f15, vendor email 2026-08-24) ma non lo applica mai da solo
// a billing_customer_id — senza questo cron il dato fresco restava catturato ma inerte,
// bisognava rilanciare il comando a mano ogni volta per "sistemare" la produzione.
// Applicato per davvero (no --dry-run), non solo segnalato: stessa regola gia' decisa
// dall'utente per ApplyEurekaBillingDestinazione il 2026-08-17 ("ha sempre ragione il
// gestionale", nessuna revisione manuale) - qui vale identica per la stessa classe di
// dato (pagante reale), solo da una fonte piu' diretta. 15 minuti dopo gestionale:sync
// per essere sicuri che il giro di sync sia gia' finito e il dato sia fresco.
Schedule::command('eureka:apply-machine-billing-payer', ['--tenant' => 'alex'])->dailyAt('03:15');

// Finora lanciato sempre a mano da terminale (vedi App\Console\Commands\
// ImportEurekaServiceReports): finestra corta (7 giorni, non l'intero
// storico) apposta, sia per restare leggero sull'API del fornitore (un
// import --with-detail su migliaia di righe ha gia' contribuito a un
// disservizio Eureka il 2026-08-06) sia perche' qui serve solo catturare
// i rapportini/materiali nuovi giorno per giorno, non un backfill. Orario
// sfalsato di un'ora da gestionale:sync per non sommare carico sulla
// stessa finestra. --with-detail e' necessario: senza, i ricambi
// (dettaglio[]) non vengono nemmeno letti, quindi i materiali mancanti
// come NR621216 non si creerebbero da soli (vedi thread 2026-08-20).
//
// --with-detail e' un flag booleano e va passato come VALORE dell'array, non
// come "'--with-detail' => true": con la chiave Laravel costruisce
// "--with-detail='1'" e Symfony rifiuta l'intera invocazione ("The
// \"--with-detail\" option does not accept a value"). L'import notturno e'
// morto cosi' ogni notte dal 2026-08-21 al 2026-08-28, senza che nessuno se
// ne accorgesse: fallisce prima ancora di partire, quindi non lascia
// nemmeno un import parziale. Vedi il test ScheduledCommandsTest, che
// ribinda ogni comando schedulato alla sua definizione.
//
// appendOutputTo: senza, dell'errore del 2026-08-30 alle 04:00 restava solo
// "failed with exit code [1]" nel log Laravel, con lo stack trace dello
// scheduler e zero traccia del motivo vero — il messaggio del comando
// ("Errore ricerca rapportini per periodo: HTTP 500") finiva nell'output del
// processo, che nessuno raccoglieva. Il file cresce di poche righe a notte
// (intestazione + una riga per rapportino creato/aggiornato).
//
// Trenta giorni e non sette (12/10/2026): una scheda creata su Eureka piu'
// di una settimana dopo la sua data restava fuori per sempre. E' il caso
// della scheda n. 713 del 02/09/2026, trovata confrontando i 1.873 documenti
// del 2025-2026 con i rapportini del CRM — l'unica, ma nessuno l'avrebbe mai
// vista. La finestra piu' larga costa qualche centinaio di chiamate in piu'
// a notte, meno del refresh prezzi materiali che gira alle 05:00.
Schedule::command('eureka:import-service-reports', [
    '--tenant' => 'alex',
    '--from' => now()->subDays(30)->toDateString(),
    '--with-detail',
])->dailyAt('04:00')->appendOutputTo(storage_path('logs/eureka-import.log'));

// 877 chiamate (una per materiale gia' a catalogo, pooled a concorrenza 15)
// ogni notte: l'utente ha scelto esplicitamente "ogni notte" pur avvisati
// del rischio di sovraccaricare l'API del fornitore (gia' successo un
// disservizio il 2026-08-06 con un carico ben piu' pesante) — orario
// sfalsato di un'ora dagli altri due sync Eureka per non sommarsi.
Schedule::command('eureka:refresh-material-prices', ['--tenant' => 'alex'])->dailyAt('05:00');

// Settimanale, non ogni notte: la prima scansione (2026-08-21, a mano) ha
// trovato 1368 materiali nuovi, ma i giri successivi trovano sempre meno
// (il catalogo locale cresce) — ~100 chiamate quasi ogni notte per
// diminishing returns non ha senso, un giro a settimana intercetta comunque
// gli articoli nuovi che Eureka aggiunge nel tempo senza esagerare col
// carico sulla loro API.
Schedule::command('eureka:sweep-materials-catalog', ['--tenant' => 'alex'])->weeklyOn(1, '06:00');

// QUEUE_CONNECTION=database in produzione: senza questo, i job accodati
// (invio a gestionale, geocodifica cliente) restano nella tabella `jobs`
// e non partono mai, perche' l'hosting condiviso non permette un worker
// persistente. Richiede comunque il cron `php artisan schedule:run` ogni
// minuto lato server (cPanel non lo attiva da solo).
//
// --queue=default,eureka-bulk (non solo 'default' implicito): un solo
// worker seriale, nessun secondo processo persistente disponibile su
// questo hosting. ImportEurekaServiceReportsJob/RefreshMaterialPricesFromEurekaJob
// (possono girare minuti) vivono sulla coda 'eureka-bulk' proprio per
// restare DIETRO in priorita' — Laravel svuota sempre 'default' per
// intero prima di toccare la coda successiva nell'elenco, quindi invio
// rapportino/push gestionale/geocodifica non aspettano mai un job bulk
// gia' in corso di lunga durata (thread 2026-08-21).
Schedule::command('queue:work --queue=default,eureka-bulk --stop-when-empty --max-time=50')->everyMinute()->withoutOverlapping();

// Gli import contabili girano di notte, non piu' a mano.
//
// Finora erano comandi da terminale, e le pagine (Scaduto clienti, Analisi
// contabili, Cash flow) mostravano quello che c'era dall'ultima volta che
// qualcuno se n'era ricordato — su uno scaduto, "ferma da 400 giorni"
// calcolato su una fotografia di due settimane fa e' una telefonata fatta
// coi numeri sbagliati.
//
// Orari sfalsati dagli altri sync Eureka (03:00 gestionale, 04:00
// rapportini, 05:00 prezzi): l'API del fornitore e' gia' andata in
// disservizio sotto carico il 2026-08-06, e questi tre comandi insieme
// fanno ~160 chiamate.
//
// Le partite per prime: sono la fotografia da cui dipende lo scaduto, cioe'
// l'unica di queste pagine su cui qualcuno agisce la mattina dopo.
// Le partite (e con loro i saldi per anagrafica) due volte al giorno, non
// una: la mattina si telefona con la fotografia della notte, ma gli incassi
// arrivati in giornata e le note di credito emesse in mattinata resterebbero
// invisibili fino al giorno dopo — cioe' si richiamerebbe chi ha gia' pagato.
// Il secondo giro e' dopo pranzo (indicazione dell'utente, 23/09/2026).
//
// withoutOverlapping: se il giro delle 14 trova Eureka lenta e sfora, quello
// dopo non parte sopra al precedente (l'API va in 500 sotto carico).
Schedule::command('eureka:import-partite-aperte', ['--tenant' => 'alex'])
    ->dailyAt('05:30')
    ->withoutOverlapping()
    ->appendOutputTo(storage_path('logs/eureka-import.log'));
Schedule::command('eureka:import-partite-aperte', ['--tenant' => 'alex'])
    ->dailyAt('14:00')
    ->withoutOverlapping()
    ->appendOutputTo(storage_path('logs/eureka-import.log'));
Schedule::command('eureka:import-fatture', ['--tenant' => 'alex'])->dailyAt('05:45');
Schedule::command('eureka:import-kpi-contabili', ['--tenant' => 'alex'])->dailyAt('06:15');

// Le righe che l'ufficio corregge SU Eureka dopo l'invio, riportate qui.
//
// Dal momento in cui un rapportino e' su Eureka il CRM lo blocca in
// modifica, quindi un codice articolo sbagliato o un ricambio dimenticato si
// sistemano di la'. L'import delle 04:00 non li riprende: salta apposta i
// rapportini nati nel CRM, perche' un suo giro aveva riportato tecnico, data
// e descrizioni di RT-2026-0002..0014 ai valori di ripiego di Eureka. Senza
// questa riga quelle correzioni non rientravano mai -- il 06/11/2026, su 34
// rapportini di novembre, 13 righe erano diverse.
//
// Mezz'ora dopo l'import, cosi' le schede nuove ci sono gia'. Trenta giorni
// di finestra come l'import, e SENZA --togli-avanzi: una riga che sta qui e
// su Eureka no puo' essere una che l'ufficio ha tolto, ma anche una scheda
// incompleta, e quella differenza la decide una persona. Il comando le
// elenca nel log.
Schedule::command('rapportini:allinea-schede', [
    '--tenant' => 'alex',
    '--dal' => now()->subDays(30)->toDateString(),
])->dailyAt('04:30')
    ->withoutOverlapping()
    ->appendOutputTo(storage_path('logs/eureka-import.log'));

// La fattura su cui e' finita la scheda di ogni rapportino non ancora
// fatturato: colonna "Fatturato" e filtro nell'elenco rapportini. Dopo
// l'import rapportini delle 04:00, cosi' le schede nuove ci sono gia', e
// lontano dagli import contabili per non accavallarsi sui 500 di Eureka. La
// prima volta sono ~3.700 schede (6 minuti), poi solo le non fatturate:
// ~170, venti secondi.
Schedule::command('eureka:allinea-fatture-rapportini', ['--tenant' => 'alex'])
    ->dailyAt('06:45')
    ->withoutOverlapping()
    ->appendOutputTo(storage_path('logs/eureka-import.log'));

// Gli importi davvero fatturati, letti dai documenti FB, e le righe
// riallineate alla fattura.
//
// E' il controllo definitivo: la fattura batte la scheda, perche' sulle
// schede i lavaggi valgono sempre zero e il prezzo vero lo scrive il
// documento. Fino al 06/11/2026 questo comando esisteva ma non lo lanciava
// nessuno, e il CRM restava con gli importi di listino anche a fattura
// emessa.
//
// Alle 07:00: dopo l'import fatture delle 05:45 e dopo l'aggancio
// scheda-fattura delle 06:45, che sono i due dati di cui ha bisogno.
//
// `--azzera-righe` non c'era, e il buco si vedeva solo sui documenti: dove
// la fattura vale zero il comando scriveva il totale a zero nell'intestazione
// e lasciava il listino sulla riga, cosi' il rapportino stampava
// "DISINSTALLAZIONE/RITIRO € 79,50 — Totale € 79,50 — In fattura € 0,00".
// "E allora scrivi 0 sull'articolo" (Laura, 02/12/2026) -- la stessa cosa
// che aveva chiesto il 04/11/2026, quando l'opzione e' stata scritta ma non
// l'ha mai passata nessuno: dodici rapportini erano rimasti cosi', tutti
// disinstallazioni, 954,00 € di listino che nessuno ha pagato.
Schedule::command('eureka:importi-fatturati', [
    '--tenant' => 'alex',
    // Nudi e non '--allinea-righe' => true: con un valore Symfony lo passa
    // come --allinea-righe='1' e un flag senza valore lo rifiuta. Stessa
    // forma di --with-detail nell'import delle 04:00.
    '--allinea-righe',
    '--azzera-righe',
])->dailyAt('07:00')
    ->withoutOverlapping()
    ->appendOutputTo(storage_path('logs/eureka-import.log'));

// Chi ha dato il consenso marketing nel CRM (oggi: il modulo del sito, vedi
// LeadIntakeController) entra su Brevo con data e origine del consenso, e chi
// lo revoca finisce in blacklist. Ogni ora, ma manda solo i contatti cambiati
// dall'ultimo giro (Customer.brevo_sync_hash): di solito una manciata. Senza
// BREVO_API_KEY nel .env non fa nulla. Gira solo dalla VPS, che e' tra gli IP
// autorizzati sull'account Brevo.
Schedule::command('brevo:sincronizza-consensi', ['--tenant' => 'alex'])
    ->hourlyAt(20)
    ->withoutOverlapping()
    ->appendOutputTo(storage_path('logs/brevo-sync.log'));

// I preventivi inviati e mai risposti smettono di contare come trattative
// aperte quando passa la loro validita'.
//
// Senza questo, un preventivo resta "inviato" per sempre: al 26/11/2026 ne
// risultavano 84 fermi, di cui 24 trattative da oltre novanta giorni per
// 310.000 EUR che nei conti sembravano pipeline e non lo erano. Un numero
// di venduto atteso che comprende offerte di febbraio non serve a decidere
// niente.
//
// NON manda mail: cambia solo lo stato. Avvisare il cliente che l'offerta
// e' decaduta e' una scelta commerciale, e le mail ai clienti qui le manda
// una persona.
//
// Alle 06:30 sta dopo gli import contabili (05:45 e 06:15) e prima che
// qualcuno apra il pannello: chi arriva la mattina trova l'elenco gia'
// pulito.
Schedule::command('preventivi:scadi')
    ->dailyAt('06:30')
    ->withoutOverlapping()
    ->appendOutputTo(storage_path('logs/preventivi-scaduti.log'));

// Il guardiano di tutti quelli sopra: a notte finita, c'e' un lavoro che non
// ha funzionato? Se si', lo scrive a una persona.
//
// Nasce dal 15 e 16 novembre 2026: tredici giri falliti di fila (Eureka
// rispondeva 502 a tutto), nessun avviso, e la pagina "Sync Eureka" tornata
// verde da sola alle 03:00 del 17 prima che qualcuno la aprisse. Il cron
// manda tutto su /dev/null, quindi dei fallimenti restava solo una riga
// ERROR nel log di giornata — e il 16 nemmeno quella, perche' il file era di
// www-data e il cron gira come deploy (vedi il permission => 0664 in
// config/logging.php).
//
// Alle 07:30: dopo l'ultimo lavoro notturno (eureka:importi-fatturati alle
// 07:00) e prima che l'ufficio apra il pannello, cosi' chi arriva ha gia'
// l'avviso in casella e il riquadro rosso in dashboard.
//
// Una volta al giorno e non a ogni fallimento, di proposito: i 500 a raffica
// di Eureka sono documentati e brevo:sincronizza-consensi fallisce ogni ora
// da giorni — un avviso per giro vorrebbe dire ventiquattro mail al giorno,
// cioe' nessuna letta. Le regole di silenzio stanno in
// ControllaLavoriNotturni.
Schedule::command('lavori:controlla')->dailyAt('07:30');
