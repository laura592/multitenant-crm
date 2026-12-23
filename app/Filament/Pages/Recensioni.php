<?php

namespace App\Filament\Pages;

use App\Filament\Actions\ChiediRecensione;
use App\Mail\RichiestaRecensioneMail;
use App\Models\Customer;
use App\Models\RichiestaRecensioneEmail;
use App\Support\DisplayName;
use App\Support\NomeMacchina;
use BezhanSalleh\FilamentShield\Traits\HasPageShield;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Tables;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;

/**
 * A chi chiedere la recensione su Google.
 *
 * L'azione per mandarla c'era gia', ma stava nei tre puntini in fondo alla
 * riga dell'elenco clienti: Laura non la trovava, e in tre mesi non e'
 * partita nemmeno una richiesta (23/12/2026). Qui l'elenco e' solo quello:
 * chi ha una macchina installata, un indirizzo a cui scrivere e nessuna
 * richiesta gia' partita.
 *
 * Pagina e non filtro sull'elenco clienti perche' e' un lavoro a se': ci si
 * entra per fare una cosa sola, si manda a qualcuno e si chiude. Il filtro
 * "Recensione mai chiesta" sull'elenco clienti resta dov'e' per chi parte
 * dall'anagrafica.
 *
 * Il tetto di dieci al giorno non e' prudenza nostra: Google penalizza le
 * raffiche di recensioni arrivate tutte insieme, ed e' il contrario di
 * quello che serve. Poche per volta, in continuo.
 */
class Recensioni extends Page implements HasTable
{
    use HasPageShield;
    use InteractsWithTable;

    /** Quante richieste si possono mandare in un giorno. */
    public const TETTO_GIORNALIERO = 10;

    protected static ?string $navigationIcon = 'heroicon-o-star';

    protected static ?string $navigationGroup = 'Clienti';

    protected static ?int $navigationSort = 4;

    protected static ?string $navigationLabel = 'Recensioni';

    protected static ?string $title = 'Chiedi una recensione';

    protected static string $view = 'filament.pages.recensioni';

    protected static ?string $slug = 'recensioni';

    public function getSubheading(): ?string
    {
        $oggi = self::mandateOggi();
        $rimaste = max(0, self::TETTO_GIORNALIERO - $oggi);

        return $oggi === 0
            ? 'Clienti con una macchina installata a cui non abbiamo ancora chiesto niente. Se ne mandano poche per volta: oggi se ne possono mandare '.self::TETTO_GIORNALIERO.'.'
            : "Oggi ne sono partite {$oggi}: ne restano {$rimaste} prima di domani. Le raffiche Google le penalizza.";
    }

    public static function mandateOggi(): int
    {
        return RichiestaRecensioneEmail::query()
            ->where('status', 'sent')
            ->whereDate('created_at', today())
            ->count();
    }

