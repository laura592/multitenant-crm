<?php

namespace App\Filament\Pages;

use App\Models\Customer;
use App\Models\InformationRequest;
use App\Support\Biglietti\LettoreBiglietto;
use App\Support\DisplayName;
use BezhanSalleh\FilamentShield\Traits\HasPageShield;
use Filament\Facades\Filament;
use Filament\Forms;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Forms\Contracts\HasForms;
use Filament\Forms\Form;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\HtmlString;

/**
 * Un biglietto da visita fotografato diventa una richiesta informazioni.
 *
 * Nasce una RICHIESTA e non un cliente (Laura, 07/12/2026). Un biglietto
 * preso in fiera e' qualcuno da ricontattare, non ancora un cliente: in
 * archivio ci sono gia' 216 clienti su 324 senza partita IVA, lead dal sito
 * mai completati, che in gestionale non possono andare e che rendono cieco
 * il controllo dei doppioni per partita IVA. La richiesta diventa cliente
 * vero quando c'e' qualcosa da fargli, come gia' succede per il sito.
 *
 * Il riconoscimento (QR, poi OCR) sta in LettoreBiglietto e non esce dal
 * nostro server. Qui c'e' solo quello che il riconoscimento non sa fare:
 * decidere quale riga sia l'azienda e quale la persona, e accorgersi che
 * quel contatto c'e' gia'.
 */
class BigliettoDaVisita extends Page implements HasForms
{
    use HasPageShield, InteractsWithForms;

    protected static ?string $navigationIcon = 'heroicon-o-identification';

    protected static ?string $navigationGroup = 'Vendite';

    protected static ?int $navigationSort = 3;

    protected static ?string $navigationLabel = 'Biglietto da visita';

    protected static ?string $title = 'Nuovo contatto da biglietto';

    protected static ?string $slug = 'biglietto-da-visita';

    protected static string $view = 'filament.pages.biglietto-da-visita';

    /** @var array<string, mixed> */
    public array $dati = [];

    /** Le righe lette dal biglietto, da proporre come suggerimento. */
    public array $righe = [];

    /**
     * I recapiti che le letture della foto NON hanno visto allo stesso modo.
     *
     * Non si mettono fra quelli buoni, perche' finirebbero in rubrica
     * sbagliati, e non si buttano, perche' sul biglietto ci sono davvero:
     * si propongono, e chi guarda la foto decide.
     */
    public array $telefoniIncerti = [];

    public array $emailsIncerte = [];

    public bool $letto = false;

    public function mount(): void
    {
        $this->getForm('form')?->fill();
    }

