<?php

namespace App\Filament\Pages;

use App\Models\Tenant;
use BezhanSalleh\FilamentShield\Traits\HasPageShield;
use Filament\Facades\Filament;
use Filament\Forms\Components\TagsInput;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Forms\Contracts\HasForms;
use Filament\Forms\Form;
use Filament\Notifications\Notification;
use Filament\Pages\Page;

/**
 * Destinatari fissi avvisati via mail per eventi non legati a un
 * utente/ruolo specifico di QUESTO tenant: ogni evento ha la sua lista
 * dedicata (richieste informazioni, ferie/permessi, preventivi, offerte).
 */
class NotificationSettings extends Page implements HasForms
{
    use HasPageShield, InteractsWithForms;

    protected static ?string $navigationIcon = 'heroicon-o-bell-alert';

    protected static ?string $navigationGroup = 'Impostazioni';

    protected static ?int $navigationSort = 5;

    protected static ?string $navigationLabel = 'Notifiche';

    protected static ?string $title = 'Notifiche';

    protected static string $view = 'filament.pages.notification-settings';

    public ?array $data = [];

    public function mount(): void
    {
        // instanceof e non un ?->: Filament::getTenant() e' tipizzato
        // ?Model, e senza il controllo l'analisi statica non sa che quel
        // Model e' un'azienda con le sue liste di destinatari.
        $tenant = Filament::getTenant();
        $azienda = $tenant instanceof Tenant ? $tenant : null;

        $this->form->fill([
            'notify_information_request_emails' => $azienda?->notificationRecipients('information_request') ?? [],
            'notify_leave_request_emails' => $azienda?->notificationRecipients('leave_request') ?? [],
            'notify_quote_emails' => $azienda?->notificationRecipients('quote') ?? [],
            'notify_quote_group_emails' => $azienda?->notificationRecipients('quote_group') ?? [],
            'notify_deadline_emails' => $azienda?->notificationRecipients('deadline') ?? [],
            'notify_lavaggio_emails' => $azienda?->notificationRecipients('lavaggio') ?? [],
            'notify_customer_gestionale_review_emails' => $azienda?->notificationRecipients('customer_gestionale_review') ?? [],
            'notify_gestionale_sync_digest_emails' => $azienda?->notificationRecipients('gestionale_sync_digest') ?? [],
            'notify_gestionale_sync_failed_emails' => $azienda?->notificationRecipients('gestionale_sync_failed') ?? [],
            'notify_lavori_notturni_emails' => $azienda?->notificationRecipients('lavori_notturni') ?? [],
            'notify_service_report_emails' => $azienda?->notificationRecipients('service_report') ?? [],
            'notify_quote_response_emails' => $azienda?->notificationRecipients('quote_response') ?? [],
            'notify_sollecito_pagamento_emails' => $azienda?->notificationRecipients('sollecito_pagamento') ?? [],
        ]);
    }

    public function getSubheading(): ?string
    {
        return 'Imposta destinatari diversi per ogni tipologia di email, per questa azienda.';
    }

