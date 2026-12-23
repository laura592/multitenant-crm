<x-mail::message>
<x-mail.hero
	kicker="{{ 'Noleggio '.($noleggio->number ?: '') }}"
	title="Promemoria"
	:subtitle="$nomeCliente ? 'Destinatario: '.$nomeCliente : null"
/>

<x-mail.box>
{!! \App\Support\HtmlSicuro::filtra($testo ?? '') !!}
</x-mail.box>

{{-- Niente pulsanti di riscontro e niente link al documento, al contrario
     del sollecito dei preventivi: il noleggio non ha una pagina del
     cliente, e un pulsante che non porta da nessuna parte e' peggio che
     nessun pulsante. Vedi SollecitoNoleggioMail. --}}

{{-- Chiusura prestampata, come sul sollecito dei preventivi: sta qui e non
     nel testo modificabile cosi' viene DOPO la domanda. --}}
<div style="margin-top:18px;color:#334155;">
	<div>La ringraziamo per il tempo dedicato e restiamo a disposizione.</div>
	<div style="margin-top:10px;">Cordiali saluti,</div>
	<div style="font-weight:700;">{{ $tenant?->legal_name ?: ($tenant?->name ?: config('app.name')) }}</div>
</div>

<x-slot:footer>
<x-mail.footer-tenant :tenant="$tenant" />
</x-slot:footer>
</x-mail::message>
