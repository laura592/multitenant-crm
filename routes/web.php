<?php

use App\Http\Controllers\CalendarioIcsController;
use App\Http\Controllers\ContrattoAssistenzaController;
use App\Http\Controllers\ContrattoClientController;
use App\Http\Controllers\ContrattoNoleggioController;
use App\Http\Controllers\CustomerSchedaAnagraficaController;
use App\Http\Controllers\FatturaEurekaController;
use App\Http\Controllers\FirmaRapportinoController;
use App\Http\Controllers\PaganteStampaController;
use App\Http\Controllers\QuoteClientController;
use App\Http\Controllers\QuoteController;
use App\Http\Controllers\RapportiniFatturaController;
use App\Http\Controllers\RendicontoCasettaController;
use App\Http\Controllers\RiepilogoRapportiniController;
use App\Http\Controllers\ServiceReportController;
use App\Http\Controllers\StampaTemporaneaController;
use App\Http\Middleware\NoIndex;
use App\Http\Middleware\SetPermissionsTeamId;
use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    return redirect('/admin');
});

// L'unica superficie di autenticazione dell'app e' il pannello Filament
// (nessun form di login "generico" a livello Laravel): senza questa route
// il middleware 'auth' di default, non potendo risolvere route('login'),
// restituisce 500 invece di reindirizzare un ospite al login corretto.
// Il calendario del CRM da sottoscrivere in Outlook. Fuori dal login di
// proposito: Outlook lo scarica da solo, in background, e non c'e' nessuno
// che possa autenticarsi. La chiave e' il gettone nell'indirizzo, che va
// trattato come una password (vedi CalendarioIcsController).
//
// La rotta e il controller viaggiano insieme: da soli, qui si punterebbe a
// una classe che in produzione non esiste, e Laravel si ferma al
// caricamento del file delle rotte -- 500 su ogni pagina, non solo su
// questa (successo il 26/11/2026).
Route::get('calendario/{tenant}/{token}.ics', CalendarioIcsController::class)
    ->middleware(NoIndex::class)
    ->where('tenant', '[a-z0-9-]+')
    ->where('token', '[A-Za-z0-9]{32,64}')
    ->name('calendario.ics');

Route::get('/login', fn () => redirect()->route('filament.admin.auth.login'))->name('login');

// Pagina dedicata per la sessione scaduta: sia il 419 "pieno" (submit di un
// form non-Livewire con CSRF token ormai vecchio) sia le richieste AJAX di
// Livewire (intercettate in resources/js/app.js, che altrimenti mostrerebbero
// solo un confirm() del browser) puntano qui, cosi' l'utente vede sempre lo
// stesso messaggio invece di un errore grezzo.
Route::get('/sessione-scaduta', fn () => response()->view('errors.419', [], 419))->name('session.expired');

// La pagina che il cliente apre dal link nella mail del preventivo: niente
// login, il token nel link e' la chiave (vedi QuoteClientController). Il
// throttle sulle risposte e' un freno a chi provasse a martellare il form.
Route::prefix('preventivo/{token}')
    ->where(['token' => '[A-Za-z0-9]{32,64}'])
    ->middleware(NoIndex::class)
    ->group(function () {
        Route::get('/', [QuoteClientController::class, 'show'])->name('client.quote.show');
        Route::get('pdf/{quoteId}', [QuoteClientController::class, 'pdf'])->name('client.quote.pdf');
        // Tutte le proposte dell'offerta in un file solo. Sta PRIMA di
        // nessun'altra perche' 'tutti' non e' un uuid e non collide con
        // {quoteId}, ma tenerle vicine aiuta a non perderle di vista.
        Route::get('proposte', [QuoteClientController::class, 'pdfTutti'])->name('client.quote.pdf.tutti');
        Route::post('/', [QuoteClientController::class, 'store'])
            ->middleware('throttle:10,1')
            ->name('client.quote.respond');
    });

