{{--
	Un guasto per riquadro, tre informazioni per guasto: quale lavoro, da
	quando, e la riga che il comando ha stampato prima di morire. Niente
	tabella per giro fallito: brevo:sincronizza-consensi ne colleziona
	ventiquattro al giorno e sono sempre lo stesso guasto.
--}}
<x-mail::message>
<x-mail.hero
	tone="red"
	kicker="Lavori automatici"
	:title="$tenant->name"
	:subtitle="count($guasti) === 1 ? 'Un lavoro non sta funzionando' : count($guasti).' lavori non stanno funzionando'"
/>

@if (count($guasti) === 1)
Questo lavoro automatico sta fallendo e nessuno l'ha ancora sistemato.
@else
Questi lavori automatici stanno fallendo e nessuno li ha ancora sistemati.
@endif

@foreach ($guasti as $guasto)
@php
	// copy() obbligatorio: startOfDay() su un Carbon modifica l'oggetto, e
	// senza copia la data mostrata qui sotto diventava "alle 00:00".
	$giorni = (int) $guasto['da']->copy()->startOfDay()->diffInDays(now()->startOfDay());
	$quando = match (true) {
		$giorni === 0 => 'da stanotte',
		$giorni === 1 => 'da ieri',
		default => "da {$giorni} giorni",
	};
@endphp
<x-mail.severity-panel color="red">
**{{ $guasto['etichetta'] }}** — non funziona {{ $quando }}

@if ($guasto['quanti'] === 1)
Un giro fallito, il {{ $guasto['da']->format('d/m/Y \a\l\l\e H:i') }}. Comando: `{{ $guasto['comando'] }}`
@else
{{ $guasto['quanti'] }} giri falliti, dal {{ $guasto['da']->format('d/m/Y \a\l\l\e H:i') }} all'ultimo delle {{ $guasto['ultimo']->format('H:i') }} del {{ $guasto['ultimo']->format('d/m/Y') }}. Comando: `{{ $guasto['comando'] }}`
@endif
</x-mail.severity-panel>

@if (filled($guasto['motivo']))
<pre style="margin:-12px 0 20px;padding:12px 14px;background:#18181b;color:#e4e4e7;border-radius:6px;font-size:12px;line-height:1.5;white-space:pre-wrap;word-break:break-word;">{{ $guasto['motivo'] }}</pre>
@else
Il comando non ha lasciato nessun messaggio: è uscito con codice di errore e basta. Il log di giornata in `storage/logs` è l'unico posto dove cercare.

@endif
@endforeach

Questo avviso arriva **una volta per guasto**, non una per giro, e si ripete dopo una settimana se il lavoro è ancora rotto. Quando il lavoro torna a girare bene si chiude da solo, senza nessuna mail di "tutto risolto".

<x-mail::button :url="route('filament.admin.pages.dashboard', ['tenant' => $tenant->slug])">
Apri il CRM
</x-mail::button>

<x-slot:footer>
<x-mail.footer-tenant :tenant="$tenant" />
</x-slot:footer>
</x-mail::message>