    public function form(Form $form): Form
    {
        return $form
            ->statePath('dati')
            ->schema([
                Forms\Components\Section::make('Il biglietto')
                    ->description('Scatta la foto: si legge prima il QR, se c\'è, altrimenti il testo.')
                    ->extraAttributes(['class' => 'rounded-2xl border border-slate-200 bg-white shadow-sm dark:border-slate-800 dark:bg-slate-950'])
                    ->schema([
                        Forms\Components\FileUpload::make('foto')
                            ->label('Foto del biglietto')
                            ->image()
                            ->imagePreviewHeight('180')
                            ->disk('public')
                            ->directory('biglietti')
                            ->acceptedFileTypes(['image/jpeg', 'image/png', 'image/heic', 'image/webp'])
                            ->maxSize(12288)
                            // `capture` fa aprire la fotocamera invece della
                            // galleria: sul telefono e' la differenza fra uno
                            // scatto e tre tocchi.
                            ->extraInputAttributes(['capture' => 'environment'])
                            ->live()
                            ->afterStateUpdated(fn () => $this->leggi())
                            ->columnSpanFull(),

                        // La scorciatoia che legge meglio di qualunque cosa
                        // possiamo far girare noi: il riconoscimento di
                        // iPhone e Mac. Sul biglietto della Pasticceria
                        // Milady -- oro lucido su crema -- prende tutte e tre
                        // le email e il cellulare giusto, dove il nostro OCR
                        // ne sbagliava una cifra (Laura, 07/12/2026: "male
                        // comunque"). Non possiamo chiamarlo dal server, ma
                        // il testo che produce si incolla.
                        Forms\Components\Textarea::make('testo_incollato')
                            ->label('Oppure incolla qui il testo del biglietto')
                            ->helperText('Dal telefono: apri la foto in Foto, tieni premuto sul testo, "Seleziona tutto", "Copia" e incolla qui. Il telefono legge molto meglio di noi, soprattutto i biglietti lucidi o colorati.')
                            ->rows(3)
                            ->live(onBlur: true)
                            ->afterStateUpdated(fn (?string $state) => $this->leggiDalTesto($state))
                            ->columnSpanFull(),
                    ]),

                Forms\Components\Section::make('Chi è')
                    ->description('I suggerimenti sotto ai campi sono le righe lette dal biglietto: toccane una invece di scrivere.')
                    ->columns(2)
                    ->visible(fn (): bool => $this->letto)
                    ->extraAttributes(['class' => 'rounded-2xl border border-slate-200 bg-white shadow-sm dark:border-slate-800 dark:bg-slate-950'])
                    ->schema([
                        Forms\Components\Placeholder::make('avviso_doppione')
                            ->hiddenLabel()
                            ->content(fn (Forms\Get $get) => $this->avvisoDoppione($get))
                            ->visible(fn (Forms\Get $get): bool => $this->doppione($get) !== null)
                            ->columnSpanFull(),
                        Forms\Components\TextInput::make('azienda')
                            ->label('Azienda')
                            ->datalist(fn (): array => $this->righe)
                            ->maxLength(255),
                        Forms\Components\TextInput::make('referente')
                            ->label('Referente')
                            ->datalist(fn (): array => $this->righe)
                            ->maxLength(255),
                        Forms\Components\TextInput::make('ruolo')
                            ->label('Ruolo')
                            ->helperText('Finisce nelle note della richiesta, non in anagrafica.')
                            ->datalist(fn (): array => $this->righe)
                            ->maxLength(255),
                        // A piu' valori, non uno solo: su un biglietto ci
                        // sono quasi sempre fisso e cellulare, e spesso tre
                        // indirizzi (info, segreteria, laboratorio). Prima si
                        // teneva il primo e gli altri si buttavano (Laura,
                        // 07/12/2026). L'anagrafica li regge gia' tutti:
                        // emails e phones sono due elenchi.
                        Forms\Components\TagsInput::make('emails')
                            ->label('Email')
                            ->helperText(fn (): string => $this->avvisoIncerti($this->emailsIncerte, 'email'))
                            ->placeholder('Aggiungi')
                            ->suggestions(fn (): array => $this->emailsIncerte)
                            ->live()
                            ->columnSpanFull(),
                        Forms\Components\TagsInput::make('telefoni')
                            ->label('Telefoni')
                            ->helperText(fn (): string => $this->avvisoIncerti($this->telefoniIncerti, 'numero'))
                            ->placeholder('Aggiungi')
                            // Non pre-inseriti ma proposti: un tocco li
                            // aggiunge, e chi guarda sa che vanno verificati.
                            ->suggestions(fn (): array => $this->telefoniIncerti)
                            ->columnSpanFull(),
                        Forms\Components\TextInput::make('partita_iva')
                            ->label('Partita IVA')
                            ->live(onBlur: true)
                            ->maxLength(11),
                        Forms\Components\TextInput::make('sito')->label('Sito'),
                        Forms\Components\TextInput::make('via')
                            ->label('Indirizzo')
                            ->columnSpanFull(),
                        Forms\Components\TextInput::make('citta')->label('Città'),
                        Forms\Components\TextInput::make('cap')->label('CAP')->maxLength(5),
                        Forms\Components\TextInput::make('provincia')->label('Provincia')->maxLength(2),
                        Forms\Components\Textarea::make('note')
                            ->label('Note')
                            ->rows(2)
                            ->columnSpanFull(),
                    ]),

                Forms\Components\Section::make('Cosa ha letto')
                    ->description('Il testo grezzo, se serve controllare qualcosa che il riconoscimento ha sbagliato.')
                    ->collapsed()
                    ->collapsible()
                    ->visible(fn (): bool => $this->letto)
                    ->extraAttributes(['class' => 'rounded-2xl border border-slate-200 bg-white shadow-sm dark:border-slate-800 dark:bg-slate-950'])
                    ->schema([
                        Forms\Components\Placeholder::make('testo')
                            ->hiddenLabel()
                            ->content(fn (): HtmlString => new HtmlString(
                                '<pre style="white-space:pre-wrap;font-size:.8rem;opacity:.8;">'
                                .e((string) ($this->dati['testo_letto'] ?? '')).'</pre>'
                            )),
                    ]),
            ]);
    }

