<?php

namespace App\Support\Assistenza;

use App\Models\ContrattoAssistenza as Registrato;
use App\Models\PriceList;
use App\Models\QuoteProduct;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use setasign\Fpdi\PdfParser\StreamReader;
use setasign\Fpdi\Tcpdf\Fpdi;

/**
 * Il contratto di assistenza di una macchina del preventivo, pronto da far
 * firmare.
 *
 * Il testo legale NON e' ribattuto qui: e' il PDF dell'ufficio, importato
 * pagina per pagina cosi' com'e'. Ribatterlo avrebbe voluto dire rischiare
 * una parola diversa in un contratto, e doverlo riallineare a ogni
 * revisione.
 *
 * Il PDF sta in Documenti e l'ufficio lo aggiorna da li'
 * (PriceList::contrattoInVigore()). Nel codice non ce n'e' una copia di
 * riserva (tolta il 21/09/2026): due modelli, uno dei quali invisibile
 * dal pannello, prima o poi avrebbero detto due cose diverse. Senza un
 * modello caricato il contratto non si genera, e il pulsante lo dice.
 *
 * Davanti al contratto va una pagina generata, "Dati del contratto": chi e'
 * il cliente, quale macchina, com'e' composto il valore di listino e quanto
 * fa il canone. Sono i dati che il testo dell'ufficio lascia fuori — gli
 * articoli 8 e 9 dicono la percentuale, non la cifra.
 */
final class ContrattoAssistenzaPdf
{
    public static function crea(QuoteProduct $rigaMacchina): string
    {
        $contratto = ContrattoAssistenza::dellaRiga($rigaMacchina);

        if ($contratto === null) {
            throw new \InvalidArgumentException('Su questa riga non c\'è un contratto di assistenza.');
        }

        return self::componi(
            $contratto,
            self::paginaDati($rigaMacchina, $contratto),
            $rigaMacchina->quote?->tenant_id,
        );
    }

    /**
     * Lo stesso contratto, ma partendo dal contratto registrato invece che
     * da una riga di preventivo.
     *
     * Serve per le proposte: le macchine vendute da un rivenditore non hanno
     * un preventivo nostro — la A400 di Menardi l'ha venduta EVO — e senza
     * questa strada il contratto non si poteva stampare affatto (Laura,
     * 04/12/2026). La configurazione delle voci di listino sta sul contratto
     * stesso, quindi il conto e' lo stesso e il PDF e' identico.
     */
    public static function creaDaContratto(Registrato $contratto, string $tipo): string
    {
        $dati = self::contrattoCalcolato($contratto, $tipo);

        return self::componi(
            $dati,
            Pdf::loadView('pdf.contratto-assistenza-dati', self::datiVistaDaContratto($contratto, $tipo, $dati))
                ->setPaper('a4')
                ->output(),
            $contratto->tenant_id,
        );
    }

    /**
     * Il contratto firmato online: lo stesso PDF che il cliente ha letto, con
     * in fondo la pagina delle due firme.
     *
     * Le firme non si stampano sopra i riquadri del testo dell'ufficio: quel
     * PDF lo aggiorna l'ufficio da Documenti, e una firma messa a coordinate
     * fisse finirebbe in mezzo a un articolo alla prima revisione. La pagina
     * in fondo dice anche l'impronta del contratto prima della firma, cosi'
     * che le pagine davanti non si possano cambiare senza che si veda.
     *
     * Le due firme arrivano come byte PNG.
     *
     * @param  array{nome: string, luogo: string, firma: string, firma_clausole: string, ip: ?string, user_agent: ?string, quando: \Carbon\CarbonInterface}  $firma
     */
    public static function firmato(Registrato $contratto, string $tipo, array $firma): string
    {
        $contratto->loadMissing(['customer', 'tenant']);
        $testo = self::creaDaContratto($contratto, $tipo);
        $png = fn (string $byte) => 'data:image/png;base64,'.base64_encode($byte);

        $pagina = Pdf::loadView('pdf.contratto-assistenza-firma', [
            'tenant' => $contratto->tenant,
            'cliente' => $contratto->customer,
            'nome' => ContrattoAssistenza::nome($tipo),
            'canone' => $contratto->canoneDi($tipo),
            'firmatario' => $firma['nome'],
            'luogo' => $firma['luogo'],
            'firma' => $png($firma['firma']),
            'firmaClausole' => $png($firma['firma_clausole']),
            'firmatoIl' => $firma['quando'],
            'ip' => $firma['ip'],
            'userAgent' => $firma['user_agent'],
            'impronta' => hash('sha256', $testo),
        ])->setPaper('a4')->output();

        $pdf = new Fpdi('P', 'mm', 'A4');
        $pdf->setPrintHeader(false);
        $pdf->setPrintFooter(false);
        $pdf->SetMargins(0, 0, 0);
        $pdf->SetAutoPageBreak(false);
        $pdf->SetTitle('Contratto '.ContrattoAssistenza::nome($tipo).' firmato');
        $pdf->SetCreator('Alex CRM');

        self::accoda($pdf, StreamReader::createByString($testo));
        self::accoda($pdf, StreamReader::createByString($pagina));

        return $pdf->Output('', 'S');
    }

    /** Come si chiama il file che scarica il cliente. */
    public static function nomeFile(Registrato $contratto, string $tipo): string
    {
        $cliente = Str::slug((string) ($contratto->customer?->company_name ?: 'cliente'));

        return 'contratto-'.Str::slug(ContrattoAssistenza::nome($tipo)).'-'.$cliente.'.pdf';
    }

