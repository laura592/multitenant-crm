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
            // Diceva "Registra un contratto gia' firmato": era vero finche'
            // il contratto nasceva solo al rientro della carta. Da qui ora
            // nasce soprattutto la proposta, con le due bozze da mandare
            // (Laura, 04/12/2026). Resta valida anche l'altra strada:
            // l'azione "Contratto firmato" sulla riga della macchina nel
            // preventivo, che porta qui dentro i dati gia' compilati.
            Actions\CreateAction::make()
                ->label('Nuovo contratto'),
        ];
    }
}
