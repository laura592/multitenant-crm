<?php

namespace App\Filament\Resources\LetturaCasettaResource\Pages;

use App\Filament\Actions\InviaRendicontoCasetta;
use App\Filament\Resources\LetturaCasettaResource;
use App\Models\LetturaCasetta;
use App\Support\Casette\AvvisoFiltro;
use Filament\Actions;
use Filament\Resources\Pages\EditRecord;

class EditLetturaCasetta extends EditRecord
{
    protected static string $resource = LetturaCasettaResource::class;

    protected function getHeaderActions(): array
    {
        return [
            $this->azioneRendiconto(),
            InviaRendicontoCasetta::perPagina(fn () => $this->lettura()),
            Actions\DeleteAction::make(),
        ];
    }

    protected function getRedirectUrl(): string
    {
        return $this->getResource()::getUrl('index');
    }

    /**
     * La lettura di questa pagina. getRecord() e' tipizzato Model e
     * l'analisi statica non sa che qui e' sempre una LetturaCasetta.
     */
    protected function lettura(): LetturaCasetta
    {
        /** @var LetturaCasetta $record */
        $record = $this->getRecord();

        return $record;
    }

    protected function afterSave(): void
    {
        $lettura = $this->getRecord();

        if ($lettura instanceof LetturaCasetta) {
            AvvisoFiltro::perLettura($lettura);
        }
    }

    /**
     * Lo stesso PDF che parte in allegato, per guardarlo prima di spedirlo.
     * Si apre, non si scarica: controllarlo tre volte non deve lasciare tre
     * copie nei Download (vedi RendicontoCasettaController).
     */
    protected function azioneRendiconto(): Actions\Action
    {
        return Actions\Action::make('rendiconto')
            ->label('PDF della lettura')
            ->icon('heroicon-o-document-magnifying-glass')
            ->color('gray')
            ->url(fn () => route('letture-casette.rendiconto', $this->lettura()))
            ->openUrlInNewTab();
    }

}
