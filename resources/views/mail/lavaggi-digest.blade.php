@php
    // Il sottotitolo dice quale delle due liste c'e' dentro: la mail parte
    // anche quando non c'e' niente in scadenza ma un impianto non ha cadenza.
    $pezzi = [];
    if (count($schedules)) {
        $pezzi[] = count($schedules).' impianti scaduti o in scadenza';
    }
    if (count($senzaCadenza)) {
        $pezzi[] = count($senzaCadenza) === 1
            ? '1 impianto senza cadenza'
            : count($senzaCadenza).' impianti senza cadenza';
    }
@endphp
<x-mail::message>
<x-mail.hero
	kicker="Lavaggi impianti"
	:title="$tenant->name"
	:subtitle="implode(' · ', $pezzi)"
/>

@if(count($schedules))
Questi piani di lavaggio sono gia' scaduti o scadono entro {{ $days }} giorni.

@foreach($schedules as $schedule)
<x-mail.due-card
	:overdue="$schedule->next_due_date->isPast()"
	:status="$schedule->next_due_date->isPast() ? 'Scaduto' : 'In scadenza'"
	:date="$schedule->next_due_date->format('d/m/Y')"
	:title="\App\Support\DisplayName::titleCase($schedule->customer?->full_name) ?? '—'"
>
<p style="margin: 0 0 6px; font-size: 14px; color: #3f3f46;">{{ \App\Filament\Resources\MaintenanceScheduleResource::impiantoHero($schedule) }}</p>
<p style="margin: 0; font-size: 13px; color: #71717a;">Ultimo lavaggio: {{ $schedule->lastLavaggio?->data?->format('d/m/Y') ?? '—' }}</p>
</x-mail.due-card>
@endforeach

<x-mail::button :url="\App\Filament\Resources\MaintenanceScheduleResource::getUrl('index', tenant: $tenant)">
Apri i piani di manutenzione
</x-mail::button>

Ricevi questa mail ogni settimana: un piano resta in elenco finche' non viene registrato un nuovo lavaggio, che sposta in avanti la sua prossima scadenza.
@endif

@if(count($senzaCadenza))
## Impianti senza cadenza

Per questi impianti acqua e birra non risulta **nessuna cadenza**: ogni quanti giorni tornare non lo dice nessuno, quindi non hanno una prossima scadenza e non possono comparire nell'elenco qui sopra. Non e' una scadenza vicina: e' una scadenza che non esiste, e finche' manca nessun promemoria potra' avvisare.

@foreach($senzaCadenza as $piano)
- **{{ \App\Support\DisplayName::titleCase($piano->customer?->full_name) ?? '—' }}** — {{ \App\Filament\Resources\MaintenanceScheduleResource::impiantoHero($piano) }} — ultimo lavaggio: {{ $piano->lastLavaggio?->data?->format('d/m/Y') ?? 'mai registrato' }}
@endforeach

Basta mettere la cadenza in giorni sulla scheda del piano (per l'acqua tipicamente 120, per la birra 30): la prossima scadenza si calcola da sola dall'ultimo lavaggio, e dalla settimana dopo l'impianto entra in questo promemoria. Gli impianti vino, bibite, selz e spritz non sono in questo elenco: quelli vanno a chiamata ed e' giusto che non scadano.

<x-mail::button :url="\App\Support\Controlli\RegistroControlli::conFiltro(\App\Filament\Resources\MaintenanceScheduleResource::getUrl('index', tenant: $tenant), 'controllo_piani_senza_cadenza')">
Apri i piani senza cadenza
</x-mail::button>
@endif

<x-slot:footer>
<x-mail.footer-tenant :tenant="$tenant" />
</x-slot:footer>
</x-mail::message>
