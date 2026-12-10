<?php

namespace App\Filament\Pages;

use App\Filament\Resources\CustomerResource;
use App\Models\Customer;
use App\Models\EurekaPartitaAperta;
use App\Models\SollecitoPagamento;
use App\Models\Tenant;
use App\Support\DisplayName;
use App\Support\Scaduto\PosizioneAperta;
use App\Support\Scaduto\SollecitiPagamento;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Pages\Page;
use Filament\Tables;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Le fatture scadute di un singolo cliente: la schermata che si tiene aperta
 * mentre si telefona.
 *
 * Pagina propria e non la scheda cliente del CRM: chi sollecita ha bisogno
 * dell'elenco delle fatture con importi e ritardi, non di anagrafica,
 * macchinari e preventivi. Il collegamento alla scheda resta in cima.
 *
 * Indirizzata per gestionale_code e non per id di partita: l'oggetto della
 * pagina è il cliente, mentre le sue partite cambiano a ogni import.
 */
class DettaglioScaduto extends Page implements HasTable
{
    use InteractsWithTable;

    protected static bool $shouldRegisterNavigation = false;

    protected static string $view = 'filament.pages.dettaglio-scaduto';

    protected static ?string $slug = 'scaduto/{codice}';

    /**
     * Codice anagrafica Eureka, valorizzato da mount() con il parametro
     * dell'URL. Ha un default perche' la pagina non e' sempre montata:
     * Shield, per costruire la matrice dei permessi della pagina Ruoli,
     * istanzia ogni Page e ne chiama getTitle() SENZA passare da mount()
     * (vedi FilamentShield::getLocalizedPageLabel()). Senza default la
     * proprieta' tipizzata resta non inizializzata e l'accesso solleva un
     * Error che manda in 500 l'INTERA pagina Ruoli, non solo questa.
     * Successo in produzione il 2026-09-02.
     */
    public int $codice = 0;

    /**
     * Cliente o fornitore: lo stesso codice esiste in tutte e due le
     * anagrafiche di Eureka e sono due posizioni diverse (24/09/2026, il
     * riquadro "Fornitori dove Eureka e le partite non tornano" manda qui).
     */
    public string $tipo = EurekaPartitaAperta::TIPO_CLIENTE;

    public ?Customer $cliente = null;

    /**
     * Quali fatture di questo cliente gli abbiamo davvero chiesto, e quando.
     *
     * Calcolata una volta per richiesta e tenuta qui: la tabella la
     * interroga una volta per riga, e questa pagina non pagina (a Santa
     * Croce sono 23 righe).
     *
     * @var array<string, string>|null
     */
    private ?array $sollecitate = null;

    /**
     * Il dettaglio di una posizione scaduta segue l'elenco: un permesso
     * solo, page_ScadutoClienti. Per questo la pagina resta esclusa dalla
     * matrice di Shield (config/filament-shield.php, exclude.pages) — due
     * caselle per la stessa cosa si scordano di restare in fase.
     */
    public static function canAccess(): bool
    {
        return ScadutoClienti::canAccess();
    }

    public function mount(int $codice): void
    {
        // Il permesso e' quello dell'elenco: senza, questa pagina non si
        // apre nemmeno arrivandoci con l'URL in mano.
        abort_unless(static::canAccess(), 403);

        $this->codice = $codice;
        $this->tipo = request()->query('tipo') === EurekaPartitaAperta::TIPO_FORNITORE
            ? EurekaPartitaAperta::TIPO_FORNITORE
            : EurekaPartitaAperta::TIPO_CLIENTE;

        // I fornitori non sono in anagrafica clienti: niente scheda da
        // aprire, e il nome lo dice la partita.
        $this->cliente = $this->tipo === EurekaPartitaAperta::TIPO_CLIENTE
            ? Customer::query()
                ->where('tenant_id', Filament::getTenant()?->id)
                ->where('gestionale_code', $codice)
                ->first()
            : null;
    }

    public function getTitle(): string
    {
        // Stesso filtro della tabella sotto, tenant e tipo compresi: senza,
        // il titolo poteva prendere la ragione sociale di un FORNITORE con
        // lo stesso codice, o di un altro tenant quando a guardare e' un
        // super admin (per cui lo scope globale non si applica).
        // Fuori da una richiesta reale non c'e' nessuna anagrafica da
        // nominare: si torna l'etichetta generica, che e' anche quella che
        // Shield mostra nell'elenco dei permessi.
        if ($this->codice === 0) {
            return 'Dettaglio scaduto';
        }

        $nome = $this->cliente?->company_name
            ?: EurekaPartitaAperta::query()
                ->where('tenant_id', Filament::getTenant()?->id)
                ->where('gestionale_code', $this->codice)
                ->where('tipo', $this->tipo)
                ->value('ragione_sociale');

        return DisplayName::titleCase($nome) ?: "Anagrafica {$this->codice}";
    }

