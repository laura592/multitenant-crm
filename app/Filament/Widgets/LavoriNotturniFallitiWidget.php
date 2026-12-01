<?php

namespace App\Filament\Widgets;

use App\Filament\Widgets\Concerns\SiNascondeSeVuoto;
use App\Support\Lavori\SorveglianzaLavoriNotturni;
use Filament\Widgets\Widget;
use Illuminate\Support\Facades\Auth;

/**
 * Sulla dashboard, non dentro Impostazioni: i lavori automatici che non
 * stanno funzionando (30/11/2026).
 *
 * La striscia "Ultimi aggiornamenti da Eureka" quei guasti li mostrava, ma
 * sta in fondo a Impostazioni > Sync Eureka, e solo mentre durano: la
 * finestra in cui i tredici fallimenti del 15 e 16 novembre erano rossi era
 * fra le 05:30 e le 03:00 della notte dopo, cioe' esattamente quando
 * nessuno apre quella pagina. Qui lo si vede entrando, senza cercarlo.
 *
 * Si nasconde da solo quando non c'e' niente di rotto, che e' quasi sempre:
 * un riquadro fisso che dice "va tutto bene" si smette di leggere, e dopo
 * un mese non lo si nota nemmeno quando diventa rosso.
 */
class LavoriNotturniFallitiWidget extends Widget
{
    use SiNascondeSeVuoto;

    protected static string $view = 'filament.widgets.lavori-notturni-falliti';

    // Primo della sezione "Da fare adesso": se gli import notturni non
    // girano, i numeri di tutti i riquadri sotto sono vecchi, e saperlo
    // prima di leggerli cambia cosa si fa con quelli.
    protected static ?int $sort = 1;

    protected int|string|array $columnSpan = 'full';

    protected static bool $isLazy = false;

    /**
     * Stesso cancello degli altri riquadri del sync: e' roba di chi governa
     * i lavori automatici, non del tecnico che compila i rapportini.
     */
    public static function canView(): bool
    {
        return Auth::user()->can('page_GestionaleSyncReview') && static::haDati();
    }

    protected static function contaDati(): int
    {
        return count(SorveglianzaLavoriNotturni::guasti());
    }

    /** @return array<string, mixed> */
    protected function getViewData(): array
    {
        $guasti = SorveglianzaLavoriNotturni::guasti();

        return [
            'guasti' => $guasti,
            'avvertenza' => SorveglianzaLavoriNotturni::avvertenza($guasti),
        ];
    }
}