// Il contratto di assistenza da firmare online, come il preventivo: il
// token nel link e' la chiave (vedi ContrattoClientController).
Route::prefix('contratto/{token}')
    ->where(['token' => '[A-Za-z0-9]{32,64}'])
    ->middleware(NoIndex::class)
    ->group(function () {
        Route::get('/', [ContrattoClientController::class, 'show'])->name('client.contratto.show');
        Route::get('pdf/{tipo}', [ContrattoClientController::class, 'pdf'])
            ->where('tipo', '[a-z]+')
            ->name('client.contratto.pdf');
        Route::get('firmato', [ContrattoClientController::class, 'firmato'])->name('client.contratto.firmato');
        Route::post('/', [ContrattoClientController::class, 'store'])
            ->middleware('throttle:10,1')
            ->name('client.contratto.firma');
    });

// SetPermissionsTeamId: queste rotte stanno fuori dal pannello, dove
// Filament non ha risolto nessun tenant e i ruoli per-team di
// spatie/laravel-permission resterebbero invisibili a $user->can().
// Come middleware del gruppo vale per tutte, comprese quelle che verranno.
Route::middleware(['auth', SetPermissionsTeamId::class])->group(function () {
    Route::get('service-reports/{serviceReport}/pdf', [ServiceReportController::class, 'pdf'])->name('service-reports.pdf');
    // La firma del cliente sta sul disco privato: si apre da qui, non da
    // /storage (vedi App\Support\Rapportini\FirmaCliente).
    Route::get('service-reports/{serviceReport}/firma', FirmaRapportinoController::class)->name('service-reports.firma');
    Route::get('service-reports/{serviceReport}/fatture/{idFattura}', FatturaEurekaController::class)
        ->whereNumber('idFattura')
        ->name('service-reports.fattura-eureka');
    Route::get('service-reports/riepilogo', RiepilogoRapportiniController::class)->name('service-reports.riepilogo');
    // I rapportini di una fattura, uniti in un PDF solo (l'id Eureka della
    // fattura, non il suo numero: i numeri ricominciano ogni anno).
    Route::get('service-reports/fattura/{idFattura}/pdf', RapportiniFatturaController::class)
        ->whereNumber('idFattura')
        ->name('service-reports.fattura-pdf');
    Route::get('paganti/{pagante}/macchine', PaganteStampaController::class)->name('paganti.stampa');
    Route::get('quotes/{quote}/pdf', [QuoteController::class, 'pdf'])->name('quotes.pdf');
    Route::get('quote-responses/{quoteResponse}/{file}', [QuoteController::class, 'responseFile'])
        ->whereIn('file', ['firma', 'pdf'])
        ->name('quote-responses.file');
    Route::get('quotes/{quote}/contratti/{quoteProduct}', ContrattoAssistenzaController::class)->name('quotes.contratto');
    // La copia firmata online sta sul disco privato: si apre da qui.
    Route::get('contratti-assistenza/{contratto}/firmato', [ContrattoAssistenzaController::class, 'firmato'])
        ->name('contratti-assistenza.firmato');
    Route::get('contratti-assistenza/{contratto}/copia-firmata', [ContrattoAssistenzaController::class, 'copiaFirmata'])
        ->name('contratti-assistenza.copia-firmata');
    Route::get('noleggi/{noleggio}/contratto', ContrattoNoleggioController::class)->name('noleggi.contratto');
    Route::get('customers/{customer}/scheda-anagrafica', CustomerSchedaAnagraficaController::class)
        ->name('customers.scheda-anagrafica');
    Route::get('letture-casette/{letturaCasetta}/rendiconto', RendicontoCasettaController::class)
        ->name('letture-casette.rendiconto');

    // Stampe generate dentro un'azione del pannello, che dipendono dallo
    // stato della pagina (filtri, ricerca, mese scelto) e quindi non hanno un
    // URL proprio: l'azione le parcheggia e apre questa rotta in una scheda
    // nuova. Vedi App\Support\Pdf\StampaTemporanea.
    Route::get('stampe/{chiave}', StampaTemporaneaController::class)->name('stampe.temporanea');
});
