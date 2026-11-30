<?php

namespace App\Console\Commands;

use App\Models\Quote;
use Illuminate\Console\Command;

/**
 * Rimette il canone sui preventivi a noleggio operativo che non ce l'hanno.
 *
 * Il form lasciava salvare un noleggio senza canone (i due campi erano solo
 * ->visible(), mai ->required()), e la pagina pubblica, trovando il canone
 * NULL, ripiegava sul totale: al cliente a cui avevamo proposto un noleggio
 * arrivava il prezzo d'acquisto. Su PRV-2026-0044 la mail e' partita davvero
 * — 18.163,06 € al posto di circa 300 al mese.
 *
 * Da oggi il form e l'invio lo impediscono (QuoteResource / QuoteGroupResource
 * + Quote::canoneNoleggioMancante). Resta il pregresso, e il canone vero non
 * e' perduto: il venditore lo aveva scritto nelle note del preventivo, che
 * finiscono sia nel PDF sia nella pagina al cliente —
 *
 *   "E' disponibile il pagamento rateale tramite Grenke, con un canone di
 *    301,03 € + IVA al mese per 60 mesi."
 *
 * Questo comando legge quella frase e propone di ricopiarla nei campi. Non
 * inventa niente: quello che non sa leggere lo elenca e lo lascia a mano.
 *
 * Non tocca lo stato ne' le date: un preventivo gia' inviato resta inviato,
 * e decidere se rimandarlo al cliente e' una scelta commerciale, non di un
 * comando.
 *
 *   php artisan preventivi:canone-mancante --dry-run
 */
class CanoneNoleggioMancante extends Command
{
    protected $signature = 'preventivi:canone-mancante
        {--dry-run : Mostra cosa cambierebbe senza scrivere}';

    protected $description = 'Ricostruisce canone e durata dei preventivi a noleggio operativo che li hanno vuoti, leggendoli dalle note';

    public function handle(): int
    {
        $dryRun = (bool) $this->option('dry-run');

        // withoutGlobalScopes: da console il tenant non c'e'. Il filtro sul
        // canone e' lo stesso di Quote::canoneNoleggioMancante, ma scritto in
        // SQL perche' qui si deve partire da una query, non da tutti i
        // preventivi caricati in memoria.
        $quotes = Quote::query()
            ->withoutGlobalScopes()
            ->where('payment_method', 'noleggio-operativo')
            ->where(fn ($q) => $q->whereNull('rental_monthly_fee')->orWhere('rental_monthly_fee', 0))
            ->orderBy('number')
            ->get();

        if ($quotes->isEmpty()) {
            $this->info('Nessun preventivo a noleggio operativo senza canone.');

            return self::SUCCESS;
        }

        $daScrivere = [];
        $righe = [];
        $amano = [];

        foreach ($quotes as $quote) {
            /** @var Quote $quote */
            $letto = $this->canoneDalleNote((string) $quote->notes);

            if (! $letto) {
                $amano[] = sprintf('%s (stato %s, totale %s €)', $quote->number, $quote->status, number_format((float) $quote->total, 2, ',', '.'));

                continue;
            }

            [$canone, $mesi] = $letto;

            $righe[] = [
                $quote->number,
                $quote->status,
                number_format((float) $quote->total, 2, ',', '.').' €',
                number_format($canone, 2, ',', '.').' €/mese',
                $mesi.' mesi',
            ];

            $daScrivere[] = [$quote, $canone, $mesi];
        }

        if ($righe !== []) {
            $this->table(['Preventivo', 'Stato', 'Totale che vede oggi il cliente', 'Canone dalle note', 'Durata'], $righe);
        }

        if ($amano !== []) {
            $this->warn('Senza canone nelle note, da compilare a mano dal pannello:');
            foreach ($amano as $riga) {
                $this->line('  · '.$riga);
            }
        }

        if ($daScrivere === []) {
            return self::SUCCESS;
        }

        if ($dryRun) {
            $this->comment('--dry-run: non ho scritto niente.');

            return self::SUCCESS;
        }

        // Una conferma anche fuori da --dry-run: sono preventivi gia' in mano
        // ai clienti, e la tabella qui sopra e' il diff da leggere prima di
        // dire di si'.
        if (! $this->confirm('Scrivo canone e durata sui '.count($daScrivere).' preventivi elencati?', false)) {
            $this->comment('Annullato: non ho scritto niente.');

            return self::SUCCESS;
        }

        foreach ($daScrivere as [$quote, $canone, $mesi]) {
            $quote->update(['rental_monthly_fee' => $canone, 'rental_months' => $mesi]);
            $this->line("  ✓ {$quote->number}");
        }

        $this->info('Fatto: '.count($daScrivere).' preventivi sistemati.');

        return self::SUCCESS;
    }

    /**
     * Il canone e la durata come li ha scritti il venditore nelle note.
     * Formato italiano: "un canone di 1.301,03 € + IVA al mese per 60 mesi".
     *
     * @return array{0: float, 1: int}|null
     */
    private function canoneDalleNote(string $note): ?array
    {
        $testo = html_entity_decode(strip_tags($note), ENT_QUOTES | ENT_HTML5, 'UTF-8');

        if (! preg_match('/canone\s+di\s+([\d.]+,\d{2}|\d+)\s*€.*?per\s+(\d+)\s*mes/iu', $testo, $m)) {
            return null;
        }

        $canone = (float) str_replace(',', '.', str_replace('.', '', $m[1]));
        $mesi = (int) $m[2];

        return ($canone > 0 && $mesi > 0) ? [$canone, $mesi] : null;
    }
}