    /**
     * Il conto del canone come lo stampa la pagina dei dati, nella stessa
     * forma che ContrattoAssistenza::dellaRiga() da' per i preventivi.
     *
     * @return array<string, mixed>
     */
    private static function contrattoCalcolato(Registrato $contratto, string $tipo): array
    {
        $voci = $contratto->voci();

        return [
            'tipo' => $tipo,
            'nome' => ContrattoAssistenza::nome($tipo),
            'percentuale' => ContrattoAssistenza::percentuale($tipo),
            'voci' => collect($voci),
            'base' => (float) $contratto->base_listino,
            'canone' => $contratto->canoneDi($tipo) ?? 0.0,
        ];
    }

    /**
     * @param  array<string, mixed>  $dati
     * @return array<string, mixed>
     */
    private static function datiVistaDaContratto(Registrato $contratto, string $tipo, array $dati): array
    {
        $contratto->loadMissing(['customer', 'tenant', 'quote', 'machineUnit.product']);
        $macchina = $contratto->machineUnit?->product;

        return [
            'contratto' => $dati,
            'preventivo' => $contratto->quote,
            'cliente' => $contratto->customer,
            'tenant' => $contratto->tenant,
            // Il modello a catalogo se la macchina e' censita; altrimenti
            // l'oggetto scritto sul contratto, che e' sempre compilato.
            'macchina' => $macchina ?? (object) ['name' => $contratto->descrizione, 'sku' => null],
            'matricola' => $contratto->machineUnit?->serial_number,
            'dalSecondoAnno' => ContrattoAssistenza::attivabileDalSecondoAnno($tipo),
            // Senza una macchina a catalogo non si sa se e' una W3, e il
            // trattamento acqua si chiede: meglio un avviso di troppo che un
            // Full attivato su una macchina che non lo regge (art. 3).
            'serveAcqua' => ContrattoAssistenza::serveTrattamentoAcqua($tipo, $macchina),
            'data' => now(),
        ];
    }

    /**
     * La pagina dei dati davanti, il testo dell'ufficio dietro.
     *
     * @param  array<string, mixed>  $contratto
     */
    private static function componi(array $contratto, string $paginaDati, ?string $tenantId): string
    {
        $pdf = new Fpdi('P', 'mm', 'A4');
        $pdf->setPrintHeader(false);
        $pdf->setPrintFooter(false);
        $pdf->SetMargins(0, 0, 0);
        $pdf->SetAutoPageBreak(false);
        $pdf->SetTitle('Contratto '.$contratto['nome']);
        $pdf->SetCreator('Alex CRM');

        self::accoda($pdf, StreamReader::createByString($paginaDati));
        $modello = self::modello($contratto['tipo'], $tenantId)
            ?? throw new ModelloContrattoMancante($contratto['nome']);

        self::accoda($pdf, $modello);

        return $pdf->Output('', 'S');
    }

    /** Il percorso del PDF in vigore in Documenti, o null se non ce n'e' uno. */
    public static function modello(string $tipo, ?string $tenantId = null): ?string
    {
        $caricato = PriceList::contrattoInVigore($tipo, $tenantId);

        if ($caricato === null) {
            return null;
        }

        if (! Storage::disk('public')->exists($caricato->file_path)) {
            Log::warning('Contratto di assistenza: il PDF in Documenti non si trova sul disco', [
                'documento' => $caricato->id,
                'file' => $caricato->file_path,
            ]);

            return null;
        }

        return Storage::disk('public')->path($caricato->file_path);
    }

    /**
     * Se un PDF si puo' mettere in coda alla pagina dei dati. Il parser di
     * FPDI non legge tutti i PDF (per esempio certi salvataggi con la
     * tabella dei riferimenti compressa): meglio scoprirlo al caricamento
     * che quando un commerciale scarica il contratto.
     */
    public static function modelloLeggibile(string $percorso): bool
    {
        try {
            return (new Fpdi)->setSourceFile($percorso) > 0;
        } catch (\Throwable) {
            return false;
        }
    }

    /** @param  array<string, mixed>  $contratto */
    public static function paginaDati(QuoteProduct $rigaMacchina, array $contratto): string
    {
        return Pdf::loadView('pdf.contratto-assistenza-dati', self::datiVista($rigaMacchina, $contratto))
            ->setPaper('a4')
            ->output();
    }

    /**
     * @param  array<string, mixed>  $contratto
     * @return array<string, mixed>
     */
    public static function datiVista(QuoteProduct $rigaMacchina, array $contratto): array
    {
        $preventivo = $rigaMacchina->quote()->with(['customer', 'tenant'])->first();

        return [
            'contratto' => $contratto,
            'preventivo' => $preventivo,
            'cliente' => $preventivo?->customer,
            'tenant' => $preventivo?->tenant,
            'macchina' => $rigaMacchina->product,
            'dalSecondoAnno' => ContrattoAssistenza::attivabileDalSecondoAnno($contratto['tipo']),
            'serveAcqua' => ContrattoAssistenza::serveTrattamentoAcqua($contratto['tipo'], $rigaMacchina->product),
            'data' => now(),
        ];
    }

    /** Tutte le pagine di un PDF, in coda a quello che si sta componendo. */
    private static function accoda(Fpdi $pdf, string|StreamReader $sorgente): void
    {
        $pagine = $pdf->setSourceFile($sorgente);

        for ($n = 1; $n <= $pagine; $n++) {
            $modello = $pdf->importPage($n);
            $dimensioni = $pdf->getTemplateSize($modello);

            $pdf->AddPage($dimensioni['orientation'], [$dimensioni['width'], $dimensioni['height']]);
            $pdf->useTemplate($modello);
        }
    }
}
