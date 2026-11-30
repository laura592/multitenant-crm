<?php

namespace App\Filament\Widgets\Sezioni;

use App\Filament\Widgets\FailedGestionaleServiceReportsWidget;
use App\Filament\Widgets\IlMioGiroWidget;
use App\Filament\Widgets\LavoriNotturniFallitiWidget;
use App\Filament\Widgets\MezziSenzaScadenzeWidget;
use App\Filament\Widgets\PrioritaWidget;
use App\Filament\Widgets\RapportiniBloccatiWidget;
use App\Filament\Widgets\UpcomingDeadlinesWidget;
use App\Filament\Widgets\UpcomingMaintenanceWidget;

/**
 * Tutto cio' che chiede un intervento: richieste aperte, scadenze, piani di
 * manutenzione, invii a Eureka da rifare. Sta in cima perche' e' l'unica
 * parte della dashboard su cui c'e' qualcosa da fare adesso.
 */
class SezioneDaFare extends SezioneWidget
{
    protected static ?int $sort = 0;

    public static function titolo(): string
    {
        return 'Da fare adesso';
    }

    public static function sottotitolo(): string
    {
        return 'Richieste, scadenze e lavorazioni che aspettano qualcuno';
    }

    public static function icona(): string
    {
        return 'heroicon-o-exclamation-triangle';
    }

    /**
     * Devono esserci TUTTI i widget che la sezione intesta, altrimenti il
     * titolo decide se restare guardando solo una parte di cio' che ha
     * sotto: "Mezzi senza documenti" e "Rapportini che non si possono
     * inviare" erano stati aggiunti alla dashboard ma non qui, e con gli
     * altri nascosti il titolo spariva lasciandoli orfani.
     */
    public static function contenuto(): array
    {
        return [
            LavoriNotturniFallitiWidget::class,
            IlMioGiroWidget::class,
            PrioritaWidget::class,
            UpcomingDeadlinesWidget::class,
            MezziSenzaScadenzeWidget::class,
            FailedGestionaleServiceReportsWidget::class,
            RapportiniBloccatiWidget::class,
            UpcomingMaintenanceWidget::class,
        ];
    }
}
