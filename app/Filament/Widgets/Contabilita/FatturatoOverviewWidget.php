<?php

namespace App\Filament\Widgets\Contabilita;

use App\Models\EurekaFatturatoMese;
use Filament\Facades\Filament;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;
use Illuminate\Support\Carbon;

/**
 * I numeri del fatturato in chiaro: anno in corso, stesso periodo dell'anno
 * scorso, e quanto esce verso i fornitori.
 *
 * Il confronto è a PARITÀ DI PERIODO, non anno intero contro anno intero:
 * a settembre, dire "2026: 400.000, 2025: 600.000" farebbe sembrare un
 * crollo quello che è solo un anno non ancora finito.
 */
class FatturatoOverviewWidget extends StatsOverviewWidget
{
    protected static ?string $pollingInterval = null;

    // Vedi ScadutoOverviewWidget: sincrono perche' vive dentro una Page.
    protected static bool $isLazy = false;

    protected function getStats(): array
    {
        $anno = (int) now()->format('Y');

        // Il confronto si ferma all'ultimo mese REGISTRATO in contabilita',
        // non al mese di calendario. Il 2026 al 2 settembre ha solo sette
        // mesi registrati: misurandoli contro nove mesi del 2025 il riquadro
        // annunciava un -14% che non esiste, e' solo agosto che manca da una
        // parte sola.
        $ultimoRegistrato = (int) EurekaFatturatoMese::query()
            ->where('tenant_id', Filament::getTenant()?->id)
            ->where('tipo', EurekaFatturatoMese::TIPO_CLIENTE)
            ->where('anno', $anno)
            ->max('mese');

        // E il mese IN CORSO non si confronta: e' mezzo mese contro un mese
        // intero. Al 23/12/2026 il riquadro misurava il 2026 fermo al giorno
        // 22 contro dodici mesi pieni del 2025, e il +2% era sottostimato.
        // Il guasto vero pero' arriva i primi giorni di gennaio: con due
        // giorni registrati avrebbe scritto "-90% sugli stessi mesi del
        // 2026" in rosso. A gennaio infatti non esiste nessun mese chiuso
        // dell'anno nuovo: li' il confronto non si fa e si dice perche'
        // (sotto, $periodo vale 0).
        $ultimoMese = min($ultimoRegistrato, (int) now()->subMonthNoOverflow()->format('n'));
        if ((int) now()->format('n') === 1) {
            $ultimoMese = 0;
        }

        $netto = fn (string $tipo, int $anno, ?int $finoAlMese = null) => (float) EurekaFatturatoMese::query()
            ->where('tenant_id', Filament::getTenant()?->id)
            ->where('tipo', $tipo)
            ->where('anno', $anno)
            ->when($finoAlMese !== null, fn ($q) => $q->where('mese', '<=', $finoAlMese))
            ->sum('netto');

        $euro = fn (float $v) => '€ '.number_format($v, 2, ',', '.');

        // Il riquadro grande mostra l'anno INTERO fin qui, mese in corso
        // compreso: la domanda "quanto ho fatturato quest'anno" vuole tutto.
        // La percentuale invece confronta solo i mesi chiusi da entrambe le
        // parti, altrimenti si paragona mezzo dicembre a un dicembre intero.
        $quest = $netto(EurekaFatturatoMese::TIPO_CLIENTE, $anno);
        $questFinoA = $ultimoMese > 0 ? $netto(EurekaFatturatoMese::TIPO_CLIENTE, $anno, $ultimoMese) : 0.0;
        $scorso = $netto(EurekaFatturatoMese::TIPO_CLIENTE, $anno - 1, $ultimoMese ?: null);
        $scorsoIntero = $netto(EurekaFatturatoMese::TIPO_CLIENTE, $anno - 1);
        $fornitori = $netto(EurekaFatturatoMese::TIPO_FORNITORE, $anno);

        $periodo = $ultimoMese > 0
            ? 'gen–'.$this->meseBreve($ultimoMese)
            : 'nessun mese chiuso';

        return [
            Stat::make("Fatturato {$anno}", $euro($quest))
                ->description($this->confronto($questFinoA, $scorso, $anno - 1, $periodo, $ultimoMese))
                ->color(match (true) {
                    $ultimoMese === 0, $scorso <= 0 => 'gray',
                    $questFinoA >= $scorso => 'success',
                    default => 'warning',
                }),

            // Il periodo e' scritto: "stesso periodo" senza dire quale non
            // si puo' controllare, e questi due numeri stanno accanto
            // proprio per essere confrontati.
            //
            // A gennaio non c'e' nessun periodo da confrontare, quindi
            // l'anno scorso si mostra intero: e' comunque il numero che
            // serve, appena chiuso.
            $ultimoMese > 0
                ? Stat::make($periodo.' '.($anno - 1), $euro($scorso))
                    ->description($scorsoIntero > 0 ? 'anno intero '.$euro($scorsoIntero) : '—')
                    ->color('gray')
                : Stat::make('Anno '.($anno - 1), $euro($scorsoIntero))
                    ->description('anno intero, appena chiuso')
                    ->color('gray'),

            Stat::make("Acquisti {$anno}", $euro($fornitori))
                ->description('fatture fornitori registrate')
                ->color('gray'),
        ];
    }

    /**
     * "+12% su gen–nov 2025" — il periodo è scritto, perché una percentuale
     * senza il periodo a cui si riferisce non si può controllare.
     *
     * Niente percentuale quando manca un termine di paragone: né a gennaio,
     * dove dell'anno nuovo non c'è ancora nessun mese chiuso, né se del
     * $annoPrima non ci sono dati.
     */
    private function confronto(float $adesso, float $prima, int $annoPrima, string $periodo, int $mesiChiusi): string
    {
        if ($mesiChiusi === 0) {
            return (int) now()->format('n') === 1
                ? 'a gennaio non c\'è ancora un mese chiuso da confrontare'
                : 'nessun mese chiuso ancora registrato in contabilità';
        }

        if ($prima <= 0) {
            return "nessun dato sul {$annoPrima} da confrontare";
        }

        $variazione = (int) round(($adesso - $prima) / $prima * 100);

        return sprintf('%s%d%% su %s %d', $variazione >= 0 ? '+' : '', $variazione, $periodo, $annoPrima);
    }

    private function meseBreve(int $mese): string
    {
        return mb_strtolower(mb_substr(Carbon::create(2026, $mese, 1)->translatedFormat('F'), 0, 3));
    }
}
