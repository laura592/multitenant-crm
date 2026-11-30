<?php

namespace App\Providers;

use App\Filament\Widgets\Contabilita\AccontiSenzaSaldoWidget;
use App\Filament\Widgets\Contabilita\CashflowMensileWidget;
use App\Filament\Widgets\Contabilita\CashflowOverviewWidget;
use App\Filament\Widgets\Contabilita\FatturatoMensileWidget;
use App\Filament\Widgets\Contabilita\FatturatoOverviewWidget;
use App\Filament\Widgets\Contabilita\RibaWidget;
use App\Filament\Widgets\Contabilita\SaldiDivergentiWidget;
use App\Filament\Widgets\Contabilita\SaldiFornitoriDivergentiWidget;
use App\Filament\Widgets\Contabilita\ScadutoOverviewWidget;
use App\Filament\Widgets\Gestionale\EurekaUltimiAggiornamentiWidget;
use App\Filament\Widgets\Gestionale\GestionaleCollegamentiClientiWidget;
use App\Filament\Widgets\Gestionale\GestionaleCollegamentiMacchinariWidget;
use App\Filament\Widgets\Gestionale\GestionaleCollegamentiProdottiWidget;
use App\Filament\Widgets\Gestionale\GestionaleDaRivedereWidget;
use App\Filament\Widgets\Gestionale\GestionaleDoppioniRapportiniWidget;
use App\Filament\Widgets\Gestionale\GestionaleFusioniMacchineWidget;
use App\Filament\Widgets\Gestionale\GestionaleMacchineImportateWidget;
use App\Filament\Widgets\Gestionale\GestionaleSchedeDaCorreggereWidget;
use App\Filament\Widgets\Gestionale\GestionaleSpostamentiMacchineWidget;
use App\Models\User;
use App\Support\EurekaClient;
use App\Support\Gestionale\DiarioEsecuzioni;
use App\Support\Gestionale\EurekaSolaLettura;
use App\Support\Lavori\SorveglianzaLavoriNotturni;
use Filament\Forms\Components\DatePicker;
use Filament\Infolists\Infolist;
use Filament\Notifications\Notification;
use Filament\Pages\BasePage;
use Filament\Support\Facades\FilamentView;
use Filament\Tables\Table;
use Filament\View\PanelsRenderHook;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\ValidationException;
use Jeffgreco13\FilamentBreezy\Livewire\PersonalInfo;
use Jeffgreco13\FilamentBreezy\Livewire\TwoFactorAuthentication;
use Jeffgreco13\FilamentBreezy\Livewire\UpdatePassword;
use Livewire\Livewire;
use Livewire\Mechanisms\ComponentRegistry;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->singleton(EurekaClient::class, fn () => new EurekaClient(
            baseUrl: config('services.eureka.base_url', ''),
            username: config('services.eureka.username', ''),
            password: config('services.eureka.password', ''),
        ));
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Quando gira ogni lavoro con Eureka e com'e' finito: in cima alla
        // revisione del sync (22/09/2026).
        //
        // La sorveglianza dello scheduler e' un'altra cosa e sta accanto, non
        // dentro: il diario vive nel processo del comando (sa cosa ha trovato,
        // ma non viene mai avviato se il comando muore prima di partire),
        // questa vive nel processo di schedule:run (non sa cosa il comando
        // faceva, ma lo vede cadere comunque). Servono tutte e due — vedi
        // SorveglianzaLavoriNotturni.
        if ($this->app->runningInConsole()) {
            DiarioEsecuzioni::registra();
            SorveglianzaLavoriNotturni::registra();
        }

        // Fuori produzione la posta non deve raggiungere nessun cliente vero.
        //
        // Il .env locale punta all'SMTP di Alex e il database locale e' un
        // dump di produzione: una prova di "Invia preventivo" partiva davvero,
        // verso l'indirizzo vero del cliente vero. Qui ogni messaggio viene
        // dirottato su un indirizzo solo (config/mail.php), cosi' lo si legge
        // senza che esca. I test restano fuori: usano il mailer "array" e
        // controllano i destinatari veri.
        if (! $this->app->isProduction()
            && ! $this->app->runningUnitTests()
            && filled($dirottaA = config('mail.redirect_non_production'))
        ) {
            Mail::alwaysTo($dirottaA);
        }

        // Staff Alex (is_super_admin): bypassa i permessi Shield/spatie in ogni
        // tenant in cui opera. E' un flag distinto dai ruoli per-tenant di
        // §5.3 (docs/architecture.md) - i ruoli restano scoped per team/tenant,
        // questo e solo per lo staff master che deve avere accesso completo
        // ovunque, senza dover replicare un'assegnazione di ruolo per ogni tenant.
        Gate::before(fn (User $user) => $user->is_super_admin ? true : null);

        // Eureka in sola lettura: nessuna richiesta che non sia una lettura
        // esce verso il gestionale. Vedi EurekaSolaLettura.
        if (config('services.eureka.sola_lettura') && ($host = parse_url((string) config('services.eureka.base_url'), PHP_URL_HOST))) {
            Http::globalMiddleware(EurekaSolaLettura::middleware($host));
        }

        // Bug segnalato: i campi data nei form mostravano il formato nativo
        // del browser (es. 07/20/2026, mese/giorno USA) invece che italiano,
        // perche' un <input type=date> nativo lo decide il browser/OS, non
        // l'app. Disattivando il nativo su ogni DatePicker dell'app (una sola
        // volta, qui) si ottiene un formato coerente ovunque senza doverlo
        // ripetere Resource per Resource. L'icona calendario esplicita serve
        // perche' senza nativo il campo non e' piu' riconoscibile a colpo
        // d'occhio come selettore data (segnalato su Automezzi, ma il fix va
        // qui perche' vale per ogni DatePicker dell'app).
        DatePicker::configureUsing(function (DatePicker $component) {
            $component->native(false)->displayFormat('d/m/Y')->prefixIcon('heroicon-o-calendar');
        });

        // Stesso bug del DatePicker sopra, ma per le colonne/entry ->date()
        // di tabelle e infolist: senza un formato esplicito usano il default
        // Filament in inglese ("Jul 23, 2026") invece che italiano, in modo
        // incoerente con i DatePicker dei form (gia' 'd/m/Y'). Questi sono i
        // default usati SOLO quando ->date() e' chiamato senza un formato
        // esplicito, quindi non tocca le colonne che gia' passano un formato
        // proprio (es. ->dateTime('d/m/Y H:i')).
        Table::$defaultDateDisplayFormat = 'd/m/Y';
        Infolist::$defaultDateDisplayFormat = 'd/m/Y';

        // Via "Tutti" dal selettore delle righe per pagina (28/09/2026).
        //
        // Filament lo offre su ogni tabella ([5, 10, 25, 50, 'all']) e la
        // scelta se la ricorda nella sessione, per sempre. Su Parco macchine
        // qualcuno l'aveva premuto: da allora ogni caricamento disegnava
        // tutte le 807 macchine invece di dieci — 30 KB di HTML a riga fanno
        // 25 MB di pagina, 1,7 MB compressi contro i 25-100 KB di ogni altro
        // elenco. Il server la componeva in un secondo: a non farcela era il
        // browser, e nel log di nginx si vedevano i 499 di chi rinunciava.
        //
        // Non e' un difetto di quella pagina: capita a qualunque elenco che
        // cresca. Il 100 resta per chi deve scorrere molto in fretta.
        //
        // Le tabelle che impostano le proprie opzioni (->paginated([...]))
        // non vengono toccate: il loro table() gira dopo questo.
        //
        // Le sessioni che hanno gia' 'all' salvato si curano da sole:
        // getDefaultTableRecordsPerPageSelectOption() scarta un valore che
        // non e' piu' fra le opzioni e riparte dalla prima.
        Table::configureUsing(function (Table $table) {
            $table->paginationPageOptions([10, 25, 50, 100]);
        });

        // Segnalato: i toast di conferma erano poco evidenti (sfondo
        // bianco, solo l'icona colorata) - facile non accorgersene su
        // tablet/cellulare. Devono pero' comparire e sparire da soli (non
        // persistenti): solo qualche secondo in piu' del default Filament
        // (6s) per avere il tempo di notarli. Il colore pieno + icone
        // bianche per stato e' in resources/css/app.css
        // (".fi-no-notification.fi-status-*").
        Notification::configureUsing(function (Notification $notification) {
            $notification->duration(9000);
        });

        // Bug: cliccare "Abilita" sulla 2FA (o salvare nome/password) in
        // /my-profile falliva sempre con 419. filament-breezy registra questi
        // alias Livewire dentro BreezyCore::boot(Panel), che Filament esegue
        // solo per richieste instradate su una rotta con prefisso pannello
        // (via il middleware SetUpPanel). Il POST che Livewire usa per ogni
        // azione/interazione va pero' alla rotta globale /livewire/update,
        // che non ha quel middleware: l'alias non risultava mai registrato e
        // Livewire rispondeva "componente non trovato" con lo stesso status
        // HTTP (419) di un CSRF scaduto. Registrandoli qui (un ServiceProvider
        // di app, sempre eseguito) l'alias esiste per qualunque richiesta.
        Livewire::component('personal_info', PersonalInfo::class);
        Livewire::component('update_password', UpdatePassword::class);
        Livewire::component('two_factor_authentication', TwoFactorAuthentication::class);

        // Stesso bug del blocco sopra, causa diversa: Filament registra con
        // Livewire (quindi rende utilizzabili le sue azioni via
        // /livewire/update) solo i widget elencati in Panel::widgets() o
        // Resource::getWidgets() — MAI quelli restituiti solo da
        // Page::getHeaderWidgets(), come i 5 di GestionaleSyncReview (vedi
        // app/Filament/Widgets/Gestionale/). Il primo caricamento della
        // pagina funzionava comunque (Filament istanzia l'oggetto PHP
        // direttamente per il render iniziale, senza passare dal registro
        // Livewire), ma ogni azione successiva (paginazione, "Conferma",
        // "Scarta"...) falliva con un 419 "Page Expired" — in realta' un
        // Livewire\Exceptions\LivewireReleaseTokenMismatchException perche'
        // il componente non risultava trovato nel registro. Non li mettiamo
        // in AdminPanelProvider::widgets() perche' Filament\Pages\Dashboard
        // mostra di default TUTTI i widget li' elencati (motivo per cui
        // quella lista evita apposta discoverWidgets() sulla cartella
        // Gestionale/, vedi commento li'): li registriamo qui invece, solo
        // per Livewire, senza farli comparire in Dashboard.
        //
        // Stessa cosa per i widget di Contabilita', usati solo dentro
        // AnalisiContabili e ScadutoClienti. AccontiSenzaSaldoWidget e' una
        // TABELLA: ricerca, ordinamento e paginazione sono tutte azioni
        // Livewire, quindi la sola $isLazy = false non bastava — il primo
        // render passava, ma appena si scriveva qualcosa nel campo "Cerca"
        // la /livewire/update tornava 419 e app.js rimbalzava su
        // /sessione-scaduta. Riprodotto con Playwright il 2026-09-02.
        collect([
            EurekaUltimiAggiornamentiWidget::class,
            GestionaleDaRivedereWidget::class,
            GestionaleCollegamentiClientiWidget::class,
            GestionaleCollegamentiProdottiWidget::class,
            GestionaleCollegamentiMacchinariWidget::class,
            GestionaleMacchineImportateWidget::class,
            GestionaleDoppioniRapportiniWidget::class,
            GestionaleFusioniMacchineWidget::class,
            GestionaleSpostamentiMacchineWidget::class,
            GestionaleSchedeDaCorreggereWidget::class,
            AccontiSenzaSaldoWidget::class,
            ScadutoOverviewWidget::class,
            SaldiDivergentiWidget::class,
            SaldiFornitoriDivergentiWidget::class,
            FatturatoOverviewWidget::class,
            FatturatoMensileWidget::class,
            RibaWidget::class,
            CashflowOverviewWidget::class,
            CashflowMensileWidget::class,
        ])->filter(fn (string $widget) => class_exists($widget))
            ->each(fn (string $widget) => Livewire::component(
                app(ComponentRegistry::class)->getName($widget),
                $widget,
            ));

        // Le pagine Edit di Filament, dopo il salvataggio, restano sulla
        // stessa pagina invece di tornare alla lista (comportamento di
        // default, comodo per modifiche successive). Su mobile pero' i
        // breadcrumb che conterrebbero il link alla lista sono nascosti
        // (classe "hidden sm:block" nel component header di Filament),
        // quindi non resta alcuna via per tornare indietro. Un render hook
        // globale, filtrato sulla naming convention "\Pages\Edit" delle
        // pagine Edit dei Resource, aggiunge un pulsante "Torna alla
        // lista" (visibile su ogni breakpoint, non solo mobile) senza
        // dover intervenire pagina per pagina in ogni Resource.
        FilamentView::registerRenderHook(
            PanelsRenderHook::PAGE_HEADER_ACTIONS_BEFORE,
            function (array $scopes) {
                $pageClass = $scopes[0] ?? null;

                if (! is_string($pageClass) || ! str_contains($pageClass, '\\Pages\\Edit')) {
                    return '';
                }

                $resourceClass = $pageClass::getResource();

                return view('filament.components.mobile-back-to-list-button', [
                    'url' => $resourceClass::getUrl('index'),
                ]);
            },
        );

        // Quando il salvataggio si ferma per un campo non valido, Filament
        // segna il campo in rosso e basta: su un form lungo (il rapportino
        // arriva a otto sezioni) l'errore resta fuori schermo, magari dentro
        // una sezione chiusa, e chi ha premuto "Salva" vede solo il bottone
        // girare un istante e tornare come prima — "il salva non funziona".
        // Un avviso rosso dice cosa manca, e il browser porta al campo.
        BasePage::$reportValidationErrorUsing = function (ValidationException $exception): void {
            Notification::make()
                ->title('Non salvato: controlla i campi in rosso')
                ->body($exception->validator->errors()->first())
                ->danger()
                ->send();
        };
    }
}