    /**
     * La cifra da chiedere al telefono, e di che cosa e' fatta.
     *
     * Il numero in testa e' lo STESSO che l'elenco mostra nella colonna
     * "Scaduto", perche' lo calcola la stessa regola
     * (PosizioneAperta::scaduto). Prima era riscritto qui, e sbagliava in
     * due modi opposti: chiedendo data_scadenza NON NULL buttava via i
     * riporti di apertura — GLASWERKE SRL, che ha come unica partita il
     * riporto del 01/01/2023 da 8.671,87, leggeva "Scaduto 0,00" sopra una
     * tabella che diceva 8.671,87 — e non sottraendo l'avere gonfiava il
     * resto: TIZIANA SRL da chiamare per 11.456,28 quando doveva 1.923,20.
     *
     * Le voci ad avere si nominano SEPARATE perche' si chiudono in modi
     * diversi: una nota di credito si compensa con una fattura, un incasso
     * non imputato e' denaro gia' arrivato che va abbinato in Eureka.
     * Sommarle sotto "note di credito" — come faceva questa riga — manda
     * chi telefona a cercare documenti che non esistono.
     *
     * Il saldo si nomina solo quando NON coincide con lo scaduto, cioe'
     * solo quando ci sono fatture che devono ancora scadere: e' il totale
     * che la tabella somma in fondo, e senza citarlo la pagina avrebbe di
     * nuovo due numeri che non si riconducono l'uno all'altro.
     */
    public function getSubheading(): ?string
    {
        $posizione = PosizioneAperta::per($this->partite());

        $scaduto = $posizione->scaduto();
        $note = abs($posizione->noteDiCredito());
        $incassi = abs($posizione->incassiNonImputati());
        $futuro = $posizione->nonAncoraScaduto();

        $euro = fn (float $v) => '€ '.number_format($v, 2, ',', '.');

        // Un cliente che ha piu' avere che dare non e' "scaduto di meno
        // zero": non c'e' niente da chiedergli, e dirlo cosi' evita che
        // qualcuno telefoni leggendo il segno al rovescio.
        $parti = [match (true) {
            PosizioneAperta::trascurabile($scaduto) => 'Niente di scaduto',
            $scaduto < 0 => 'A credito '.$euro(abs($scaduto)),
            default => 'Scaduto '.$euro($scaduto),
        }];

        $detrazioni = array_filter([
            PosizioneAperta::trascurabile($note) ? null : $euro($note).' di note di credito, da compensare',
            PosizioneAperta::trascurabile($incassi) ? null : $euro($incassi).' di incassi non imputati, da abbinare in Eureka',
        ]);

        if ($detrazioni !== []) {
            $parti[] = 'già al netto di '.implode(' e ', $detrazioni);
        }

        if (! PosizioneAperta::trascurabile($futuro)) {
            $parti[] = $euro($futuro).' non ancora scaduti';
            $parti[] = 'saldo '.$euro($posizione->saldo());
        }

        return implode(' · ', $parti).' — codice Eureka '.$this->codice
            .($this->tipo === EurekaPartitaAperta::TIPO_FORNITORE ? ' (fornitore)' : '');
    }

    /**
     * I giorni di ritardo come li conta lo scaduto, cioe' sulla scadenza
     * EFFETTIVA.
     *
     * Non EurekaPartitaAperta::giorniDiRitardo(), che misura il ritardo
     * sulla sola data_scadenza dichiarata: per i riporti di apertura
     * tornava null e la colonna diceva "senza scadenza" in grigio. Su
     * GLASWERKE SRL quella era l'unica riga della tabella, quindi la
     * pagina annunciava in testa 8.671,87 di scaduto e subito sotto
     * sembrava dire che non e' scaduto niente.
     *
     * Il metodo del modello resta com'e' perche' lo usa anche la mail di
     * sollecito, dove accanto ai giorni si stampa la scadenza dichiarata:
     * la' un ritardo senza la sua data si contraddirebbe allo stesso modo.
     */
    private static function giorniDiRitardo(EurekaPartitaAperta $partita): ?int
    {
        $scadenza = PosizioneAperta::scadenzaEffettiva($partita);

        if ($scadenza === null || $scadenza->isFuture()) {
            return null;
        }

        return (int) $scadenza->diffInDays(now());
    }

