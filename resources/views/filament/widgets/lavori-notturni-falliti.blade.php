{{--
	Larghezze e colori inline come nella striscia del sync: le classi
	Tailwind che non compaiono nei file di Filament non finiscono nel CSS
	compilato, e qui una riga senza colore e' una riga che non si legge.
--}}
<x-filament-widgets::widget>
	<x-filament::section
		heading="Lavori automatici che non funzionano"
		{{-- La frase dipende da che cosa si e' rotto: un sync che manda
		     contatti fuori non rende vecchio niente di quello che si legge
		     qui, e dirlo lo stesso toglie credibilita' all'avviso. Vedi
		     SorveglianzaLavoriNotturni::avvertenza(). --}}
		:description="$avvertenza"
		icon="heroicon-o-exclamation-triangle"
		icon-color="danger"
	>
		<div style="display:flex;flex-direction:column;gap:12px;">
			@foreach ($guasti as $guasto)
				@php
					// copy() obbligatorio: startOfDay() modifica il Carbon su
					// cui gira, e senza copia la data mostrata qui sotto
					// diventerebbe la mezzanotte di quel giorno.
					$giorni = (int) $guasto['da']->copy()->startOfDay()->diffInDays(now()->startOfDay());
					$quando = match (true) {
						$giorni === 0 => 'da stanotte',
						$giorni === 1 => 'da ieri',
						default => "da {$giorni} giorni",
					};
				@endphp
				{{-- Bordo e sfondo in esadecimale e non con border-danger-500 /
				     bg-danger-50: quelle classi non compaiono nei file di
				     Filament, quindi non finiscono nel CSS compilato e il
				     riquadro resta bianco come tutti gli altri — cioe' non si
				     distingue piu'. Il rosso trasparente funziona sia sul
				     tema chiaro sia su quello scuro. --}}
				<div style="padding:10px 14px;border-left:4px solid #dc2626;border-radius:0 6px 6px 0;background:rgba(220,38,38,.08);">
					<div class="text-sm font-semibold text-danger-700 dark:text-danger-400">
						{{ $guasto['etichetta'] }} — non funziona {{ $quando }}
					</div>
					<div class="text-xs text-gray-600 dark:text-gray-400" style="margin-top:3px;">
						{{ $guasto['quanti'] === 1 ? 'un giro fallito' : $guasto['quanti'].' giri falliti' }},
						l'ultimo il {{ $guasto['ultimo']->timezone(config('app.timezone'))->format('d/m/Y \a\l\l\e H:i') }}
						· <code>{{ $guasto['comando'] }}</code>
						@if ($guasto['segnalato'])
							· segnalato per mail il {{ $guasto['segnalato']->timezone(config('app.timezone'))->format('d/m') }}
						@endif
					</div>
					@if (filled($guasto['motivo']))
						<pre class="text-xs" style="margin:8px 0 0;padding:8px 10px;background:#18181b;color:#e4e4e7;border-radius:4px;white-space:pre-wrap;word-break:break-word;">{{ $guasto['motivo'] }}</pre>
					@else
						<div class="text-xs text-gray-500" style="margin-top:6px;">
							Il comando non ha lasciato nessun messaggio: cercare in <code>storage/logs</code>.
						</div>
					@endif
				</div>
			@endforeach
		</div>
	</x-filament::section>
</x-filament-widgets::widget>
