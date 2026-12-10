<x-mail::message>
@php
	$tenant = $contratto->tenant ?? $cliente?->tenant;
	$nomeCliente = \App\Support\DisplayName::titleCase($cliente?->company_name) ?: 'Cliente';
	$euro = fn ($n) => '€ '.number_format((float) $n, 2, ',', '.');
@endphp

<x-mail.hero
	:kicker="'Assistenza Franke'"
	:title="$perUfficio ? 'Contratto firmato online da '.$nomeCliente : 'Il suo contratto '.$contratto->nome()"
/>

<x-mail.box>
@if($perUfficio)
<p>{{ $nomeCliente }} ha firmato online il contratto <strong>{{ $contratto->nome() }}</strong>{{ $contratto->descrizione ? ' per '.$contratto->descrizione : '' }}.</p>
<ul>
<li>Firmato da {{ $contratto->firma_nome }}, {{ $contratto->firma_luogo }}, il {{ $contratto->firmato_online_at?->timezone(config('app.timezone'))->format('d/m/Y \a\l\l\e H:i') }}</li>
<li>Canone annuo {{ $euro($contratto->canone) }} + IVA</li>
<li>Con la seconda firma per gli artt. 1341-1342</li>
</ul>
<p>La copia firmata è in allegato ed è già archiviata sul contratto nel CRM.</p>
@else
<p>Gentile {{ $nomeCliente }},</p>
<p>grazie: abbiamo ricevuto il contratto <strong>{{ $contratto->nome() }}</strong> firmato{{ $contratto->descrizione ? ' per '.$contratto->descrizione : '' }}. In allegato trova la sua copia.</p>
<p>Canone annuo: {{ $euro($contratto->canone) }} + IVA.</p>
<p>Restiamo a disposizione per qualsiasi chiarimento.</p>
@endif
</x-mail.box>

<x-slot:footer>
<x-mail.footer-tenant :tenant="$tenant" />
</x-slot:footer>
</x-mail::message>
