<?php

namespace App\Filament\Resources\ContrattoAssistenzaResource\Pages;

use App\Filament\Resources\ContrattoAssistenzaResource;
use Filament\Resources\Pages\CreateRecord;

class CreateContrattoAssistenza extends CreateRecord
{
    protected static string $resource = ContrattoAssistenzaResource::class;

    // Non si registra piu' solo quello che e' tornato firmato: da
    // qui nasce anche la proposta, con le due bozze da mandare
    // (Laura, 04/12/2026).
    protected static ?string $title = 'Nuovo contratto di assistenza';

    protected function getRedirectUrl(): string
    {
        return $this->getResource()::getUrl('index');
    }
}
