<?php

namespace App\Http\Controllers;

use App\Mail\ContrattoFirmatoMail;
use App\Models\ContrattoAssistenza;
use App\Support\Assistenza\ContrattoAssistenza as Tariffa;
use App\Support\Assistenza\ContrattoAssistenzaPdf;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/**
 * La pagina da cui il cliente firma il contratto di assistenza, aperta dal
 * link nella mail delle bozze.
 *
 * Come quella dei preventivi (QuoteClientController): pubblica, senza login,
 * il token di 48 caratteri e' la chiave. Le differenze vengono dal contratto:
 * si firma due volte — l'accettazione e il riquadro degli artt. 1341-1342,
 * senza il quale rinnovo automatico, mora e foro non sono opponibili — e
 * serve il luogo, che il contratto chiede accanto alla data.
 */
class ContrattoClientController extends Controller
{
    /** Stesso tetto delle firme dei preventivi. */
    private const MAX_FIRMA_BASE64 = 2 * 1024 * 1024;

    public function show(string $token): View
    {
        $contratto = $this->trova($token);

        // Chi e' collegato al pannello e apre il link per provarlo non e' il
        // cliente: non conta come visita.
        if (! auth()->check()) {
            $contratto->registraVisita();
        }

        return view('client.contratto', [
            'token' => $token,
            'contratto' => $contratto,
            'tenant' => $contratto->tenant,
            'cliente' => $contratto->customer,
            'tipi' => collect($contratto->tipiDaFirmare())
                ->map(fn (string $tipo) => [
                    'tipo' => $tipo,
                    'nome' => Tariffa::nome($tipo),
                    'percentuale' => Tariffa::percentuale($tipo),
                    'canone' => $contratto->canoneDi($tipo),
                ])
                ->all(),
            'appenaFirmato' => (bool) session('contratto_firmato'),
        ]);
    }

