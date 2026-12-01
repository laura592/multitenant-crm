<?php

namespace App\Http\Controllers;

use App\Mail\ConfermaIscrizioneNewsletterMail;
use App\Models\Customer;
use App\Models\IscrizioneNewsletter;
use App\Models\Tenant;
use App\Support\LeadSpam;
use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\URL;

/**
 * Riceve le iscrizioni alla newsletter dal campo in fondo alle pagine di
 * alexcaffe.com (03/11/2026), e dal 01/12/2026 le fa confermare per mail.
 *
 * NON diventa una Richiesta informazioni, al contrario di un lead: chi
 * lascia l'email in fondo a una pagina non ha chiesto niente a nessuno, e
 * una richiesta che nessuno deve lavorare, in mezzo a quelle vere, e' solo
 * rumore. Qui si registra un consenso, che e' tutto quello che serve: da
 * li' il sync orario (brevo:sincronizza-consensi) lo porta su Brevo.
 *
 * LA CONFERMA PER MAIL (01/12/2026). Prima l'iscrizione diventava consenso
 * all'istante e finiva su Brevo entro un'ora. Dal 03/11 al 01/12 le
 * iscrizioni sono state in tutto UNA, ed era un bot: "Artem",
 * alekgiv81@mail.ru, entrato nella lista di marketing alle 12:40 del
 * 01/12. La firma HMAC del sito non c'entra e non poteva accorgersene —
 * era una submission vera di un form vero, solo compilata da un
 * programma. L'unica cosa che un bot non fa e' aprire la casella di posta
 * dell'indirizzo che ha scritto.
 *
 * Quindi: l'iscrizione resta in `iscrizioni_newsletter`, parte una mail con
 * un link firmato, e il consenso (con l'anagrafica) nasce solo al clic. E'
 * anche il modo corretto di raccoglierlo: un'iscrizione fatta con
 * l'indirizzo di un altro non e' il consenso di nessuno.
 *
 * Il consenso vive sull'anagrafica perche' e' la' che il CRM lo tiene per
 * tutti -- sito, telefono, modulo cartaceo -- ed e' la' che si revoca. Se
 * l'email e' di un cliente che c'e' gia', si aggiorna lui e non nasce un
 * doppione; se non c'e', nasce un'anagrafica minima con source `app` e
 * senza approvazione, che per costruzione non finisce mai in Eureka da sola
 * (Customer::approved_for_gestionale_at).
 */
class NewsletterIntakeController extends Controller
{
    /**
     * Quanto si aspetta prima di riscrivere allo stesso indirizzo.
     *
     * Senza questo freno il form diventa un'arma: chi ci mette dentro
     * l'indirizzo di un altro gli riempie la casella di mail nostre, una per
     * invio. Una richiesta ripetuta non rimanda niente e risponde lo stesso
     * "in attesa di conferma", che e' la verita'.
     */
    private const ORE_FRA_DUE_MAIL = 24;

    public function store(Request $request): JsonResponse
    {
        $dati = $request->validate([
            // Idempotenza: e' l'id della submission lato sito, come per i
            // lead. Il job puo' riprovare quanto vuole.
            'external_id' => ['required', 'string', 'max:255'],
            'origin_url' => ['nullable', 'string', 'max:2048'],
            'email' => ['required', 'email', 'max:255'],
            'nome' => ['nullable', 'string', 'max:255'],
            // `accepted` e non `boolean`: un'iscrizione senza consenso non
            // e' un'iscrizione, e deve essere rifiutata, non registrata a
            // zero.
            'consenso_privacy' => ['required', 'accepted'],
        ]);

        // Stesso filtro dei lead: un bot che riempie il campo nel footer
        // non diventa un'anagrafica. Resta nel log, e il sito riceve 202
        // cosi' non riprova all'infinito.
        if ($spam = LeadSpam::motivo($dati)) {
            Log::warning('Iscrizione newsletter ignorata come spam: '.$spam, ['payload' => $dati]);

            return response()->json(['ignorato' => true, 'motivo' => $spam], 202);
        }

        $tenant = Tenant::query()->firstOrFail();
        $email = mb_strtolower(trim($dati['email']));

        // Chi e' gia' in lista non riceve niente: il consenso ce l'ha, e una
        // mail di conferma a un iscritto vero sembra un errore nostro.
        $gia = Customer::withoutGlobalScopes()
            ->where('tenant_id', $tenant->id)
            ->whereNull('deleted_at')
            ->whereJsonContains('emails', $email)
            ->whereNotNull('consent_marketing_at')
            ->first();

        if ($gia) {
            return response()->json(['iscritto' => true, 'gia_iscritto' => true], 200);
        }

        $iscrizione = IscrizioneNewsletter::firstOrCreate(
            ['external_id' => $dati['external_id']],
            [
                'tenant_id' => $tenant->id,
                'email' => $email,
                'nome' => $dati['nome'] ?: null,
                'origine' => $dati['origin_url'] ?? null,
                'richiesta_il' => now(),
            ],
        );

        if ($iscrizione->confermata()) {
            return response()->json(['iscritto' => true, 'gia_iscritto' => true], 200);
        }

        if ($this->scrittoDiRecente($email)) {
            return response()->json(['in_attesa_di_conferma' => true, 'mail_gia_inviata' => true], 202);
        }

        Mail::to($email)->send(new ConfermaIscrizioneNewsletterMail($iscrizione, $this->urlDiConferma($iscrizione)));

        $iscrizione->forceFill(['mail_inviata_il' => now()])->save();

        return response()->json(['in_attesa_di_conferma' => true], 202);
    }