    /** Legge il biglietto appena caricato e riempie quello che riesce. */
    public function leggi(): void
    {
        $foto = $this->dati['foto'] ?? null;
        $foto = is_array($foto) ? reset($foto) : $foto;

        if (blank($foto)) {
            $this->letto = false;

            return;
        }

        $percorso = is_string($foto)
            ? Storage::disk('public')->path($foto)
            : $foto->getRealPath();

        if (! is_file($percorso)) {
            return;
        }

        $letto = app(LettoreBiglietto::class)->leggi($percorso);

        $this->riempi($letto);

        Notification::make()
            ->title($letto['fonte'] === 'qr'
                ? 'Letto dal QR del biglietto: i dati sono esatti'
                : 'Letto dal testo del biglietto: controlla i campi')
            ->success()
            ->send();
    }

    /**
     * L'avviso sotto al campo, quando c'e' qualcosa da controllare.
     *
     * @param  array<int, string>  $incerti
     */
    private function avvisoIncerti(array $incerti, string $cosa): string
    {
        if ($incerti === []) {
            return 'Tocca la × per togliere quelli che non servono.';
        }

        return 'Letture incerte, da controllare sulla foto prima di aggiungerle: '
            .implode(' · ', $incerti)
            .'. Ogni '.$cosa.' qui sopra invece e\' stato letto uguale da piu\' passaggi.';
    }

    /** Riempie i campi dal testo incollato, senza passare dalla foto. */
    public function leggiDalTesto(?string $testo): void
    {
        if (blank($testo) || mb_strlen(trim($testo)) < 10) {
            return;
        }

        $this->riempi(app(LettoreBiglietto::class)->leggiTesto($testo));

        Notification::make()
            ->title('Letto dal testo incollato')
            ->success()
            ->send();
    }

    /**
     * Mette nei campi quello che e' stato riconosciuto.
     *
     * Si riempie solo quello che e' vuoto: se stai correggendo a mano e poi
     * incolli o riscatti, non ti si cancella il lavoro fatto.
     *
     * @param  array<string, mixed>  $letto
     */
    private function riempi(array $letto): void
    {
        $this->righe = $letto['righe'];
        $this->telefoniIncerti = $letto['telefoni_incerti'] ?? [];
        $this->emailsIncerte = $letto['emails_incerte'] ?? [];
        $this->letto = true;

        $this->dati = [
            ...$this->dati,
            'azienda' => $this->dati['azienda'] ?? $letto['azienda'],
            'referente' => $this->dati['referente'] ?? $letto['referente'],
            'ruolo' => $this->dati['ruolo'] ?? $letto['ruolo'],
            'emails' => filled($this->dati['emails'] ?? null) ? $this->dati['emails'] : $letto['emails'],
            'telefoni' => filled($this->dati['telefoni'] ?? null) ? $this->dati['telefoni'] : $letto['telefoni'],
            'sito' => $this->dati['sito'] ?? $letto['sito'],
            'partita_iva' => $this->dati['partita_iva'] ?? $letto['partita_iva'],
            'cap' => $this->dati['cap'] ?? $letto['cap'],
            'via' => $this->dati['via'] ?? $letto['via'],
            'citta' => $this->dati['citta'] ?? $letto['citta'],
            'provincia' => $this->dati['provincia'] ?? $letto['provincia'],
            'testo_letto' => $letto['testo'],
        ];
    }

