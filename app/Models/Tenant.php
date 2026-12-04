<?php

namespace App\Models;

use App\Models\Concerns\LogsAuditTrail;
use Filament\Models\Contracts\HasName;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class Tenant extends Model implements HasName
{
    use HasUuids, LogsAuditTrail, SoftDeletes;

    protected $fillable = [
        'name',
        'legal_name',
        'vat_number',
        'tax_code',
        'sdi',
        'iban',
        'email',
        'notify_staff_emails',
        'notify_information_request_emails',
        'notify_leave_request_emails',
        'notify_quote_emails',
        'notify_noleggio_emails',
        'notify_quote_group_emails',
        'notify_deadline_emails',
        'notify_lavaggio_emails',
        'notify_customer_gestionale_emails',
        'notify_customer_gestionale_review_emails',
        'notify_gestionale_sync_digest_emails',
        'notify_gestionale_sync_failed_emails',
        'notify_lavori_notturni_emails',
        'notify_service_report_emails',
        'phone',
        'fax',
        'street',
        'postal_code',
        'city',
        'province',
        'slug',
        'is_master',
        'is_active',
        'logo_path',
        'primary_color',
        'client_contact_name',
        'client_contact_phone',
        'notify_quote_response_emails',
        'notify_sollecito_pagamento_emails',
    ];

    protected $casts = [
        'is_master' => 'boolean',
        'is_active' => 'boolean',
        'notify_staff_emails' => 'array',
        'notify_information_request_emails' => 'array',
        'notify_leave_request_emails' => 'array',
        'notify_quote_emails' => 'array',
        'notify_noleggio_emails' => 'array',
        'notify_quote_group_emails' => 'array',
        'notify_deadline_emails' => 'array',
        'notify_lavaggio_emails' => 'array',
        'notify_customer_gestionale_emails' => 'array',
        'notify_customer_gestionale_review_emails' => 'array',
        'notify_gestionale_sync_digest_emails' => 'array',
        'notify_gestionale_sync_failed_emails' => 'array',
        'notify_lavori_notturni_emails' => 'array',
        'notify_service_report_emails' => 'array',
        'notify_quote_response_emails' => 'array',
        'notify_sollecito_pagamento_emails' => 'array',
    ];

    protected static function booted(): void
    {
        // Nessuna cascata implementata per Tenant: quasi ogni tabella
        // dell'app ha una FK tenant_id, e su soft delete le cascadeOnDelete()
        // del DB non scattano piu' (e' un UPDATE, non una DELETE). Invece di
        // lasciare un tenant "nascosto" con tutti i suoi dati ancora vivi e
        // orfani, blocchiamo la cancellazione finche' non e' vuoto.
        static::deleting(function (self $tenant) {
            if ($tenant->hasBlockingRelatedRecords()) {
                return false;
            }
        });
    }

    /**
     * Vedi Tenant::booted(): usato per bloccare la cancellazione (soft
     * delete incluso) finche' il tenant ha ancora dati collegati.
     */
    public function hasBlockingRelatedRecords(): bool
    {
        return $this->users()->exists()
            || $this->customers()->exists()
            || $this->quotes()->exists()
            || $this->quoteGroups()->exists()
            || $this->informationRequests()->exists()
            || $this->serviceReports()->exists()
            || $this->machineUnits()->exists()
            || $this->vehicles()->exists()
            || $this->maintenanceSchedules()->exists()
            || $this->lavaggi()->exists()
            || $this->timeEntries()->exists()
            || $this->leaveRequests()->exists()
            || $this->materialOrders()->exists()
            || $this->products()->exists()
            || $this->categories()->exists()
            || $this->productFamilies()->exists();
    }

    public function users(): HasMany
    {
        return $this->hasMany(User::class);
    }

    public function deadlines(): MorphMany
    {
        return $this->morphMany(Deadline::class, 'deadlinable');
    }

    /**
     * Relazioni richieste da Filament stesso per creare record tramite il
     * pannello (Resources\Pages\CreateRecord::associateRecordWithTenant()),
     * non solo per la lettura: senza queste, il pulsante "Nuovo" lancia
     * un'eccezione anche se il nostro global scope custom (BelongsToTenant)
     * gestisce gia' correttamente lettura e assegnazione automatica.
     *
     * Il nome lo cerca Filament, e di suo lo costruisce al plurale inglese
     * del modello (`letturaCasettas`, `noleggios`): per quelle italiane la
     * risorsa lo dichiara con $tenantRelationshipName. Dimenticarsene non
     * si vede provando la pagina, perche' l'ELENCO funziona comunque --
     * salta solo il salvataggio (09/11/2026, le casette dell'acqua).
     */
    public function categories(): HasMany
    {
        return $this->hasMany(Category::class);
    }

    public function products(): HasMany
    {
        return $this->hasMany(Product::class);
    }

    public function productFamilies(): HasMany
    {
        return $this->hasMany(ProductFamily::class);
    }

    public function customers(): HasMany
    {
        return $this->hasMany(Customer::class);
    }

    public function quotes(): HasMany
    {
        return $this->hasMany(Quote::class);
    }

    public function offerteCaffe(): HasMany
    {
        return $this->hasMany(OffertaCaffe::class);
    }

    public function quoteGroups(): HasMany
    {
        return $this->hasMany(QuoteGroup::class);
    }

    public function informationRequests(): HasMany
    {
        return $this->hasMany(InformationRequest::class);
    }

    public function serviceReports(): HasMany
    {
        return $this->hasMany(ServiceReport::class);
    }

    public function machineUnits(): HasMany
    {
        return $this->hasMany(MachineUnit::class);
    }

    public function vehicles(): HasMany
    {
        return $this->hasMany(Vehicle::class);
    }

    public function maintenanceSchedules(): HasMany
    {
        return $this->hasMany(MaintenanceSchedule::class);
    }

    public function lavaggi(): HasMany
    {
        return $this->hasMany(Lavaggio::class);
    }

    public function timeEntries(): HasMany
    {
        return $this->hasMany(TimeEntry::class);
    }

    public function leaveRequests(): HasMany
    {
        return $this->hasMany(LeaveRequest::class);
    }

    public function materialOrders(): HasMany
    {
        return $this->hasMany(MaterialOrder::class);
    }

    public function lettureCasette(): HasMany
    {
        return $this->hasMany(LetturaCasetta::class);
    }

    public function interventiProgrammati(): HasMany
    {
        return $this->hasMany(InterventoProgrammato::class);
    }

    public function noleggi(): HasMany
    {
        return $this->hasMany(Noleggio::class);
    }

    public function agenti(): HasMany
    {
        return $this->hasMany(Agente::class);
    }

    public function contrattiAssistenza(): HasMany
    {
        return $this->hasMany(ContrattoAssistenza::class);
    }

    public function getFilamentName(): string
    {
        return $this->name;
    }

    /**
     * Restituisce i destinatari per tipo evento con fallback alla vecchia
     * lista unica (notify_staff_emails) finche' i campi specifici non sono
     * valorizzati.
     *
     * @return array<int, string>
     */
    public function notificationRecipients(string $event): array
    {
        $legacy = $this->normalizedRecipients($this->notify_staff_emails);

        // notify_customer_gestionale_emails era l'unica lista condivisa dai
        // tre eventi Eureka prima che venissero separati: resta come
        // fallback intermedio cosi' i tenant gia' configurati non perdono i
        // destinatari finche' non compilano le nuove liste dedicate.
        $gestionaleFallback = $this->normalizedRecipients($this->notify_customer_gestionale_emails, $legacy);

        return match ($event) {
            'information_request' => $this->normalizedRecipients($this->notify_information_request_emails, $legacy),
            'leave_request' => $this->normalizedRecipients($this->notify_leave_request_emails, $legacy),
            'quote' => $this->normalizedRecipients($this->notify_quote_emails, $legacy),
            // Niente riserva sui destinatari globali: un contratto di
            // noleggio lo seguono due persone, e mandarlo a tutto lo staff
            // perche' la lista e' vuota sarebbe peggio che non mandarlo.
            'noleggio' => $this->normalizedRecipients($this->notify_noleggio_emails),
            'quote_group' => $this->normalizedRecipients($this->notify_quote_group_emails, $legacy),
            'deadline' => $this->normalizedRecipients($this->notify_deadline_emails, $legacy),
            // Nessun fallback ai destinatari globali: il digest dei lavaggi e'
            // una lista operativa ristretta (chi programma i giri di lavaggio),
            // non un avviso da mandare a tutto lo staff perche' le altre liste
            // sono compilate.
            'lavaggio' => $this->normalizedRecipients($this->notify_lavaggio_emails),
            'customer_gestionale_review' => $this->normalizedRecipients($this->notify_customer_gestionale_review_emails, $gestionaleFallback),
            'gestionale_sync_digest' => $this->normalizedRecipients($this->notify_gestionale_sync_digest_emails, $gestionaleFallback),
            'gestionale_sync_failed' => $this->normalizedRecipients($this->notify_gestionale_sync_failed_emails, $gestionaleFallback),
            // "Un lavoro automatico non funziona" (vedi
            // ControllaLavoriNotturni). Qui la riserva e' importante quanto
            // la lista: l'avviso nasce proprio perche' per due settimane
            // nessuno ha saputo di tredici giri falliti, e un avviso che non
            // parte perche' la casella e' vuota sarebbe lo stesso silenzio
            // con un nome nuovo. Quindi ripiega su chi riceve gia' il "sync
            // Eureka fallito", che e' la stessa persona che se ne occupa.
            'lavori_notturni' => $this->normalizedRecipients(
                $this->notify_lavori_notturni_emails,
                $this->normalizedRecipients($this->notify_gestionale_sync_failed_emails, $gestionaleFallback),
            ),
            // Nessun fallback ai destinatari globali: prima di questo campo il
            // rapportino non aveva alcuna lista fissa, solo un CC manuale a
            // ogni invio, quindi il default resta "nessuno".
            'service_report' => $this->normalizedRecipients($this->notify_service_report_emails),
            // Il cliente ha risposto dal link nella mail del preventivo
            // (conferma, domanda, richiamata, "per ora no"). Finche' la
            // lista e' vuota vanno a chi riceve gia' la copia dei preventivi.
            'quote_response' => $this->normalizedRecipients($this->notify_quote_response_emails, $this->normalizedRecipients($this->notify_quote_emails, $legacy)),
            // Copia dei solleciti di pagamento. Nessuna riserva sui
            // destinatari globali: una mail che chiede soldi a un cliente
            // non si manda in copia a tutto lo staff perche' nessuno ha
            // compilato la lista. Finche' e' vuota, la copia non parte e
            // basta — chi ha premuto il pulsante lo sa, e il sollecito
            // resta scritto nel CRM.
            'sollecito_pagamento' => $this->normalizedRecipients($this->notify_sollecito_pagamento_emails),
            default => $legacy,
        };
    }

    /**
     * @param  array<int, string>|null  $fallback
     * @return array<int, string>
     */
    protected function normalizedRecipients(mixed $value, ?array $fallback = null): array
    {
        $emails = array_values(array_unique(array_filter((array) $value)));

        if (! empty($emails)) {
            return $emails;
        }

        return $fallback ?? [];
    }

    /**
     * Riga indirizzo/dati fiscali/contatti per l'intestazione dei documenti
     * PDF (preventivo, ordine materiali, rapportino) — prima calcolate in modo
     * identico e indipendente in ciascun template, con rischio di disallineamento
     * a ogni modifica del formato. Vedi resources/views/components/pdf-letterhead.blade.php.
     */
    public function pdfAddressLine(): ?string
    {
        $line = trim("{$this->street}, {$this->postal_code} {$this->city}".($this->province ? " ({$this->province})" : ''), ' ,');

        return $line ?: null;
    }

    public function pdfFiscalLine(): ?string
    {
        $line = trim(collect([
            ($this->tax_code || $this->vat_number) ? 'C.F. - P.I. '.($this->tax_code ?: $this->vat_number) : null,
            $this->sdi ? "Codice SDI: {$this->sdi}" : null,
        ])->filter()->implode(' — '));

        return $line ?: null;
    }

    public function ibanLine(): ?string
    {
        $line = trim(collect([
            $this->iban ? "IBAN: {$this->iban}" : null,
        ])->filter()->implode(' — '));

        return $line ?: null;
    }

    public function pdfContactLine(): ?string
    {
        $line = trim(collect([
            $this->phone ? "Tel. {$this->phone}" : null,
            $this->fax ? "Fax. {$this->fax}" : null,
            $this->email,
        ])->filter()->implode(' — '));

        return $line ?: null;
    }

    /**
     * Eureka e' un'integrazione specifica di ALEX (il tenant master), non di
     * ogni partner: le credenziali vivono in .env (config/services.php →
     * eureka.*), globali per l'intera app, non per-tenant — un partner non
     * deve mai poterle vedere o modificare dal pannello. Il gate resta
     * comunque per-tenant (is_master) cosi' azioni/pulsanti Eureka restano
     * nascosti sugli account partner anche a integrazione configurata.
     */
    public function hasGestionaleEurekaCredentials(): bool
    {
        return $this->is_master
            && filled(config('services.eureka.base_url'))
            && filled(config('services.eureka.username'))
            && filled(config('services.eureka.password'));
    }
}
