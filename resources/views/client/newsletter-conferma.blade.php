@php
	// Pagina pubblica, aperta dalla mail: stesso linguaggio visivo della
	// pagina del preventivo (client/quote) -- navy #020F30, niente angoli
	// arrotondati, logo in alto -- e nessuna dipendenza da Livewire o dal
	// pannello, perche' ci si arriva da fuori senza sessione.
	$company = $tenant?->legal_name ?: ($tenant?->name ?: config('app.name'));
	$logoUrl = $tenant?->logo_path && file_exists(public_path('storage/'.$tenant->logo_path))
		? asset('storage/'.$tenant->logo_path)
		: asset('img/logo.svg');
	$phone = $tenant?->client_contact_phone ?: $tenant?->phone;
@endphp
<!DOCTYPE html>
<html lang="it">
<head>
	<meta charset="utf-8">
	<meta name="viewport" content="width=device-width, initial-scale=1">
	<meta name="robots" content="noindex, nofollow">
	<title>Newsletter · {{ $company }}</title>
	<style>
		body { margin:0; background:#f1f5f9; color:#1f2937; font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,Helvetica,Arial,sans-serif; line-height:1.5; }
		.foglio { max-width:560px; margin:48px auto; background:#fff; border:1px solid #e2e8f0; }
		.testa { background:#020F30; padding:18px 24px; }
		.testa img { height:34px; display:block; }
		.corpo { padding:28px 24px 32px; }
		h1 { font-size:21px; line-height:1.3; margin:0 0 12px; color:#020F30; }
		p { margin:0 0 12px; }
		.email { font-weight:700; color:#020F30; word-break:break-all; }
		.riga { margin-top:22px; padding-top:14px; border-top:1px solid #e2e8f0; font-size:12.5px; color:#64748b; }
		.riga a { color:#020F30; font-weight:700; text-decoration:none; white-space:nowrap; }
		.segno { display:inline-block; font-size:13px; font-weight:700; letter-spacing:.04em; text-transform:uppercase; padding:5px 10px; margin-bottom:14px; }
		.ok { background:#dcfce7; color:#047857; }
		.neutro { background:#f1f5f9; color:#475569; }
		@media (max-width:620px) { .foglio { margin:0; border:none; } }
	</style>
</head>
<body>
	<div class="foglio">
		<div class="testa"><img src="{{ $logoUrl }}" alt="{{ $company }}"></div>
		<div class="corpo">
			@switch($esito)
				@case('confermata')
					<div class="segno ok">Iscrizione confermata</div>
					<h1>Ci sei.</h1>
					<p>L'indirizzo <span class="email">{{ $iscrizione->email }}</span> è iscritto alla newsletter di {{ $company }}.</p>
					<p>Ti scriveremo solo quando abbiamo qualcosa da dirti, e da ogni messaggio potrai cancellarti con un clic.</p>
					@break

				@case('gia_confermata')
					<div class="segno neutro">Era già tutto a posto</div>
					<h1>Questa iscrizione era già confermata.</h1>
					<p>L'indirizzo <span class="email">{{ $iscrizione->email }}</span> è in lista dal {{ $iscrizione->confermata_il?->timezone(config('app.timezone'))->format('d/m/Y') }}. Non devi fare altro.</p>
					@break

				@case('scaduta')
					<div class="segno neutro">Link scaduto</div>
					<h1>Questo link non è più valido.</h1>
					<p>Era stato chiesto il {{ $iscrizione->richiesta_il->timezone(config('app.timezone'))->format('d/m/Y') }} e vale {{ $iscrizione::GIORNI_DI_VALIDITA }} giorni.</p>
					<p>Se vuoi ancora iscriverti, basta rimettere l'indirizzo nel modulo in fondo al nostro sito: te ne arriva uno nuovo.</p>
					@break
			@endswitch

			<div class="riga">
				<strong style="color:#334155;">{{ $company }}</strong>
				@if($tenant?->pdfAddressLine()) · {{ $tenant->pdfAddressLine() }} @endif
				@if($phone) · <a href="tel:{{ preg_replace('/[^0-9+]/', '', $phone) }}">{{ $phone }}</a> @endif
			</div>
		</div>
	</div>
</body>
</html>
