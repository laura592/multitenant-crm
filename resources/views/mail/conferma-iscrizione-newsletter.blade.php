<x-mail::message>
@php
	$company = $tenant?->legal_name ?: ($tenant?->name ?: config('app.name'));
	$nome = trim((string) $iscrizione->nome);
@endphp

<x-mail.hero
	kicker="Newsletter"
	title="Manca solo una conferma"
	subtitle="Questo indirizzo è stato iscritto alla nostra newsletter dal sito. Se sei stato tu, basta un clic."
/>

<p>{{ $nome !== '' ? 'Ciao '.$nome.',' : 'Ciao,' }}</p>
<p>abbiamo ricevuto l'iscrizione di <strong>{{ $iscrizione->email }}</strong> alla newsletter di {{ $company }}. Prima di mandarti qualsiasi cosa vogliamo essere sicuri che l'indirizzo sia davvero tuo.</p>

{{-- Un bottone solo, e nessun link alternativo "annulla": chi non si e'
     iscritto non deve dover fare niente, e un secondo bottone lo
     costringerebbe a scegliere. --}}
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="margin:22px 0;border-collapse:collapse;">
	<tr>
		<td align="center" style="background:#020F30;">
			<a href="{{ $url }}" target="_blank" style="display:block;padding:14px 20px;font-size:15px;font-weight:700;line-height:1.3;word-break:normal;overflow-wrap:normal;text-decoration:none;text-align:center;color:#ffffff;">
				Sì, confermo l'iscrizione
			</a>
		</td>
	</tr>
</table>

<x-mail.box>
<p style="margin:0;font-size:13px;color:#475569;">
	<strong>Non ti sei iscritto tu?</strong> Allora non devi fare niente: senza questa conferma non ti scriveremo mai, e fra {{ $iscrizione::GIORNI_DI_VALIDITA }} giorni la richiesta sparisce da sola.
</p>
</x-mail.box>

<p style="font-size:12px;color:#64748b;">Se il pulsante non funziona, copia questo indirizzo nel browser:<br>
<span style="word-break:break-all;">{{ $url }}</span></p>

<x-mail.footer-tenant :tenant="$tenant" />
</x-mail::message>