    /**
     * Il cliente che potrebbe essere lo stesso, cercato per email o per
     * partita IVA. Sono le due cose che non si ripetono per caso.
     */
    private function doppione(Forms\Get $get): ?Customer
    {
        return $this->doppioneDa((array) $get('emails'), $get('partita_iva'));
    }

    /**
     * Lo stesso controllo, a partire dai valori: lo usa anche il salvataggio.
     *
     * Si cercano TUTTE le email del biglietto, non la prima: il cliente puo'
     * essere gia' in archivio sotto "segreteria@" mentre sul biglietto la
     * prima e' "laboratorio@", e cercarne una sola lo farebbe entrare due
     * volte.
     *
     * @param  array<int, string>  $emails
     */
    private function doppioneDa(array $emails, ?string $piva): ?Customer
    {
        $emails = array_values(array_filter(array_map('mb_strtolower', $emails)));

        if ($emails === [] && blank($piva)) {
            return null;
        }

        return Customer::query()
            ->where(function ($q) use ($emails, $piva) {
                if (filled($piva)) {
                    $q->orWhere('vat_number', $piva);
                }

                foreach ($emails as $email) {
                    $q->orWhereJsonContains('emails', $email);
                }
            })
            ->first();
    }

    private function avvisoDoppione(Forms\Get $get): HtmlString
    {
        $cliente = $this->doppione($get);

        if (! $cliente) {
            return new HtmlString('');
        }

        $nome = DisplayName::titleCase($cliente->company_name) ?: $cliente->company_name;

        return new HtmlString(
            '<div style="padding:.7rem .9rem;border-radius:.6rem;border-left:3px solid #f59e0b;background:rgba(245,158,11,.08);">'
            .'<strong>Questo contatto c\'è già: '.e((string) $nome).'</strong><br>'
            .'<span style="font-size:.85rem;opacity:.8;">La richiesta verrà appesa a questa scheda, '
            .'e i recapiti nuovi vengono <em>aggiunti</em> a quelli che ha già, non sostituiti.</span></div>'
        );
    }

    public function salva(): void
    {
        $dati = $this->getForm('form')?->getState() ?? [];

        if (blank($dati['azienda'] ?? null) && blank($dati['referente'] ?? null)) {
            Notification::make()->title('Serve almeno l\'azienda o il referente')->danger()->send();

            return;
        }

        $cliente = $this->doppioneDa((array) ($dati['emails'] ?? []), $dati['partita_iva'] ?? null);

        $cliente
            ? $this->aggiornaCliente($cliente, $dati)
            : $cliente = $this->creaCliente($dati);

        $richiesta = InformationRequest::create([
            'tenant_id' => Filament::getTenant()?->getKey(),
            'customer_id' => $cliente->getKey(),
            'request_details' => $this->testoRichiesta($dati),
            'status' => 'nuova',
            'source' => 'biglietto',
            // Il biglietto resta: e' la prova di cosa c'era scritto, e
            // serve proprio quando il riconoscimento sbaglia. Un cellulare
            // con una cifra storta si scopre solo riguardando la foto.
            'foto_biglietto' => $this->percorsoFoto(),
        ]);

        Notification::make()
            ->title("Creata la richiesta {$richiesta->number}")
            ->body(DisplayName::titleCase($cliente->company_name) ?: $cliente->company_name)
            ->success()
            ->send();

        $this->dati = [];
        $this->righe = [];
        $this->telefoniIncerti = [];
        $this->emailsIncerte = [];
        $this->letto = false;
        $this->getForm('form')?->fill();
    }

    /** Il percorso della foto caricata, come lo conserva lo storage. */
    private function percorsoFoto(): ?string
    {
        $foto = $this->dati['foto'] ?? null;
        $foto = \is_array($foto) ? reset($foto) : $foto;

        return \is_string($foto) && filled($foto) ? $foto : null;
    }

