<x-mail::message>
@php
	$tenant = $cliente->tenant;
	$azienda = $tenant?->name ?: config('app.name');

	// Il testo e' sempre quello che arriva dal modale di invio: li' l'editor
	// parte gia' scritto con testoStandard(). Il fallback serve agli invii
	// che non passano dal pannello.
	$prosa = filled($customMessage)
		? \App\Support\HtmlSicuro::filtra($customMessage)
		: \App\Mail\RichiestaRecensioneMail::testoStandard($cliente);
@endphp

{{-- Niente sottotitolo: il nome dell'azienda e' gia' nel logo sopra e
     nella firma in fondo, ripeterlo qui e' solo rumore (Laura, 22/12/2026). --}}
<x-mail.hero
	kicker="Due minuti, se ne ha voglia"
	title="Come sta andando la macchina?"
/>

{!! $prosa !!}

<div style="text-align:center;margin:26px 0 8px;">
	<div style="font-size:26px;letter-spacing:4px;color:#f59e0b;line-height:1;">&#9733;&#9733;&#9733;&#9733;&#9733;</div>
</div>

<x-mail::button :url="$urlRecensione" color="primary">
Lascia una recensione su Google
</x-mail::button>

<div style="text-align:center;color:#64748b;font-size:12px;line-height:1.6;margin-top:-6px;">
	Ci vuole meno di un minuto e serve un account Google (quello della posta va bene).<br>
	Se il pulsante non funziona, l'indirizzo è <a href="{{ $urlRecensione }}" style="color:#64748b;">{{ $urlRecensione }}</a>
</div>

<div style="margin-top:24px;">
	Grazie ancora per aver scelto {{ $azienda }} e buon lavoro!<br>
	<strong>Il team {{ $azienda }}</strong>
</div>

<x-mail.footer-tenant :tenant="$tenant" />

</x-mail::message>
