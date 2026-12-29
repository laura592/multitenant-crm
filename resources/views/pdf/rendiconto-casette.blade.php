{{-- Il rendiconto delle casette dell'acqua, come lo riceve il Comune.
     Una pagina per casetta, orizzontale: le colonne sono dodici.
     Le celle "del periodo" restano VUOTE quando la differenza non si puo'
     fare — vedi RendicontoCasettePdf, e il totale a -1.052.210 dei vecchi
     fogli di calcolo. --}}
<!DOCTYPE html>
<html lang="it">
<head>
    <meta charset="utf-8">
    <title>Rendiconto casette dell'acqua</title>
    <style>
        @page { margin: 12mm 10mm 14mm 10mm; }
        body { font-family: DejaVu Sans, sans-serif; font-size: 9px; color: #1f2937; line-height: 1.35; }

        @include('pdf.partials.letterhead-styles')
        @include('pdf.partials.document-styles')

        .casetta { page-break-after: always; }
        .casetta:last-child { page-break-after: auto; }

        h1 { font-size: 14pt; margin: 0 0 2px; color: #020F30; }
        .sotto { font-size: 9.5px; color: #4b5563; margin-bottom: 10px; }

        table.rend { width: 100%; border-collapse: collapse; margin-top: 4px; }
        table.rend thead th {
            background: #020F30; color: #fff; font-size: 8px; font-weight: bold;
            padding: 5px 4px; text-align: center; text-transform: uppercase; letter-spacing: .02em;
        }
        table.rend thead th.gruppo { background: #16264d; }
        table.rend td { border-bottom: .5px solid #e5e7eb; padding: 4px; vertical-align: top; }
        table.rend tr.pari td { background: #f8fafc; }
        .destra { text-align: right; }
        .centro { text-align: center; }
        .data { font-weight: bold; white-space: nowrap; }
        .vuoto { color: #cbd5e1; }
        .fatto { color: #047857; font-weight: bold; }
        .nota { font-size: 8px; color: #6b7280; font-style: italic; }

        /* I progressivi sono grigi, le differenze nere: il Comune fattura
           le seconde, e sulla carta si deve vedere a colpo d'occhio quali
           sono le due colonne che contano. */
        .progressivo { color: #6b7280; }
        .periodo { font-weight: bold; color: #020F30; }

        tr.mese td { background: #020F30; color: #fff; font-weight: bold; text-transform: uppercase;
                     font-size: 8px; letter-spacing: .08em; padding: 4px 6px; border: none; }
        tr.totali-mese td { border-top: 1px solid #8A8F9C; border-bottom: none; padding-top: 4px; font-weight: bold; }
        tr.totali-mese td.etichetta { text-transform: uppercase; font-size: 8px; letter-spacing: .04em; }
        tr.totali td { border-top: 1.5px solid #020F30; border-bottom: none; padding-top: 6px; font-weight: bold; }
        tr.totali td.etichetta { text-transform: uppercase; font-size: 8px; letter-spacing: .04em; }

        .legenda { margin-top: 10px; font-size: 8px; color: #6b7280; }
        .vuoto-elenco { padding: 14px; background: #fffbeb; border: 1px solid #fcd34d; }
    </style>
</head>
<body>

@forelse($casette as $c)
    @php
        $letture = $c['letture'];
        $u = $c['unita'];
        $num = fn (?float $v, int $dec = 2) => $v === null
            ? '<span class="vuoto">—</span>'
            : number_format($v, $dec, ',', '.');
    @endphp
    <div class="casetta">
        <x-pdf-letterhead :tenant="$tenant" />

        <h1>Gestione distributore acqua trattata</h1>
        <div class="sotto">
            @if($c['comune'])<strong>{{ $c['comune'] }}</strong> — @endif
            casetta {{ $c['casetta'] }}
            · {{ $letture->count() }} {{ $letture->count() === 1 ? 'passaggio' : 'passaggi' }}
            @if($letture->isNotEmpty())
                dal {{ $letture->first()->data->format('d/m/Y') }}
                al {{ $letture->last()->data->format('d/m/Y') }}
            @endif
        </div>

        <table class="rend">
            {{-- Testata su UNA riga sola. Con rowspan+colspan su due
                 livelli dompdf perde tutte le colonne tranne la prima: il
                 raggruppamento "Acqua / Incasso / Val. Vendite" si vede
                 bene a schermo e sparisce sulla carta, che e' l'unico
                 posto dove questo foglio vive. --}}
            <colgroup>
                <col style="width:9%"><col style="width:4.5%"><col style="width:4.5%"><col style="width:4.5%"><col style="width:4.5%">
                <col style="width:8%"><col style="width:8%"><col style="width:8%"><col style="width:8%">
                <col style="width:8%"><col style="width:8%"><col style="width:7%"><col style="width:9%">
            </colgroup>
            <thead>
                <tr>
                    <th>Data</th>
                    <th>Pulizia</th>
                    <th>Sanif.</th>
                    <th>CO₂</th>
                    <th>Filtro</th>
                    <th>Contatore<br>{{ $u }}</th>
                    <th>Erogato<br>del periodo</th>
                    <th>Incasso<br>totale</th>
                    <th>Incasso<br>del periodo</th>
                    <th>Val. Vendite<br>totale</th>
                    <th>Val. Vendite<br>del periodo</th>
                    <th>Scarto</th>
                    <th>Tecnico</th>
                </tr>
            </thead>
            <tbody>
                {{-- Un blocco per mese: il rendiconto va al Comune mese per
                     mese, e con tre o quattro passaggi mensili un totale solo
                     in fondo costringeva a rifare le somme a mano. --}}
                @foreach($c['mesi'] as $mese)
                    <tr class="mese">
                        <td colspan="13">{{ $mese['etichetta'] }}</td>
                    </tr>

                    @foreach($mese['letture'] as $i => $l)
                        <tr @class(['pari' => $i % 2 === 1])>
                            <td class="data">{{ $l->data->format('d/m/Y') }}</td>
                            <td class="centro">{!! $l->controllo_pulizia ? '<span class="fatto">✓</span>' : '<span class="vuoto">·</span>' !!}</td>
                            <td class="centro">{!! $l->sanificazione ? '<span class="fatto">✓</span>' : '<span class="vuoto">·</span>' !!}</td>
                            <td class="centro">{!! $l->ricarica_co2 ? '<span class="fatto">✓</span>' : '<span class="vuoto">·</span>' !!}</td>
                            <td class="centro">{!! $l->sostituzione_filtro ? '<span class="fatto">✓</span>' : '<span class="vuoto">·</span>' !!}</td>
                            <td class="destra progressivo">{!! $num($l->contatore_acqua === null ? null : (float) $l->contatore_acqua) !!}</td>
                            <td class="destra periodo">{!! $num($l->erogato()) !!}</td>
                            <td class="destra progressivo">{!! $num($l->incasso_totale === null ? null : (float) $l->incasso_totale) !!}</td>
                            <td class="destra periodo">{!! $num($l->incassoPeriodo()) !!}</td>
                            <td class="destra progressivo">{!! $num($l->valore_vendite === null ? null : (float) $l->valore_vendite) !!}</td>
                            <td class="destra periodo">{!! $num($l->vendutoPeriodo()) !!}</td>
                            <td class="destra">{!! $num($l->scarto()) !!}</td>
                            <td>{{ \App\Support\DisplayName::titleCase($l->rilevataDa?->name) ?: '—' }}</td>
                        </tr>
                        @if($l->note)
                            {{-- La nota su una riga sua: dentro la cella della data
                                 allargava la colonna e stringeva i numeri. --}}
                            <tr @class(['pari' => $i % 2 === 1])>
                                <td colspan="13" class="nota">{{ $l->data->format('d/m') }} — {{ $l->note }}</td>
                            </tr>
                        @endif
                    @endforeach

                    {{-- Si sommano SOLO le differenze: la somma di una colonna
                         di contatori progressivi e' un numero senza significato. --}}
                    <tr class="totali-mese">
                        {{-- I conteggi al posto delle spunte: al Comune serve
                             sapere quante volte e' stata fatta ogni cosa nel
                             mese, non ricontare i segni di spunta a mano. --}}
                        {{-- Senza l'anno: la fascia qui sopra lo dice gia', e
                             "Totale novembre 2026" mandava a capo l'etichetta. --}}
                        <td class="etichetta">Totale {{ mb_strtolower(\Illuminate\Support\Str::before($mese['etichetta'], ' ')) }}</td>
                        <td class="centro">{{ $mese['conteggi']['controllo_pulizia'] ?: '·' }}</td>
                        <td class="centro">{{ $mese['conteggi']['sanificazione'] ?: '·' }}</td>
                        <td class="centro">{{ $mese['conteggi']['ricarica_co2'] ?: '·' }}</td>
                        <td class="centro">{{ $mese['conteggi']['sostituzione_filtro'] ?: '·' }}</td>
                        <td></td>
                        <td class="destra periodo">{!! $num($mese['totali']['erogato']) !!}</td>
                        <td></td>
                        <td class="destra periodo">{!! $num($mese['totali']['incasso']) !!}</td>
                        <td></td>
                        <td class="destra periodo">{!! $num($mese['totali']['venduto']) !!}</td>
                        <td class="destra">{!! $num($mese['totali']['scarto']) !!}</td>
                        <td></td>
                    </tr>
                @endforeach

                {{-- Il totale generale solo se i mesi sono piu' d'uno: con un
                     mese solo ripeterebbe la riga qui sopra. --}}
                @if(count($c['mesi']) > 1)
                    <tr class="totali">
                        <td class="etichetta">Totale del periodo</td>
                        <td class="centro">{{ $c['conteggi']['controllo_pulizia'] ?: '·' }}</td>
                        <td class="centro">{{ $c['conteggi']['sanificazione'] ?: '·' }}</td>
                        <td class="centro">{{ $c['conteggi']['ricarica_co2'] ?: '·' }}</td>
                        <td class="centro">{{ $c['conteggi']['sostituzione_filtro'] ?: '·' }}</td>
                        <td></td>
                        <td class="destra periodo">{!! $num($c['totali']['erogato']) !!}</td>
                        <td></td>
                        <td class="destra periodo">{!! $num($c['totali']['incasso']) !!}</td>
                        <td></td>
                        <td class="destra periodo">{!! $num($c['totali']['venduto']) !!}</td>
                        <td class="destra">{!! $num($c['totali']['scarto']) !!}</td>
                        <td></td>
                    </tr>
                @endif
            </tbody>
        </table>

        <div class="legenda">
            Le colonne <strong>del periodo</strong> sono la differenza con la lettura precedente: sono quelle che fanno fede.
            Una casella vuota significa che la differenza non si può calcolare — prima lettura della casetta, o contatore non annotato —
            e non va letta come zero. Lo <strong>scarto</strong> è la differenza fra incasso e valore delle vendite del periodo.
            Stampato il {{ $stampatoIl->format('d/m/Y') }}.
        </div>
    </div>
@empty
    <x-pdf-letterhead :tenant="$tenant" />
    <h1>Rendiconto casette dell'acqua</h1>
    <div class="vuoto-elenco">Nessuna lettura da rendicontare con i filtri impostati a schermo.</div>
@endforelse

</body>
</html>