    /** @param array<string, mixed> $dati */
    private function creaCliente(array $dati): Customer
    {
        return Customer::create([
            'tenant_id' => Filament::getTenant()?->getKey(),
            'company_name' => $dati['azienda'] ?? $dati['referente'],
            'first_name' => $this->nome($dati['referente'] ?? null, primo: true),
            'last_name' => $this->nome($dati['referente'] ?? null, primo: false),
            'emails' => array_values(array_filter((array) ($dati['emails'] ?? []))),
            'phones' => array_values(array_filter((array) ($dati['telefoni'] ?? []))),
            'vat_number' => $dati['partita_iva'] ?? null,
            'website' => $dati['sito'] ?? null,
            'street' => $dati['via'] ?? null,
            'city' => $dati['citta'] ?? null,
            'postal_code' => $dati['cap'] ?? null,
            'province' => $dati['provincia'] ?? null,
            'source' => 'biglietto',
        ]);
    }

    /**
     * Sul cliente che c'e' gia' si AGGIUNGE, non si sovrascrive.
     *
     * E' la stessa prudenza del modulo dal sito, ma senza il suo difetto:
     * li' un recapito nuovo veniva scartato anche quando in anagrafica non
     * c'era niente, e Bergamo Luigi e' rimasto senza telefono per undici
     * mesi con il numero scritto nel modulo.
     *
     * @param  array<string, mixed>  $dati
     */
    private function aggiornaCliente(Customer $cliente, array $dati): void
    {
        $aggiunta = function (?array $attuali, array $nuovi): array {
            $attuali = array_values(array_filter($attuali ?? []));

            foreach (array_filter($nuovi) as $nuovo) {
                if (! \in_array($nuovo, $attuali, true)) {
                    $attuali[] = $nuovo;
                }
            }

            return $attuali;
        };

        $cliente->emails = $aggiunta($cliente->emails, (array) ($dati['emails'] ?? []));
        $cliente->phones = $aggiunta($cliente->phones, (array) ($dati['telefoni'] ?? []));

        foreach (['vat_number' => 'partita_iva', 'website' => 'sito', 'street' => 'via',
            'city' => 'citta', 'postal_code' => 'cap', 'province' => 'provincia'] as $colonna => $campo) {
            if (blank($cliente->{$colonna}) && filled($dati[$campo] ?? null)) {
                $cliente->{$colonna} = $dati[$campo];
            }
        }

        $cliente->save();
    }

    private function nome(?string $completo, bool $primo): ?string
    {
        if (blank($completo)) {
            return null;
        }

        // Via i titoli prima di spezzare: "Dott.ssa Chiara Venturini" non ha
        // "Dott.ssa" come nome di battesimo.
        $pulito = trim(preg_replace('/^(dott\.?ssa|dott\.?|ing\.?|sig\.?ra|sig\.?|avv\.?|geom\.?|p\.?i\.?)\s+/iu', '', $completo) ?? '');
        $pezzi = preg_split('/\s+/', $pulito) ?: [];

        if (count($pezzi) < 2) {
            return $primo ? ($pezzi[0] ?? null) : null;
        }

        // Il nome di battesimo e' il primo pezzo, il cognome tutto il resto:
        // "Maria Chiara De Luca" ha due parole per parte. L'array_shift va
        // fatto PRIMA di decidere cosa restituire — dentro il ternario il
        // ramo non scelto non viene eseguito, e il cognome usciva col nome
        // ancora attaccato ("Chiara Chiara Venturini").
        $nome = array_shift($pezzi);

        return $primo ? $nome : implode(' ', $pezzi);
    }

    /** @param array<string, mixed> $dati */
    private function testoRichiesta(array $dati): string
    {
        $righe = ['Contatto raccolto da biglietto da visita.'];

        if (filled($dati['referente'] ?? null)) {
            $righe[] = 'Referente: '.$dati['referente']
                .(filled($dati['ruolo'] ?? null) ? ' — '.$dati['ruolo'] : '');
        }

        if (filled($dati['note'] ?? null)) {
            $righe[] = $dati['note'];
        }

        return implode("\n", $righe);
    }
}
