<?php

namespace App\Providers\Filament;

use App\Filament\Widgets\CreaPreventivoWidget;
use App\Filament\Widgets\DashboardStatsWidget;
use App\Filament\Widgets\FailedGestionaleServiceReportsWidget;
use App\Filament\Widgets\IlMioGiroWidget;
use App\Filament\Widgets\LatestQuotesWidget;
use App\Filament\Widgets\LavoriNotturniFallitiWidget;
use App\Filament\Widgets\MagazzinoStatsWidget;
use App\Filament\Widgets\MezziSenzaScadenzeWidget;
use App\Filament\Widgets\PrioritaWidget;
use App\Filament\Widgets\RapportiniBloccatiWidget;
use App\Filament\Widgets\Sezioni\SezioneAndamento;
use App\Filament\Widgets\Sezioni\SezioneAzioniRapide;
use App\Filament\Widgets\Sezioni\SezioneDaFare;
use App\Filament\Widgets\Sezioni\SezioneMagazzino;
use App\Filament\Widgets\TimbraWidget;
use App\Filament\Widgets\UpcomingDeadlinesWidget;
use App\Filament\Widgets\UpcomingMaintenanceWidget;
use App\Http\Middleware\SetPermissionsTeamId;
use App\Models\Tenant;
use BezhanSalleh\FilamentShield\FilamentShieldPlugin;
use Filament\Http\Middleware\Authenticate;
use Filament\Http\Middleware\AuthenticateSession;
use Filament\Http\Middleware\DisableBladeIconComponents;
use Filament\Http\Middleware\DispatchServingFilamentEvent;
use Filament\Navigation\NavigationGroup;
use Filament\Pages;
use Filament\Panel;
use Filament\PanelProvider;
use Filament\Support\Colors\Color;
use Filament\Support\Enums\MaxWidth;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\VerifyCsrfToken;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Blade;
use Illuminate\Validation\Rules\Password;
use Illuminate\View\Middleware\ShareErrorsFromSession;
use Jeffgreco13\FilamentBreezy\BreezyCore;

