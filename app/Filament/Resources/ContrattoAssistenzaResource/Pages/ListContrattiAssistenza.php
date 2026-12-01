<?php

namespace App\Filament\Resources\ContrattoAssistenzaResource\Pages;

use App\Filament\Resources\ContrattoAssistenzaResource;
use Filament\Actions;
use Filament\Resources\Pages\ListRecords;

class ListContrattiAssistenza extends ListRecords
{
    protected static string $resource = ContrattoAssistenzaResource::class;

    protected static ?string $title = 'Contratti di assistenza';

    protected function getHeaderActions(): array
    {
        return [
            // Si crea a mano solo per i contratti vecchi, quelli firmati
            // prima che questa pagina esistesse. La strada normale e'
            // l'azione "Contratto firmato" sulla riga della macchina nel
            // preventivo, che porta qui dentro i dati gia' compilati.
            Actions\CreateAction::make()
                ->label('Registra un contratto già firmato'),
        ];
    }
}