    /** @return Collection<int, EurekaPartitaAperta> */
    private function partite(): Collection
    {
        return EurekaPartitaAperta::query()
            ->where('tenant_id', Filament::getTenant()?->id)
            ->where('gestionale_code', $this->codice)
            ->where('tipo', $this->tipo)
            ->get();
    }

    protected function getHeaderActions(): array
    {
        // E' la pagina che si tiene aperta mentre si telefona, quindi il
        // sollecito sta QUI in testata e non nascosto in fondo: si guarda
        // l'elenco delle fatture, e se non rispondono si manda la mail con
        // dentro le stesse fatture che si ha davanti.
        //
        // Solo per i clienti, mai per i fornitori: una pagina che chiede
        // soldi a un fornitore non e' un sollecito, e' un errore.
        $motivo = $this->tipo === EurekaPartitaAperta::TIPO_CLIENTE
            ? SollecitiPagamento::impossibile($this->codice)
            : ['breve' => 'Solo per i clienti', 'perche' => 'Questa è una posizione da fornitore: qui i soldi li dobbiamo noi.'];

        return array_values(array_filter([
            $this->codice > 0
                ? Action::make('sollecita')
                    ->label($motivo['breve'] ?? 'Sollecita')
                    ->icon($motivo === null ? 'heroicon-o-envelope' : 'heroicon-m-no-symbol')
                    ->color($motivo === null ? 'primary' : 'gray')
                    ->disabled($motivo !== null)
                    ->tooltip($motivo['perche'] ?? null)
                    ->modalHeading('Sollecito di pagamento · '.$this->getTitle())
                    ->modalDescription('Manda al cliente le sue fatture scadute, in allegato. Scrive a chi è intestata la fattura, non a chi paga per lui.')
                    ->modalSubmitActionLabel('Manda il sollecito')
                    ->modalWidth('2xl')
                    ->form(fn (): array => SollecitiPagamento::formSchema($this->codice))
                    ->action(fn (array $data) => SollecitiPagamento::invia($this->codice, $data))
                : null,
            Action::make('indietro')
                ->label('Torna allo scaduto')
                ->icon('heroicon-m-arrow-left')
                ->color('gray')
                ->url(ScadutoClienti::getUrl()),
            $this->cliente
                ? Action::make('scheda_cliente')
                    ->label('Scheda cliente')
                    ->icon('heroicon-m-user')
                    ->color('gray')
                    ->url(CustomerResource::getUrl('view', ['record' => $this->cliente]))
                : null,
        ]));
    }

    /** Gemella di ScadutoClienti::tenantId: ?Model non dice che ha un id. */
    private static function tenantId(): ?string
    {
        $tenant = Filament::getTenant();

        return $tenant instanceof Tenant ? $tenant->id : null;
    }

    /**
     * Anno e numero come li scrive la fotografia del sollecito: e' l'unica
     * chiave che regge, perche' l'id della partita cambia a ogni import e
     * nel sollecito non c'e' (vedi la migrazione 2026_11_27_203000).
     */
    private static function chiave(EurekaPartitaAperta $partita): string
    {
        return $partita->anno.'/'.$partita->numero_fattura;
    }

    /**
     * Per ogni fattura di questo cliente, il giorno dell'ULTIMO sollecito
     * riuscito che la nominava.
     *
     * @return array<string, string>
     */
    private function fattureSollecitate(): array
    {
        if ($this->sollecitate !== null) {
            return $this->sollecitate;
        }

        $mappa = [];

        // In ordine di data: l'ultimo che passa sovrascrive, e quello che
        // resta e' il sollecito piu' recente in cui la fattura compariva.
        foreach (SollecitoPagamento::query()
            ->where('tenant_id', self::tenantId())
            ->where('gestionale_code', $this->codice)
            ->where('status', SollecitoPagamento::STATO_INVIATO)
            ->orderBy('created_at')
            ->get() as $sollecito) {
            foreach ($sollecito->partite as $partita) {
                if (! ($partita['allegata'] ?? false)) {
                    continue;
                }

                $mappa[$partita['anno'].'/'.$partita['numero']] = $sollecito->created_at->format('d/m/Y');
            }
        }

        return $this->sollecitate = $mappa;
    }