class AdminPanelProvider extends PanelProvider
{
    public function panel(Panel $panel): Panel
    {
        return $panel
            ->default()
            ->id('admin')
            ->path('admin')
            ->login()
            ->passwordReset()
            ->brandName('Alex Partner Hub')
            ->brandLogo(asset('img/logo.svg'))
            ->darkModeBrandLogo(asset('img/logo-white.svg'))
            ->brandLogoHeight('2.5rem')
            ->favicon(asset('img/favicon-cup.svg'))
            ->renderHook(
                'panels::sidebar.footer',
                // NOTA: x-show legato allo store Alpine della sidebar, come fa il logo
                // nell'header di Filament (vendor/filament/filament/resources/views/
                // components/sidebar/index.blade.php). Senza questo, il div ha una
                // larghezza fissa (160px + padding) che non dipende dallo stato
                // collassato: Filament collassa la sidebar SOLO nascondendo le label/
                // icone dei link (nessuna classe di larghezza esplicita viene applicata
                // sull'<aside> da chiuso), quindi la larghezza finale è quella del
                // contenuto più largo. Un footer sempre visibile a 160px costringe la
                // sidebar a restare larga anche "collassata".
                // Due SVG invece di un unico PNG: il testo "Approved Partner"
                // nell'artwork originale Franke non ha un colore esplicito
                // (nero di default), quindi in dark mode spariva sullo sfondo
                // navy scuro della sidebar. franke_partner_logo_white.svg e'
                // una copia con quel testo forzato a bianco (emblema rosso
                // invariato); qui si sceglie l'una o l'altra con le stesse
                // classi dark:hidden / hidden dark:flex che Filament usa per
                // il proprio logo (vendor/filament/filament/resources/views/
                // components/logo.blade.php).
                fn () => '<div x-show="$store.sidebar.isOpen" x-cloak x-transition:enter="lg:transition lg:delay-100" x-transition:enter-start="opacity-0" x-transition:enter-end="opacity-100" style="text-align:center;padding:0.75rem 1rem;border-top:1px solid rgba(128,128,128,0.15);"><img src="'.asset('img/franke_partner_logo.svg').'" alt="Franke Approved Partner" class="dark:hidden" style="max-width:160px;height:auto;margin:0 auto;opacity:0.8;"><img src="'.asset('img/franke_partner_logo_white.svg').'" alt="Franke Approved Partner" class="hidden dark:flex" style="max-width:160px;height:auto;margin:0 auto;opacity:0.8;"></div>'
            )
            ->renderHook(
                'panels::body.end',
                // Bug: qui veniva incluso solo l'entry JS. L'entry CSS
                // (resources/css/app.css) non arrivava mai al browser, quindi
                // tutte le classi Tailwind scritte a mano nelle viste custom
                // (es. clienti-vicini.blade.php) non avevano alcuna regola
                // corrispondente: solo il CSS interno di Filament veniva
                // caricato.
                fn (): string => Blade::render("@vite(['resources/css/app.css', 'resources/js/app.js'])")
            )
            ->renderHook(
                'panels::topbar.end',
                // Tour guidato interattivo, accanto alla campana notifiche
                // (che Filament posiziona qui di default): vedi App\Livewire\
                // TourGuide e App\Support\HelpGuide\TourRegistry.
                fn (): string => Blade::render("@livewire('tour-guide')")
            )
            // Palette brand Alex: blu preso dall'accento nella cornice del logo
            // Alex come primario (niente rosso: quello resta solo sul badge
            // "Franke Approved Partner", per non dare l'idea che il pannello
            // sia di Franke). Blu navy piu' scuro per la scala neutra (sidebar,
            // bordi, sfondi) cosi la dark mode gia' attiva risulta "brandizzata"
            // invece del grigio/zinc di default. "danger" resta il rosso di
            // default di Filament.
            ->colors([
                'primary' => Color::hex('#316EB4'),
                'gray' => Color::hex('#2D324B'),
            ])
            ->darkMode(true)
            // Serve a notificare il dipendente quando la sua richiesta ferie/
            // permesso viene approvata o rifiutata (prima nessuno la riceveva:
            // Notification::make()->send() senza destinatario mostra il flash
            // solo a chi clicca il bottone, cioe' l'approvatore stesso).
            ->databaseNotifications()
            ->databaseNotificationsPolling('30s')
            ->globalSearch(false)
            ->sidebarCollapsibleOnDesktop()
            ->maxContentWidth(MaxWidth::Full)
            // Tenancy nativa Filament: schema condiviso, un tenant = un partner
            // (o il tenant master Alex). Niente self-registration: i tenant li
            // crea solo lo staff Alex (docs/architecture.md §3, §5.1).
            ->tenant(Tenant::class, slugAttribute: 'slug')
            // discoverResources() PRIMA del plugin Shield: FilamentShieldPlugin::
            // register() decide se registrare la sua RoleResource interrogando
            // $panel->getResources() nello stesso istante (Panel::plugin() chiama
            // $plugin->register($this) in modo sincrono) - se gira prima della
            // discovery, non trova ancora la RoleResource pubblicata sotto
            // app/Filament/Resources e la registra doppia (era visibile come due
            // voci "Ruoli" in sidebar, una nel gruppo fittizio "Filament Shield").
            ->discoverResources(in: app_path('Filament/Resources'), for: 'App\\Filament\\Resources')
            ->plugin(FilamentShieldPlugin::make())
            // Profilo self-service (nome/email, cambio password con conferma
            // della password attuale) + 2FA TOTP opzionale per utente.
            ->plugin(
                BreezyCore::make()
                    ->myProfile(
                        shouldRegisterUserMenu: true,
                        shouldRegisterNavigation: false,
                        hasAvatars: false,
                    )
                    ->passwordUpdateRules(
                        rules: [Password::default()->min(8)],
                        requiresCurrentPassword: true,
                    )
                    // Disponibile per chi la vuole, non imposta a tutti.
                    //
                    // Era stata messa a false perche' il giro di filament-breezy
                    // era rotto: con force:true nessuno riusciva ad attivarla e
                    // quindi nessuno riusciva piu' a entrare. Quel guasto non
                    // c'e' piu' (verificato il 23/09/2026 dopo l'aggiornamento
                    // del pacchetto: attivazione, segreto, codice giusto e
                    // codice sbagliato, vedi DueFattoriTest, che sta li' apposta
                    // per accorgersi se un composer update lo rimette).
                    //
                    // Resta a false perche' ora e' una decisione di chi manda
                    // avanti l'azienda, non piu' un guasto: con force:true al
                    // primo accesso OGNI utente deve installare un'app TOTP e
                    // registrarla prima di poter fare qualunque cosa — tecnici
                    // sul tablet in giro compresi. Da accendere quando si e'
                    // pronti ad accompagnarli, meglio se non tutti lo stesso
                    // giorno.
                    ->enableTwoFactorAuthentication(force: false)
            )
            ->discoverPages(in: app_path('Filament/Pages'), for: 'App\\Filament\\Pages')
            ->pages([
                Pages\Dashboard::class,
            ])
            // Niente discoverWidgets() qui: i widget della Dashboard sono
            // TUTTI gia' elencati esplicitamente sotto. discoverWidgets()
            // scansiona l'intera cartella Filament/Widgets comprese le
            // sottocartelle - agganciava anche i 4 widget in Widgets/Gestionale/
            // (pensati solo per la pagina "Sync Eureka", vedi
            // GestionaleSyncReview::getHeaderWidgets()) alla Dashboard
            // generale, senza $sort: finivano in cima, sopra i KPI veri.
            // Ordine reale in pagina: lo decide il $sort di ogni widget, non
            // questo elenco. I quattro Sezione* sono soli titoli (vedi
            // SezioneWidget) e aprono ciascuno il proprio blocco:
            //   -3 Azioni rapide       -> Crea preventivo (-2), Timbra (-1)
            //    0 Da fare adesso      -> Priorita' (1), Prossime scadenze +
            //                             Invii Eureka falliti (2, affiancati),
            //                             Piani in scadenza (3)
            //    4 Andamento commerciale -> numeri preventivi/clienti (5),
            //                             Ultimi preventivi (6)
            //    7 Magazzino           -> catalogo materiali (8)
            ->widgets([
                SezioneAzioniRapide::class,
                CreaPreventivoWidget::class,
                TimbraWidget::class,

                SezioneDaFare::class,
                // Primo di tutti quando c'e': se gli import notturni non
                // girano, i numeri dei riquadri sotto sono vecchi e vale la
                // pena saperlo prima di guardarli. Si nasconde da solo
                // quando non c'e' niente di rotto.
                LavoriNotturniFallitiWidget::class,
                IlMioGiroWidget::class,
                PrioritaWidget::class,
                UpcomingDeadlinesWidget::class,
                // Il rovescio di UpcomingDeadlinesWidget: non le scadenze
                // in arrivo ma i mezzi per cui non ne esiste nessuna.
                MezziSenzaScadenzeWidget::class,
                FailedGestionaleServiceReportsWidget::class,
                // I rapportini che non si possono nemmeno provare a mandare:
                // sta accanto agli invii falliti perche' e' la stessa
                // domanda, un attimo prima.
                RapportiniBloccatiWidget::class,
                UpcomingMaintenanceWidget::class,

                SezioneAndamento::class,
                DashboardStatsWidget::class,
                LatestQuotesWidget::class,

                SezioneMagazzino::class,
                MagazzinoStatsWidget::class,
            ])
            // Tutti collassati di default: con 5+ gruppi e fino a 6 voci
            // ciascuno la sidebar arrivava a scorrere parecchio prima ancora
            // di aprire una pagina. Filament ricorda comunque lo stato
            // aperto/chiuso per utente in sessione una volta espanso a mano.
            // L'ordine e' quello del lavoro: prima cio' che si usa ogni
            // giorno, in fondo la configurazione. "Impostazioni" e' l'ultima
            // voce apposta - ci si entra di rado, e prima stava sopra
            // "Amministrazione", che invece e' lavoro d'ufficio quotidiano
            // (scaduto clienti, scadenzario, automezzi).
            ->navigationGroups([
                // "Clienti" e "Vendite" erano un gruppo solo di dodici voci
                // (23/12/2026). Dodici non si leggono: si cerca. Diviso per
                // domanda — "chi e'" (anagrafica, richieste, agenda,
                // recensioni) contro "cosa gli abbiamo offerto" (preventivi,
                // offerte, noleggi, contratti) — nessuno dei due passa i sei.
                NavigationGroup::make('Clienti')->collapsed(),
                NavigationGroup::make('Vendite')->collapsed(),
                NavigationGroup::make('Interventi tecnici')->collapsed(),
                NavigationGroup::make('Magazzino')->collapsed(),
                NavigationGroup::make('Personale')->collapsed(),
                NavigationGroup::make('Amministrazione')->collapsed(),
                // Anagrafiche di prodotto: si toccano quando entra un
                // articolo nuovo, non ogni giorno (21/09/2026: prima stava
                // al secondo posto, fra Vendite e gli interventi).
                NavigationGroup::make('Catalogo')->collapsed(),
                NavigationGroup::make('Impostazioni')->collapsed(),
            ])
            ->middleware([
                EncryptCookies::class,
                AddQueuedCookiesToResponse::class,
                StartSession::class,
                AuthenticateSession::class,
                ShareErrorsFromSession::class,
                VerifyCsrfToken::class,
                SubstituteBindings::class,
                DisableBladeIconComponents::class,
                DispatchServingFilamentEvent::class,
            ])
            ->authMiddleware([
                Authenticate::class,
            ])
            ->tenantMiddleware([
                SetPermissionsTeamId::class,
            ], isPersistent: true);
    }
}