    public function form(Form $form): Form
    {
        return $form
            ->schema([
                TagsInput::make('notify_information_request_emails')
                    ->label('Richieste informazioni')
                    ->placeholder('indirizzo@esempio.it')
                    ->nestedRecursiveRules(['email'])
                    ->splitKeys([',', 'Tab'])
                    ->color('primary')
                    ->helperText('Chi riceve le richieste che arrivano dal sito o da inserimento manuale.')
                    ->extraAttributes(['data-tour' => 'notification-settings-field-first']),
                TagsInput::make('notify_leave_request_emails')
                    ->label('Ferie e permessi')
                    ->placeholder('indirizzo@esempio.it')
                    ->nestedRecursiveRules(['email'])
                    ->splitKeys([',', 'Tab'])
                    ->color('primary')
                    ->helperText('In copia alle comunicazioni di approvazione/rifiuto.'),
                TagsInput::make('notify_quote_emails')
                    ->label('Preventivi')
                    ->placeholder('indirizzo@esempio.it')
                    ->nestedRecursiveRules(['email'])
                    ->splitKeys([',', 'Tab'])
                    ->color('primary')
                    ->helperText('In copia all invio dei preventivi ai clienti.'),
                TagsInput::make('notify_noleggio_emails')
                    ->label('Noleggi')
                    ->placeholder('indirizzo@esempio.it')
                    ->nestedRecursiveRules(['email'])
                    ->splitKeys([',', 'Tab'])
                    ->color('primary')
                    ->helperText('In copia all\'invio del contratto di noleggio al cliente. Senza nessun indirizzo non parte copia a nessuno.'),
                TagsInput::make('notify_quote_response_emails')
                    ->label('Risposte dei clienti ai preventivi')
                    ->placeholder('indirizzo@esempio.it')
                    ->nestedRecursiveRules(['email'])
                    ->splitKeys([',', 'Tab'])
                    ->color('success')
                    ->helperText('Quando un cliente, dal link nella mail, conferma il preventivo, fa una domanda, chiede di essere richiamato o risponde "per ora no".'),
                TagsInput::make('notify_quote_group_emails')
                    ->label('Offerte globali')
                    ->placeholder('indirizzo@esempio.it')
                    ->nestedRecursiveRules(['email'])
                    ->splitKeys([',', 'Tab'])
                    ->color('primary')
                    ->helperText('In copia all invio delle offerte con piu soluzioni.'),
                TagsInput::make('notify_deadline_emails')
                    ->label('Scadenze')
                    ->placeholder('indirizzo@esempio.it')
                    ->nestedRecursiveRules(['email'])
                    ->splitKeys([',', 'Tab'])
                    ->color('primary')
                    ->helperText('Promemoria settimanale con le scadenze in avvicinamento o scadute.'),
                TagsInput::make('notify_lavaggio_emails')
                    ->label('Lavaggi da programmare')
                    ->placeholder('indirizzo@esempio.it')
                    ->nestedRecursiveRules(['email'])
                    ->splitKeys([',', 'Tab'])
                    ->color('primary')
                    ->helperText('Promemoria settimanale con i piani di lavaggio gia\' scaduti o in scadenza nei 7 giorni successivi.'),
                TagsInput::make('notify_customer_gestionale_review_emails')
                    ->label('Clienti da rivedere su Eureka')
                    ->placeholder('indirizzo@esempio.it')
                    ->nestedRecursiveRules(['email'])
                    ->splitKeys([',', 'Tab'])
                    ->color('primary')
                    ->helperText('Preventivo accettato da un cliente nuovo, o modifica su un cliente gia\' collegato a Eureka.'),
                TagsInput::make('notify_gestionale_sync_digest_emails')
                    ->label('Digest sync Eureka')
                    ->placeholder('indirizzo@esempio.it')
                    ->nestedRecursiveRules(['email'])
                    ->splitKeys([',', 'Tab'])
                    ->color('primary')
                    ->helperText('Riepilogo giornaliero del sync automatico: differenze trovate, campi compilati, nuovi collegamenti proposti.'),
                TagsInput::make('notify_gestionale_sync_failed_emails')
                    ->label('Sync Eureka fallito')
                    ->placeholder('indirizzo@esempio.it')
                    ->nestedRecursiveRules(['email'])
                    ->splitKeys([',', 'Tab'])
                    ->color('danger')
                    ->helperText('Avviso quando il sync automatico giornaliero non riesce a raggiungere Eureka.'),
                TagsInput::make('notify_lavori_notturni_emails')
                    ->label('Lavori automatici fermi')
                    ->placeholder('indirizzo@esempio.it')
                    ->nestedRecursiveRules(['email'])
                    ->splitKeys([',', 'Tab'])
                    ->color('danger')
                    ->helperText('Quando un lavoro notturno (import, sync, promemoria, coda) fallisce e non si riprende: una mail per guasto, non una per giro, con un richiamo dopo una settimana se resta rotto. Senza nessun indirizzo vale la lista "Sync Eureka fallito".'),
                TagsInput::make('notify_sollecito_pagamento_emails')
                    ->label('Solleciti di pagamento')
                    ->placeholder('indirizzo@esempio.it')
                    ->nestedRecursiveRules(['email'])
                    ->splitKeys([',', 'Tab'])
                    ->color('warning')
                    ->helperText('In copia ai promemoria delle fatture scadute mandati dalla pagina dello scaduto. Senza nessun indirizzo non parte copia a nessuno.'),
                TagsInput::make('notify_service_report_emails')
                    ->label('Rapportini')
                    ->placeholder('indirizzo@esempio.it')
                    ->nestedRecursiveRules(['email'])
                    ->splitKeys([',', 'Tab'])
                    ->color('primary')
                    ->helperText('In copia fissa ad ogni invio di rapportino al cliente, oltre al CC inserito manualmente.'),
            ])
            ->statePath('data');
    }

