<!DOCTYPE html>
<html lang="it">
<head>
    <meta charset="utf-8">
    <title>Firma del contratto {{ $nome }}</title>
    <style>
        body { font-family: DejaVu Sans, sans-serif; font-size: 10px; color: #1f2937; line-height: 1.5; }

        @include('pdf.partials.letterhead-styles')
        @include('pdf.partials.document-styles')

        h2 { font-size: 13px; color: #020F30; margin: 16px 0 4px; }
        .testo { margin: 0 0 6px; }
        .dati td { padding: 2px 0; vertical-align: top; }
        .dati td.l { width: 32%; color: #6b7280; }
        .firma-img { height: 70px; margin-top: 4px; }
        .firma-box { margin-top: 4px; padding: 6px 10px; border: 1px solid #d1d5db; width: 60%; }
        .prova { margin-top: 22px; padding: 8px 10px; font-size: 8px; color: #4b5563; background: #f3f4f6; }
        .prova td { padding: 1px 0; vertical-align: top; }
        .prova td.l { width: 26%; }
    </style>
</head>
<body>
    <x-pdf-letterhead :tenant="$tenant" />

    <table class="doc-meta">
        <tr>
            <td><span class="label">Firma del contratto</span><br><span class="value">{{ $nome }}</span></td>
            <td class="to-right"><span class="label">Firmato il</span> <span class="value">{{ $firmatoIl->format('d/m/Y') }}</span></td>
        </tr>
    </table>

    <p class="testo">
        Questa pagina chiude il contratto {{ $nome }} che la precede ed è parte integrante di esso.
        Il Cliente lo ha firmato con firma elettronica, tracciando la propria firma sullo schermo
        dalla pagina personale ricevuta via email.
    </p>

    <h2>Accettazione del contratto</h2>
    <table class="dati">
        <tr><td class="l">Luogo e data</td><td>{{ $luogo }}, {{ $firmatoIl->format('d/m/Y') }}</td></tr>
        <tr><td class="l">Ragione sociale</td><td>{{ $cliente?->company_name }}</td></tr>
        <tr><td class="l">Nome e cognome</td><td>{{ $firmatario }}</td></tr>
        <tr><td class="l">Canone annuo</td><td>€ {{ number_format((float) $canone, 2, ',', '.') }} IVA esclusa</td></tr>
    </table>
    <div class="firma-box"><img class="firma-img" src="{{ $firma }}" alt="Firma"></div>

    <h2>Approvazione specifica ai sensi degli artt. 1341 e 1342 c.c.</h2>
    <p class="testo">
        Il Cliente dichiara di approvare specificatamente le clausole elencate nel riquadro
        «Approvazione specifica ai sensi degli artt. 1341 e 1342 c.c.» del contratto che precede.
    </p>
    <div class="firma-box"><img class="firma-img" src="{{ $firmaClausole }}" alt="Firma per le clausole"></div>

    <table class="prova">
        <tr><td class="l">Firmato online il</td><td>{{ $firmatoIl->timezone(config('app.timezone'))->format('d/m/Y \a\l\l\e H:i:s') }}</td></tr>
        <tr><td class="l">Indirizzo IP</td><td>{{ $ip }}</td></tr>
        <tr><td class="l">Dispositivo</td><td>{{ $userAgent }}</td></tr>
        <tr><td class="l">Impronta del contratto</td><td>SHA-256 {{ $impronta }}<br>calcolata sulle pagine che precedono, prima della firma</td></tr>
    </table>
</body>
</html>