    public function table(Table $table): Table
    {
        return $table
            ->query(fn (): Builder => EurekaPartitaAperta::query()
                ->where('tenant_id', Filament::getTenant()?->id)
                ->where('gestionale_code', $this->codice)
                ->where('tipo', $this->tipo)
                // Qui NON si filtra nulla: davanti al cliente serve il suo
                // partitario intero — note di credito comprese, altrimenti
                // gli si chiede una cifra che lui sa di aver compensato, e
                // scritture di apertura comprese, perche' concorrono al
                // saldo che lui vede sul suo estratto conto.
            )
            ->columns([
                Tables\Columns\TextColumn::make('numero_fattura')
                    ->label('Fattura')
                    ->placeholder('senza numero')
                    ->weight('medium'),

                Tables\Columns\TextColumn::make('data_fattura')
                    ->label('Emessa')
                    ->date('d/m/Y')
                    ->placeholder('—'),

                Tables\Columns\TextColumn::make('data_scadenza')
                    ->label('Scadenza')
                    ->date('d/m/Y')
                    ->sortable()
                    ->placeholder('—'),

                Tables\Columns\TextColumn::make('ritardo')
                    ->label('Ritardo')
                    // Il testo si compone QUI e non in formatStateUsing.
                    // Filament salta il formatter quando lo stato e' null e
                    // mostra il placeholder al suo posto: i due casi che
                    // proprio in questa colonna andavano spiegati — la nota
                    // di credito e la partita senza scadenza — sono
                    // esattamente quelli in cui il ritardo non c'e',
                    // quindi le loro celle restavano vuote e le due
                    // diciture non comparivano mai.
                    ->getStateUsing(function (EurekaPartitaAperta $record): string {
                        // Le due voci ad avere si nominano per quello che
                        // sono, come nel sottotitolo: la Strana Coppia ha
                        // una nota di credito da 55,39 e due incassi da
                        // 195,84 e 257,91, e chiamare "nota di credito"
                        // anche quei due manda a cercare in Eureka due
                        // documenti che non esistono.
                        if ((float) $record->saldo < 0) {
                            return filled($record->numero_fattura) ? 'nota di credito' : 'incasso non imputato';
                        }

                        $giorni = self::giorniDiRitardo($record);

                        return $giorni === null ? 'senza scadenza' : "{$giorni} giorni";
                    })
                    ->badge()
                    ->color(function (EurekaPartitaAperta $record): string {
                        if ((float) $record->saldo < 0) {
                            return 'success';
                        }

                        return match (true) {
                            // Una partita senza nessuna delle due date e'
                            // un dato che manca, non una buona notizia:
                            // grigio, non verde.
                            self::giorniDiRitardo($record) === null => 'gray',
                            self::giorniDiRitardo($record) > 180 => 'danger',
                            self::giorniDiRitardo($record) > 60 => 'warning',
                            default => 'info',
                        };
                    }),

                Tables\Columns\TextColumn::make('tipo_pagamento')
                    ->label('Come si paga')
                    ->badge()
                    ->color('gray')
                    ->placeholder('non indicato'),

                // "A questa gli abbiamo scritto?", fattura per fattura.
                // Nell'elenco la stessa domanda si fa per cliente, qui
                // serve per riga: al telefono il cliente nomina UNA
                // fattura, e dire "le ho mandato tutto" quando quella
                // fattura e' nata dopo l'ultimo sollecito e' il modo per
                // dargli ragione.
                //
                // Marca solo le fatture ALLEGATE davvero: la mail elenca
                // quelle e solo quelle (resources/views/mail/
                // sollecito-pagamento.blade.php), e una partita rimasta
                // fuori non gliel'abbiamo nominata — nella fotografia c'e'
                // lo stesso, col motivo, ma nominata non e'.
                Tables\Columns\TextColumn::make('sollecitata')
                    ->label('Chiesta')
                    ->placeholder('')
                    ->getStateUsing(fn (EurekaPartitaAperta $record): ?string => ($quando = $this->fattureSollecitate()[self::chiave($record)] ?? null)
                        ? 'il '.$quando
                        : null)
                    ->color('gray')
                    ->size('sm')
                    // I fornitori non si sollecitano: la stessa pagina
                    // serve le due anagrafiche (vedi $tipo).
                    ->visible($this->tipo === EurekaPartitaAperta::TIPO_CLIENTE),

                Tables\Columns\TextColumn::make('saldo')
                    ->label('Importo')
                    ->money('EUR')
                    ->alignEnd()
                    ->color(fn (EurekaPartitaAperta $record) => (float) $record->saldo < 0 ? 'success' : null)
                    ->summarize(Tables\Columns\Summarizers\Sum::make()->label('Totale')->money('EUR')),
            ])
            ->defaultSort('data_scadenza')
            ->paginated(false);
    }
}
