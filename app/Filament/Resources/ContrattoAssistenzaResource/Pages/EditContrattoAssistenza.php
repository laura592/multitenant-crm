<?php

namespace App\Filament\Resources\ContrattoAssistenzaResource\Pages;

use App\Filament\Resources\ContrattoAssistenzaResource;
use Filament\Actions;
use Filament\Resources\Pages\EditRecord;

class EditContrattoAssistenza extends EditRecord
{
    protected static string $resource = ContrattoAssistenzaResource::class;

    protected static ?string $title = 'Contratto di assistenza';

    protected function getHeaderActions(): array
    {
        return [
            Actions\DeleteAction::make(),
            Actions\RestoreAction::make(),
        ];
    }

    protected function getRedirectUrl(): string
    {
        return $this->getResource()::getUrl('index');
    }
}
