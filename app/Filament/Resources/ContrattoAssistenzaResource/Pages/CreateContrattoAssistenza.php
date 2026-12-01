<?php

namespace App\Filament\Resources\ContrattoAssistenzaResource\Pages;

use App\Filament\Resources\ContrattoAssistenzaResource;
use Filament\Resources\Pages\CreateRecord;

class CreateContrattoAssistenza extends CreateRecord
{
    protected static string $resource = ContrattoAssistenzaResource::class;

    protected static ?string $title = 'Registra un contratto firmato';

    protected function getRedirectUrl(): string
    {
        return $this->getResource()::getUrl('index');
    }
}