    public function table(Table $table): Table
    {
        return $table
            ->query(fn (): Builder => Customer::query()
                // Una macchina installata: e' di quella che si chiede come
                // va. Senza, non c'e' niente di cui parlare.
                ->whereHas('installedMachineUnits')
                // Un indirizzo a cui scrivere. JSON_LENGTH e non "!= '[]'":
                // la colonna e' json e il confronto con la stringa non
                // scarta le liste vuote (1.406 clienti su 2.226 le hanno).
                // La PEC la scarta primaryEmail(), che e' codice PHP: qui si
                // taglia solo chi non ha proprio niente.
                ->whereRaw('JSON_LENGTH(emails) > 0')
                ->whereDoesntHave('richiesteRecensione', fn ($q) => $q->where('status', 'sent'))
                ->with(['installedMachineUnits.material']))
            ->defaultSort('company_name')
            ->emptyStateHeading('Nessuno a cui chiedere')
            ->emptyStateDescription('O le avete gia\' chieste tutte, o i clienti con una macchina installata non hanno un indirizzo email.')
            ->emptyStateIcon('heroicon-o-star')
            ->columns([
                Tables\Columns\TextColumn::make('company_name')
                    ->label('Cliente')
                    ->formatStateUsing(fn (?string $state, Customer $record) => DisplayName::titleCase($state ?: $record->full_name))
                    ->searchable(['company_name', 'first_name', 'last_name'])
                    ->sortable()
                    ->weight('medium')
                    ->wrap(),
                Tables\Columns\TextColumn::make('macchina')
                    ->label('Macchina')
                    ->state(fn (Customer $record) => self::macchina($record))
                    ->color('gray'),
                Tables\Columns\TextColumn::make('email')
                    ->label('Scriviamo a')
                    ->state(fn (Customer $record) => $record->primaryEmail())
                    ->placeholder('solo PEC')
                    ->color(fn (Customer $record) => $record->primaryEmail() ? null : 'danger')
                    ->copyable(),
                Tables\Columns\TextColumn::make('city')
                    ->label('Città')
                    ->formatStateUsing(fn (?string $state) => DisplayName::titleCase($state))
                    ->toggleable()
                    ->sortable(),
            ])
            // Nessun filtro: l'elenco e' gia' il filtro. Chi ha solo la
            // PEC resta e si vede in rosso, perche' e' un'anagrafica da
            // sistemare, non una riga da nascondere.
            ->actions([
                ChiediRecensione::perTabella(),
            ])
            ->bulkActions([
                Tables\Actions\BulkAction::make('chiedi_a_tutti')
                    ->label('Chiedi a quelli selezionati')
                    ->icon('heroicon-o-star')
                    ->color('warning')
                    ->deselectRecordsAfterCompletion()
                    ->modalHeading('Mandare la richiesta a tutti questi?')
                    ->modalDescription('Parte a ciascuno la mail standard, con il nome della sua macchina. Il testo non si puo\' cambiare qui: per cambiarlo, si manda uno per volta.')
                    ->modalSubmitActionLabel('Manda')
                    ->action(fn (Collection $records) => $this->mandaATutti($records)),
            ])
            ->paginated([25, 50, 100]);
    }

    /** @param  Collection<int, Customer>  $clienti */
    private function mandaATutti(Collection $clienti): void
    {
        $spazio = self::TETTO_GIORNALIERO - self::mandateOggi();

        if ($spazio <= 0) {
            Notification::make()
                ->title('Per oggi basta')
                ->body('Ne sono gia\' partite '.self::TETTO_GIORNALIERO.'. Si riprende domani: mandarne tante insieme fa piu\' male che bene.')
                ->warning()
                ->send();

            return;
        }

        $mandate = 0;
        $saltati = [];
        $falliti = [];

        foreach ($clienti as $cliente) {
            if ($mandate >= $spazio) {
                $saltati[] = $cliente->company_name;

                continue;
            }

            $indirizzo = $cliente->primaryEmail();

            if ($indirizzo === null) {
                $saltati[] = $cliente->company_name.' (solo PEC)';

                continue;
            }

            try {
                ChiediRecensione::manda($cliente, [$indirizzo], [], RichiestaRecensioneMail::testoStandard($cliente));
                $mandate++;
            } catch (\Throwable $e) {
                $falliti[] = $cliente->company_name;
            }
        }

        if ($mandate > 0) {
            Notification::make()
                ->title($mandate === 1 ? 'Una richiesta mandata' : "{$mandate} richieste mandate")
                ->success()
                ->send();
        }

        if ($saltati !== []) {
            Notification::make()
                ->title(count($saltati).' lasciati indietro')
                ->body(implode(', ', array_slice($saltati, 0, 5)).(count($saltati) > 5 ? '…' : ''))
                ->warning()
                ->send();
        }

        if ($falliti !== []) {
            Notification::make()
                ->title('Non sono partite: '.implode(', ', $falliti))
                ->danger()
                ->send();
        }
    }

    /** Il nome della macchina, o il conto se sono tante. */
    private static function macchina(Customer $cliente): string
    {
        $frase = NomeMacchina::perIlCliente($cliente);

        if ($frase === null) {
            $quante = $cliente->installedMachineUnits->count();

            return $quante === 1 ? '1 macchina' : $quante.' macchine';
        }

        return ucfirst((string) preg_replace('/^(la vostra|le vostre) /u', '', $frase));
    }
}
