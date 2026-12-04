<x-mail::message>
@php
	$tenant = $contratto->tenant ?? $cliente?->tenant;
	$customerName = \App\Support\DisplayName::titleCase($cliente?->company_name)
		?: \App\Support\DisplayName::titleCase($cliente?->full_name);
@endphp

<x-mail.hero
	:kicker="'Assistenza Franke'"
	:title="$customerName ? 'Contratti di assistenza per '.$customerName : 'Contratti di assistenza'"
/>

<x-mail.box>
{!! \App\Support\HtmlSicuro::filtra($customMessage ?? '') !!}
</x-mail.box>

<x-slot:footer>
<x-mail.footer-tenant :tenant="$tenant" />
</x-slot:footer>
</x-mail::message>