    /**
     * Il clic sul link della mail: qui, e solo qui, nasce il consenso.
     *
     * La rotta e' `signed`, quindi un indirizzo costruito a mano non arriva
     * nemmeno a questo metodo: la firma copre l'id e la scadenza.
     */
    public function conferma(Request $request, IscrizioneNewsletter $iscrizione): View
    {
        if ($iscrizione->confermata()) {
            return view('client.newsletter-conferma', [
                'esito' => 'gia_confermata',
                'iscrizione' => $iscrizione,
                'tenant' => $iscrizione->tenant,
            ]);
        }

        if ($iscrizione->scaduta()) {
            return view('client.newsletter-conferma', [
                'esito' => 'scaduta',
                'iscrizione' => $iscrizione,
                'tenant' => $iscrizione->tenant,
            ]);
        }

        $cliente = DB::transaction(function () use ($iscrizione) {
            $cliente = Customer::withoutGlobalScopes()
                ->where('tenant_id', $iscrizione->tenant_id)
                ->whereNull('deleted_at')
                ->whereJsonContains('emails', $iscrizione->email)
                ->first();

            $origine = 'newsletter sito (confermata) — '.($iscrizione->origine ?: 'alexcaffe.com');

            if ($cliente) {
                // La data del PRIMO consenso non si riscrive: e' quella che
                // conta se un domani qualcuno chiede quando e perche' e'
                // finito in lista. Una seconda iscrizione aggiorna solo
                // l'origine, e il resto dell'anagrafica non si tocca --
                // un'email nel footer non deve poter riscrivere un cliente
                // curato a mano o arrivato da Eureka.
                $cliente->fill([
                    'consent_privacy_at' => $cliente->consent_privacy_at ?: now(),
                    'consent_marketing_at' => $cliente->consent_marketing_at ?: now(),
                    'consent_source' => $origine,
                ])->save();
            } else {
                $cliente = Customer::create([
                    'tenant_id' => $iscrizione->tenant_id,
                    // Senza ragione sociale si usa l'email: e' l'unica cosa
                    // che questa persona ha dato, e un'anagrafica senza nome
                    // in elenco non si riconosce.
                    'company_name' => $iscrizione->nome ?: $iscrizione->email,
                    'first_name' => $iscrizione->nome ?: null,
                    'emails' => [$iscrizione->email],
                    'source' => Customer::SOURCE_APP,
                    'consent_privacy_at' => now(),
                    'consent_marketing_at' => now(),
                    'consent_source' => $origine,
                ]);
            }

            $iscrizione->forceFill([
                'confermata_il' => now(),
                'customer_id' => $cliente->id,
            ])->save();

            return $cliente;
        });

        return view('client.newsletter-conferma', [
            'esito' => 'confermata',
            'iscrizione' => $iscrizione,
            'tenant' => $iscrizione->tenant,
            'cliente' => $cliente,
        ]);
    }

    /** C'e' gia' una mail di conferma in viaggio verso questo indirizzo? */
    private function scrittoDiRecente(string $email): bool
    {
        return IscrizioneNewsletter::query()
            ->where('email', $email)
            ->whereNull('confermata_il')
            ->where('mail_inviata_il', '>=', now()->subHours(self::ORE_FRA_DUE_MAIL))
            ->exists();
    }

    private function urlDiConferma(IscrizioneNewsletter $iscrizione): string
    {
        return URL::temporarySignedRoute(
            'api.newsletter.conferma',
            $iscrizione->richiesta_il->copy()->addDays(IscrizioneNewsletter::GIORNI_DI_VALIDITA),
            ['iscrizione' => $iscrizione->getKey()],
        );
    }
}
