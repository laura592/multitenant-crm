<?php

namespace App\Http\Controllers;

use App\Models\Tenant;
use App\Models\User;
use App\Support\Calendario\FeedIcs;
use Filament\Facades\Filament;
use Illuminate\Http\Response;

/**
 * Serve il calendario del CRM a chi ha il link, senza login.
 *
 * Non c'e' alternativa all'indirizzo segreto: Outlook scarica il feed da
 * solo, in background, e non c'e' nessuno davanti allo schermo che possa
 * autenticarsi. Il gettone e' quindi una password travestita da URL, e
 * questo controller si comporta di conseguenza: niente indizi su cosa
 * esiste e cosa no (404 uguale per gettone sbagliato, tenant inesistente o
 * utente che non ci puo' accedere) e nessuna scrittura.
 *
 * Il tenant sta nell'indirizzo e non si deduce dall'utente: un super admin
 * non ha un tenant_id, li puo' vedere tutti, e senza dirlo nel link il feed
 * dovrebbe indovinare di quale agenda si tratta.
 */
class CalendarioIcsController extends Controller
{
    public function __invoke(string $tenant, string $token): Response
    {
        // withoutGlobalScopes(): qui il tenant non e' ancora impostato nel
        // contesto Filament, e con lo scope attivo la query non troverebbe
        // nessuno — il feed risponderebbe 404 a un link valido.
        $utente = User::query()
            ->withoutGlobalScopes()
            ->whereNotNull('calendar_token')
            ->get(['id', 'tenant_id', 'is_super_admin', 'calendar_token'])
            // Confronto a tempo costante: con un where normale il tempo di
            // risposta racconterebbe quanti caratteri iniziali sono giusti.
            // Su 64 caratteri casuali e' teorico, ma costa una riga.
            ->first(fn (User $u) => hash_equals((string) $u->calendar_token, $token));

        abort_if($utente === null, 404);

        $azienda = Tenant::query()->withoutGlobalScopes()->where('slug', $tenant)->first();

        abort_if($azienda === null, 404);

        // Il gettone da solo non basta: se uno cambia azienda, il suo
        // vecchio link non deve diventare la chiave dell'agenda altrui.
        abort_unless($utente->canAccessTenant($azienda), 404);

        // Il feed legge da mezzo CRM e gira senza utente autenticato: i
        // global scope hanno bisogno di sapere qual e' il tenant, altrimenti
        // o non vedono niente o vedono tutto.
        Filament::setTenant($azienda, true);

        return response(FeedIcs::genera($azienda), 200, [
            'Content-Type' => 'text/calendar; charset=utf-8',
            // Nessuna cache intermedia: il link e' personale e non deve
            // restare appeso a un proxy.
            'Cache-Control' => 'private, no-store',
            'Content-Disposition' => 'inline; filename="alex-crm.ics"',
            'X-Robots-Tag' => 'noindex, nofollow',
        ]);
    }
}