    public function save(): void
    {
        $tenant = Filament::getTenant();
        $state = $this->form->getState();

        $informationRecipients = array_values(array_unique(array_filter((array) ($state['notify_information_request_emails'] ?? []))));
        $leaveRecipients = array_values(array_unique(array_filter((array) ($state['notify_leave_request_emails'] ?? []))));
        $quoteRecipients = array_values(array_unique(array_filter((array) ($state['notify_quote_emails'] ?? []))));
        $quoteGroupRecipients = array_values(array_unique(array_filter((array) ($state['notify_quote_group_emails'] ?? []))));
        $deadlineRecipients = array_values(array_unique(array_filter((array) ($state['notify_deadline_emails'] ?? []))));
        $lavaggioRecipients = array_values(array_unique(array_filter((array) ($state['notify_lavaggio_emails'] ?? []))));
        $gestionaleReviewRecipients = array_values(array_unique(array_filter((array) ($state['notify_customer_gestionale_review_emails'] ?? []))));
        $gestionaleSyncDigestRecipients = array_values(array_unique(array_filter((array) ($state['notify_gestionale_sync_digest_emails'] ?? []))));
        $gestionaleSyncFailedRecipients = array_values(array_unique(array_filter((array) ($state['notify_gestionale_sync_failed_emails'] ?? []))));
        $lavoriNotturniRecipients = array_values(array_unique(array_filter((array) ($state['notify_lavori_notturni_emails'] ?? []))));
        $serviceReportRecipients = array_values(array_unique(array_filter((array) ($state['notify_service_report_emails'] ?? []))));
        $quoteResponseRecipients = array_values(array_unique(array_filter((array) ($state['notify_quote_response_emails'] ?? []))));
        $sollecitoPagamentoRecipients = array_values(array_unique(array_filter((array) ($state['notify_sollecito_pagamento_emails'] ?? []))));

        $tenant?->update([
            'notify_information_request_emails' => $informationRecipients,
            'notify_leave_request_emails' => $leaveRecipients,
            'notify_quote_emails' => $quoteRecipients,
            'notify_quote_group_emails' => $quoteGroupRecipients,
            'notify_deadline_emails' => $deadlineRecipients,
            'notify_lavaggio_emails' => $lavaggioRecipients,
            'notify_customer_gestionale_review_emails' => $gestionaleReviewRecipients,
            'notify_gestionale_sync_digest_emails' => $gestionaleSyncDigestRecipients,
            'notify_gestionale_sync_failed_emails' => $gestionaleSyncFailedRecipients,
            'notify_lavori_notturni_emails' => $lavoriNotturniRecipients,
            'notify_service_report_emails' => $serviceReportRecipients,
            'notify_quote_response_emails' => $quoteResponseRecipients,
            'notify_sollecito_pagamento_emails' => $sollecitoPagamentoRecipients,
            // Manteniamo valorizzata la lista legacy finche' esiste codice
            // esterno che potrebbe ancora leggerla direttamente.
            'notify_staff_emails' => array_values(array_unique(array_filter(array_merge(
                $informationRecipients,
                $leaveRecipients,
                $quoteRecipients,
                $quoteGroupRecipients,
                $deadlineRecipients,
                $lavaggioRecipients,
                $gestionaleReviewRecipients,
                $gestionaleSyncDigestRecipients,
                $gestionaleSyncFailedRecipients,
                $serviceReportRecipients,
            )))),
        ]);

        Notification::make()
            ->title('Destinatari aggiornati')
            ->success()
            ->send();
    }
}
