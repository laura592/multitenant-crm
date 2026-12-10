@php
    use App\Support\DisplayName;

    // Stesso linguaggio visivo della pagina del preventivo (client/quote):
    // il cliente che ha gia' firmato un preventivo deve riconoscerla.
    $company = $tenant?->legal_name ?: ($tenant?->name ?: config('app.name'));
    $logoUrl = $tenant?->logo_path && file_exists(public_path('storage/'.$tenant->logo_path))
        ? asset('storage/'.$tenant->logo_path)
        : asset('img/logo.svg');
    $frankeLogo = file_exists(public_path('img/franke_partner_logo.png')) ? asset('img/franke_partner_logo.png') : null;
    $customerName = DisplayName::titleCase($cliente?->company_name) ?: DisplayName::titleCase($cliente?->full_name);
    $money = fn ($value) => '€ '.number_format((float) $value, 2, ',', '.');
    $firmato = ! $contratto->proposta();
    $due = count($tipi) > 1;
    $phone = $tenant?->client_contact_phone ?: $tenant?->phone;
    $telHref = $phone ? 'tel:'.preg_replace('/[^0-9+]/', '', $phone) : null;
    $tipoScelto = old('tipo', $due ? null : $tipi[0]['tipo']);
@endphp
<!DOCTYPE html>
<html lang="it">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <meta name="robots" content="noindex, nofollow">
    <title>Contratto di assistenza – {{ $company }}</title>
    <link rel="icon" href="{{ asset('img/favicon-cup.svg') }}">
    <style>
        :root { --navy: #020F30; --ink: #1f2937; --muted: #6b7280; --line: #e5e7eb; --soft: #f9fafb; --meta: #f0f4fa; --ok: #047857; }
        * { box-sizing: border-box; }
        html { -webkit-text-size-adjust: 100%; }
        body { margin: 0; background: #e9ecf1; color: var(--ink); font: 15px/1.5 "DejaVu Sans", ui-sans-serif, system-ui, -apple-system, "Segoe UI", Roboto, Helvetica, Arial, sans-serif; }
        .page { max-width: 820px; margin: 28px auto; background: #fff; padding: 36px 40px 28px; box-shadow: 0 1px 3px rgba(2, 15, 48, .08); }
        .letterhead { display: flex; justify-content: space-between; gap: 20px; border-bottom: 2px solid var(--navy); padding-bottom: 12px; margin-bottom: 18px; }
        .logos img { display: block; }
        .logos .alex { max-height: 64px; max-width: 190px; }
        .logos .franke { margin-top: 8px; max-height: 40px; max-width: 130px; }
        .company { text-align: right; }
        .company-name { font-size: 17px; font-weight: bold; color: var(--navy); }
        .company-details { color: var(--muted); font-size: 12px; line-height: 1.55; }
        .section-title { background: var(--navy); color: #fff; padding: 6px 12px; font-size: 12px; font-weight: bold; text-transform: uppercase; letter-spacing: .04em; margin: 22px 0 0; }
        .info-box { background: var(--soft); border: 1px solid var(--line); border-top: none; padding: 12px 14px; }
        .customer-name { font-weight: bold; color: var(--navy); }
        .passo { display: flex; align-items: center; gap: 10px; margin: 26px 0 10px; }
        .passo-n { flex: 0 0 auto; width: 24px; height: 24px; border-radius: 50%; background: var(--navy); color: #fff; font-size: 13px; font-weight: bold; display: flex; align-items: center; justify-content: center; }
        .passo-t { font-size: 13px; font-weight: bold; color: var(--navy); text-transform: uppercase; letter-spacing: .04em; }
        .passo-nota { font-size: 13px; color: #334155; margin: 0 0 12px; }

        .scelte { display: flex; flex-wrap: wrap; gap: 8px; }
        .scelta { flex: 1 1 240px; display: block; cursor: pointer; padding: 13px 14px; background: var(--soft); border: 1px solid var(--line); border-top: 3px solid var(--line); }
        .scelta input { position: absolute; opacity: 0; pointer-events: none; }
        .scelta:has(input:checked) { background: #fff; border-top-color: var(--ok); box-shadow: 0 0 0 1px var(--ok) inset; }
        .scelta:has(input:focus-visible) { outline: 2px solid var(--navy); outline-offset: 2px; }
        .scelta-nome { display: block; font-size: 15px; font-weight: bold; color: var(--navy); }
        .scelta-dett { display: block; font-size: 13px; color: #334155; margin-top: 2px; }
        .scelta-prezzo { display: block; font-size: 20px; font-weight: bold; color: var(--navy); margin-top: 6px; }
        .scelta-prezzo small { font-size: 12px; font-weight: normal; }
        .scelta a { display: inline-block; margin-top: 8px; font-size: 13px; color: var(--navy); }

        label.field { display: block; margin-top: 12px; font-size: 13px; font-weight: bold; color: #374151; }
        input[type=text] { display: block; width: 100%; margin-top: 5px; padding: 10px 12px; font: inherit; font-size: 16px; color: var(--ink); border: 1px solid #cbd5e1; background: #fff; border-radius: 0; }
        input:focus { outline: 2px solid var(--navy); outline-offset: -1px; }
        .due-campi { display: grid; grid-template-columns: 1fr 1fr; gap: 0 14px; }
        .sig-box { position: relative; margin-top: 5px; }
        .sig-box canvas { display: block; width: 100%; height: 170px; touch-action: none; border: 1px solid #cbd5e1; background: #fff; cursor: crosshair; }
        .sig-line { position: absolute; left: 28px; right: 28px; bottom: 40px; border-bottom: 1px solid #d1d5db; pointer-events: none; }
        .sig-hint { position: absolute; left: 0; right: 0; bottom: 16px; text-align: center; color: #9ca3af; font-size: 13px; pointer-events: none; }
        .sig-tools { text-align: right; font-size: 13px; margin-top: 3px; }
        .linklike { appearance: none; background: none; border: 0; padding: 0; font: inherit; color: var(--muted); text-decoration: underline; cursor: pointer; }
        .clausole { margin: 4px 0 0; font-size: 13px; color: #334155; }
        .consent { display: flex; gap: 10px; align-items: flex-start; margin-top: 16px; font-size: 14px; }
        .consent input { width: 18px; height: 18px; margin: 2px 0 0; flex: none; accent-color: var(--ok); }
        .btn { display: inline-block; padding: 12px 22px; font: inherit; font-size: 15px; font-weight: bold; border: 1px solid var(--ok); background: var(--ok); color: #fff; cursor: pointer; text-decoration: none; }
        .btn:hover { background: #065f46; }
        .btn[disabled] { opacity: .6; cursor: default; }
        .btn-navy { background: var(--navy); border-color: var(--navy); }
        .actions { margin-top: 18px; }
        .err { color: #b91c1c; font-size: 13px; margin-top: 5px; }
        .errori { margin-top: 14px; padding: 10px 14px; border-left: 3px solid #b91c1c; background: #fef2f2; font-size: 14px; color: #7f1d1d; }
        .note { margin-top: 14px; padding: 12px 14px; border: 1px solid #a7f3d0; border-left: 3px solid var(--ok); background: #ecfdf5; font-size: 14px; }
        .note strong { display: block; color: var(--navy); }
        .phone-line { margin-top: 22px; font-size: 14px; color: var(--muted); }
        .phone-line a { color: var(--navy); }
        .footer-note { margin-top: 26px; font-size: 11px; color: #9ca3af; text-align: center; }

        @media (max-width: 640px) {
            body { background: #fff; }
            .page { margin: 0; padding: 18px 14px 24px; box-shadow: none; }
            .letterhead { flex-direction: column; gap: 8px; }
            .company { text-align: left; }
            .company-details { display: none; }
            .logos { display: flex; align-items: center; justify-content: space-between; }
            .logos .alex { max-height: 50px; }
            .logos .franke { margin-top: 0; max-height: 30px; }
            .due-campi { grid-template-columns: 1fr; }
            .btn { width: 100%; text-align: center; }
        }
    </style>
</head>
<body>
<main class="page">
    <header class="letterhead">
        <div class="logos">
            <img class="alex" src="{{ $logoUrl }}" alt="{{ $company }}">
            @if($frankeLogo)
                <img class="franke" src="{{ $frankeLogo }}" alt="Franke Approved Partner">
            @endif
        </div>
        <div class="company">
            <div class="company-name">{{ $company }}</div>
            <div class="company-details">
                @if($tenant?->pdfAddressLine()){{ $tenant->pdfAddressLine() }}<br>@endif
                @if($tenant?->pdfFiscalLine()){{ $tenant->pdfFiscalLine() }}@endif
            </div>
        </div>
    </header>

    @if($customerName)
        <div class="section-title" style="margin-top:0;">Contratto di assistenza per</div>
        <div class="info-box">
            <div class="customer-name">{{ $customerName }}</div>
            @if($contratto->descrizione)<div>{{ $contratto->descrizione }}</div>@endif
        </div>
    @endif

    @if($firmato)
        <div class="note" role="status">
            <strong>{{ $appenaFirmato ? 'Grazie, il contratto è firmato.' : 'Questo contratto è già firmato.' }}</strong>
            @if($contratto->firmatoOnline())
                {{ $contratto->nome() }}, firmato da {{ $contratto->firma_nome }} il {{ $contratto->firmato_online_at->timezone(config('app.timezone'))->format('d/m/Y') }}.
                {{ $appenaFirmato ? 'Le abbiamo mandato la sua copia via email.' : '' }}
            @else
                Per qualsiasi modifica ci contatti.
            @endif
        </div>
        @if($contratto->firmato_pdf_path)
            <p class="actions"><a class="btn btn-navy" href="{{ route('client.contratto.firmato', ['token' => $token]) }}" target="_blank">Scarica il contratto firmato</a></p>
        @endif
    @else
        @if($errors->any())
            <div class="errori" role="alert">{{ $errors->first() }}</div>
        @endif

        <form method="POST" action="{{ route('client.contratto.firma', ['token' => $token]) }}" data-form novalidate>
            @csrf
            <input type="hidden" name="firma" value="">
            <input type="hidden" name="firma_clausole" value="">

            <div class="passo"><span class="passo-n">1</span><span class="passo-t">{{ $due ? 'Scelga il contratto' : 'Legga il contratto' }}</span></div>
            <p class="passo-nota">
                {{ $due ? 'Due formule per la stessa macchina: apra quella che le interessa, la legga e la scelga.' : 'Lo apra e lo legga prima di firmare.' }}
            </p>
            <div class="scelte">
                @foreach($tipi as $t)
                    <label class="scelta">
                        <input type="radio" name="tipo" value="{{ $t['tipo'] }}" @checked($tipoScelto === $t['tipo'])>
                        <span class="scelta-nome">{{ $t['nome'] }}</span>
                        <span class="scelta-dett">{{ (int) $t['percentuale'] }}% del valore di listino{{ $t['tipo'] === \App\Support\Assistenza\ContrattoAssistenza::EASY ? ', dal secondo anno' : '' }}</span>
                        <span class="scelta-prezzo">{{ $money($t['canone']) }} <small>+ IVA all'anno</small></span>
                        <a href="{{ route('client.contratto.pdf', ['token' => $token, 'tipo' => $t['tipo']]) }}" target="_blank" rel="noopener">Leggi il contratto (PDF)</a>
                    </label>
                @endforeach
            </div>
            <div class="err" data-err="tipo" hidden>Scelga quale contratto sottoscrive.</div>

            <div class="passo"><span class="passo-n">2</span><span class="passo-t">Chi firma</span></div>
            <div class="due-campi">
                <label class="field">Nome e cognome
                    <input type="text" name="firma_nome" value="{{ old('firma_nome') }}" autocomplete="name" maxlength="120">
                </label>
                <label class="field">Luogo
                    <input type="text" name="firma_luogo" value="{{ old('firma_luogo', $cliente?->city) }}" autocomplete="address-level2" maxlength="120">
                </label>
            </div>
            <div class="err" data-err="dati" hidden>Scriva nome, cognome e luogo.</div>

            <div class="passo"><span class="passo-n">3</span><span class="passo-t">Firma per accettazione</span></div>
            <div class="sig-box">
                <canvas data-firma="firma" aria-label="Riquadro per la firma di accettazione"></canvas>
                <div class="sig-line"></div>
                <div class="sig-hint">Firmi qui con il dito o con il mouse</div>
            </div>
            <div class="sig-tools"><button type="button" class="linklike" data-cancella="firma">Cancella</button></div>
            <div class="err" data-err="firma" hidden>Manca la firma.</div>

            <div class="passo"><span class="passo-n">4</span><span class="passo-t">Firma per le clausole</span></div>
            <p class="clausole">
                Approvazione specifica ai sensi degli artt. 1341 e 1342 c.c.: il Cliente approva specificatamente
                le clausole elencate nel riquadro omonimo, nell'ultima pagina del contratto scelto. Serve una
                seconda firma.
            </p>
            <div class="sig-box">
                <canvas data-firma="firma_clausole" aria-label="Riquadro per la firma delle clausole"></canvas>
                <div class="sig-line"></div>
                <div class="sig-hint">Firmi qui una seconda volta</div>
            </div>
            <div class="sig-tools"><button type="button" class="linklike" data-cancella="firma_clausole">Cancella</button></div>
            <div class="err" data-err="firma_clausole" hidden>Manca la seconda firma.</div>

            <label class="consent">
                <input type="checkbox" name="consenso" value="1" @checked(old('consenso'))>
                <span>Ho letto il contratto scelto e lo sottoscrivo alle condizioni indicate.</span>
            </label>
            <div class="err" data-err="consenso" hidden>Serve questa conferma per procedere.</div>

            <div class="actions"><button type="submit" class="btn">Firmo il contratto</button></div>
        </form>
    @endif

    @if($telHref)
        <p class="phone-line">Per informazioni: {{ $tenant?->client_contact_name ? $tenant->client_contact_name.' – ' : '' }}<a href="{{ $telHref }}">{{ $phone }}</a></p>
    @endif

    <p class="footer-note">Pagina riservata a {{ $customerName ?: 'lei' }}: non la inoltri.</p>
</main>

@unless($firmato)
<script>
(function () {
    // Una firma per riquadro: canvas alla risoluzione reale dello schermo,
    // pointer events per dito, penna e mouse insieme. Come nel preventivo.
    var firme = {};

    document.querySelectorAll('[data-firma]').forEach(function (canvas) {
        var nome = canvas.dataset.firma;
        var box = canvas.parentNode;
        var stato = { canvas: canvas, ctx: null, disegnata: false };
        var disegna = false, ultimo;
        firme[nome] = stato;

        function prepara() {
            if (stato.ctx) return;
            var ratio = Math.max(window.devicePixelRatio || 1, 1);
            var r = canvas.getBoundingClientRect();
            canvas.width = r.width * ratio;
            canvas.height = r.height * ratio;
            stato.ctx = canvas.getContext('2d');
            stato.ctx.scale(ratio, ratio);
            stato.ctx.lineWidth = 2.2;
            stato.ctx.lineCap = 'round';
            stato.ctx.lineJoin = 'round';
            stato.ctx.strokeStyle = stato.ctx.fillStyle = '#020F30';
        }
        function punto(e) {
            var r = canvas.getBoundingClientRect();
            return { x: e.clientX - r.left, y: e.clientY - r.top };
        }
        canvas.addEventListener('pointerdown', function (e) {
            prepara();
            e.preventDefault();
            canvas.setPointerCapture(e.pointerId);
            disegna = true;
            ultimo = punto(e);
            stato.ctx.beginPath();
            stato.ctx.arc(ultimo.x, ultimo.y, 1, 0, Math.PI * 2);
            stato.ctx.fill();
            stato.disegnata = true;
            box.querySelector('.sig-hint').style.display = 'none';
            document.querySelector('[data-err="' + nome + '"]').hidden = true;
        });
        canvas.addEventListener('pointermove', function (e) {
            if (!disegna) return;
            e.preventDefault();
            var p = punto(e);
            stato.ctx.beginPath();
            stato.ctx.moveTo(ultimo.x, ultimo.y);
            stato.ctx.lineTo(p.x, p.y);
            stato.ctx.stroke();
            ultimo = p;
        });
        ['pointerup', 'pointercancel', 'pointerleave'].forEach(function (ev) {
            canvas.addEventListener(ev, function () { disegna = false; });
        });
        document.querySelector('[data-cancella="' + nome + '"]').addEventListener('click', function () {
            if (stato.ctx) stato.ctx.clearRect(0, 0, canvas.width, canvas.height);
            stato.disegnata = false;
            box.querySelector('.sig-hint').style.display = '';
        });
    });

    var form = document.querySelector('[data-form]');
    form.addEventListener('submit', function (e) {
        var primoErrore = null;
        function controlla(chiave, ok) {
            var el = document.querySelector('[data-err="' + chiave + '"]');
            el.hidden = ok;
            if (!ok && !primoErrore) primoErrore = el;
        }
        controlla('tipo', !!form.querySelector('input[name="tipo"]:checked'));
        controlla('dati', form.firma_nome.value.trim() !== '' && form.firma_luogo.value.trim() !== '');
        controlla('firma', firme.firma.disegnata);
        controlla('firma_clausole', firme.firma_clausole.disegnata);
        controlla('consenso', form.consenso.checked);

        if (primoErrore) {
            e.preventDefault();
            primoErrore.scrollIntoView({ behavior: 'smooth', block: 'center' });
            return;
        }

        form.firma.value = firme.firma.canvas.toDataURL('image/png');
        form.firma_clausole.value = firme.firma_clausole.canvas.toDataURL('image/png');

        // Un solo invio: niente firme doppie da un doppio tocco.
        var btn = form.querySelector('button[type=submit]');
        setTimeout(function () { btn.disabled = true; btn.textContent = 'Invio…'; }, 0);
    });
})();
</script>
@endunless
</body>
</html>