    /** Il contratto da leggere prima di firmare, cosi' com'e' nella mail. */
    public function pdf(string $token, string $tipo)
    {
        $contratto = $this->trova($token);

        abort_unless(in_array($tipo, $contratto->tipiDaFirmare(), true), 404);

        return response(ContrattoAssistenzaPdf::creaDaContratto($contratto, $tipo), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="'.ContrattoAssistenzaPdf::nomeFile($contratto, $tipo).'"',
        ]);
    }

    /** La copia firmata, per il cliente che la vuole riscaricare. */
    public function firmato(string $token)
    {
        $contratto = $this->trova($token);

        abort_unless($contratto->firmato_pdf_path && Storage::disk('local')->exists($contratto->firmato_pdf_path), 404);

        return Storage::disk('local')->response(
            $contratto->firmato_pdf_path,
            Str::replaceLast('.pdf', '-firmato.pdf', ContrattoAssistenzaPdf::nomeFile($contratto, (string) $contratto->tipo)),
        );
    }

    public function store(Request $request, string $token): RedirectResponse
    {
        $contratto = $this->trova($token);

        if (! $contratto->proposta()) {
            throw ValidationException::withMessages(['firma' => 'Questo contratto risulta già firmato. Per modifiche ci contatti.']);
        }

        $dati = $request->validate([
            'tipo' => ['required', Rule::in($contratto->tipiDaFirmare())],
            'firma_nome' => ['required', 'string', 'max:120'],
            'firma_luogo' => ['required', 'string', 'max:120'],
            'firma' => ['required', 'string'],
            'firma_clausole' => ['required', 'string'],
            'consenso' => ['accepted'],
        ], [
            'tipo.required' => 'Scelga quale contratto sottoscrive.',
            'firma_nome.required' => 'Scriva nome e cognome di chi firma.',
            'firma_luogo.required' => 'Scriva il luogo in cui firma.',
            'firma.required' => 'Manca la firma per l\'accettazione del contratto.',
            'firma_clausole.required' => 'Manca la firma per le clausole degli artt. 1341 e 1342.',
            'consenso.accepted' => 'Serve la conferma di aver letto il contratto.',
        ]);

        $firma = $this->leggiFirma($dati['firma']);
        $firmaClausole = $this->leggiFirma($dati['firma_clausole']);

        if ($firma === null || $firmaClausole === null) {
            throw ValidationException::withMessages(['firma' => 'Una delle firme non è stata letta correttamente: la ritracci e riprovi.']);
        }

        $quando = now();
        $ip = $request->ip();
        $userAgent = Str::limit((string) $request->userAgent(), 490, '');

        $pdf = ContrattoAssistenzaPdf::firmato($contratto, $dati['tipo'], [
            'nome' => trim($dati['firma_nome']),
            'luogo' => trim($dati['firma_luogo']),
            'firma' => $firma,
            'firma_clausole' => $firmaClausole,
            'ip' => $ip,
            'user_agent' => $userAgent,
            'quando' => $quando,
        ]);

        // Disco privato: e' un contratto firmato, non un'immagine da mostrare.
        $cartella = 'contratti-assistenza/firmati/'.$contratto->id;
        $percorsoFirma = $cartella.'/firma-'.Str::uuid().'.png';
        $percorsoClausole = $cartella.'/firma-clausole-'.Str::uuid().'.png';
        $percorsoPdf = $cartella.'/contratto-'.$dati['tipo'].'-'.$quando->format('Ymd-His').'-'.Str::random(6).'.pdf';

        Storage::disk('local')->put($percorsoFirma, $firma);
        Storage::disk('local')->put($percorsoClausole, $firmaClausole);
        Storage::disk('local')->put($percorsoPdf, $pdf);

        DB::transaction(function () use ($contratto, $dati, $quando, $ip, $userAgent, $percorsoFirma, $percorsoClausole, $percorsoPdf, $pdf) {
            // Ricontrollato dentro la transazione, con la riga bloccata: due
            // tocchi sul pulsante non devono produrre due firme.
            $fresco = ContrattoAssistenza::withoutGlobalScopes()->lockForUpdate()->findOrFail($contratto->id);

            if (! $fresco->proposta()) {
                throw ValidationException::withMessages(['firma' => 'Questo contratto risulta già firmato.']);
            }

            $fresco->fill([
                'tipo' => $dati['tipo'],
                // Il canone del tipo scelto: se il tipo era vuoto — tutte e
                // due le bozze — il canone lo era pure.
                'canone' => $fresco->canone ?? $fresco->canoneDi($dati['tipo']),
                'firmato_il' => $quando->toDateString(),
                'doppia_firma' => true,
                'firmato_online_at' => $quando,
                'firma_nome' => trim($dati['firma_nome']),
                'firma_luogo' => trim($dati['firma_luogo']),
                'firma_path' => $percorsoFirma,
                'firma_clausole_path' => $percorsoClausole,
                'firmato_pdf_path' => $percorsoPdf,
                'firmato_pdf_sha256' => hash('sha256', $pdf),
                'firma_ip' => $ip,
                'firma_user_agent' => $userAgent,
            ])->save();
        });

        $contratto->refresh();
        $this->avvisa($contratto, $pdf);

        return redirect()
            ->route('client.contratto.show', ['token' => $token])
            ->with('contratto_firmato', true);
    }

    /**
     * La copia firmata va al cliente e all'ufficio — agli stessi indirizzi
     * delle risposte ai preventivi (Impostazioni > Notifiche). Un invio
     * fallito non deve far sembrare al cliente di non aver firmato: la firma
     * e' gia' salvata.
     */
    protected function avvisa(ContrattoAssistenza $contratto, string $pdf): void
    {
        $tenant = $contratto->tenant;
        $ufficio = $tenant?->notificationRecipients('quote_response') ?? [];
        $cliente = $contratto->customer?->primaryEmail();

        if ($cliente) {
            try {
                Mail::to($cliente)->send(new ContrattoFirmatoMail($contratto, $pdf, perUfficio: false));
            } catch (\Throwable $e) {
                report($e);
            }
        }

        if ($ufficio !== []) {
            try {
                Mail::to($ufficio)->send(new ContrattoFirmatoMail($contratto, $pdf, perUfficio: true));
            } catch (\Throwable $e) {
                report($e);
            }
        }
    }

    /** I byte PNG di una firma, o null se non e' un PNG vero. */
    protected function leggiFirma(string $dataUrl): ?string
    {
        if (! str_starts_with($dataUrl, 'data:image/png;base64,')) {
            return null;
        }

        $dati = substr($dataUrl, strlen('data:image/png;base64,'));

        if (strlen($dati) > self::MAX_FIRMA_BASE64) {
            return null;
        }

        $byte = base64_decode($dati, strict: true);
        $info = $byte === false ? false : @getimagesizefromstring($byte);

        return $info !== false && $info[2] === IMAGETYPE_PNG ? $byte : null;
    }

    protected function trova(string $token): ContrattoAssistenza
    {
        abort_if(strlen($token) < 32, 404);

        return ContrattoAssistenza::withoutGlobalScopes()
            ->with(['customer' => fn ($q) => $q->withoutGlobalScopes(), 'tenant'])
            ->where('public_token', $token)
            ->whereNull('deleted_at')
            ->firstOrFail();
    }
}
