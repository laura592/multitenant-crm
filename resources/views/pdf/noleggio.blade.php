<!DOCTYPE html>
<html lang="it">
<head>
    <meta charset="utf-8">
    <title>Contratto di noleggio operativo — {{ $noleggio->customer?->company_name }}</title>
    <style>
        /* Impostazione dei contratti Alex (Full-Service, Easy-Service):
           testo con grazie, titoli neri in grassetto senza grazie con una
           riga sopra, nessun colore e nessun riquadro. Il PDF non deve
           sembrare una pagina web: deve sembrare un contratto. */
        body { font-family: "Times New Roman", Times, serif; font-size: 11.5px; color: #000; line-height: 1.5; }

        /* Intestazione dei contratti: vedi components/pdf-letterhead-contratto */
        .letterhead-contratto { width: 100%; margin-bottom: 18px; }
        .letterhead-contratto td { border: none; padding: 0; vertical-align: top; }
        .letterhead-contratto .logo { width: 200px; }
        .letterhead-contratto .alex-logo { display: block; max-height: 56px; max-width: 170px; }
        .letterhead-contratto .franke-logo { display: block; margin-top: 6px; max-height: 32px; max-width: 120px; }
        .letterhead-contratto .dati { text-align: right; font-size: 8.5px; line-height: 1.45; }
        .letterhead-contratto .dati .nome { font-weight: bold; font-size: 10px; }

        h1.titolo { font-family: Arial, Helvetica, sans-serif; font-size: 18px; margin: 20px 0 4px; }
        h2.sottotitolo { font-family: Arial, Helvetica, sans-serif; font-size: 13px; margin: 0 0 16px; line-height: 1.35; }
        h3.art {
            font-family: Arial, Helvetica, sans-serif; font-size: 13px;
            margin: 16px 0 6px; padding-top: 6px; border-top: 1px solid #000;
        }
        p { margin: 0 0 7px; text-align: justify; }
        ul { margin: 2px 0 7px 0; padding-left: 26px; }
        ul li { margin-bottom: 4px; }
        .dati { margin: 0 0 7px 14px; }
        /* Le firme non si spezzano a fine pagina. */
        .firme { page-break-inside: avoid; margin-top: 30px; width: 100%; }
        .firme td { padding-top: 30px; font-size: 9.5px; }
        .riga-firma { border-top: 1px solid #000; padding-top: 4px; width: 80%; }
        .piede { margin-top: 18px; font-size: 8.5px; color: #555; }
    </style>
</head>
<body>
    <x-pdf-letterhead-contratto :tenant="$tenant" />

    @php
        $azienda = $tenant?->legal_name ?: ($tenant?->name ?: config('app.name'));
        $forniture = $noleggio->forniture;
        $perGruppo = $forniture->groupBy('gruppo');
        $mesi = (int) $noleggio->mesi;
        $eur = fn ($v) => '€ '.number_format((float) $v, 2, ',', '.');
        // Le condizioni di pagamento si leggono dalle stesse etichette del
        // gestionale: una dicitura sola, cosi' non si discute su cosa si era
        // pattuito.
        $periodicita = \App\Models\Noleggio::periodicitaLabels()[$noleggio->periodicita_fatturazione] ?? 'mensile anticipata';
        // Le etichette dicono "anticipata" perche' il canone si paga prima
        // del periodo. A battuta no: si fattura quello che il contatore ha
        // contato, quindi l'etichetta resta nuda e l'art. 3 dice che e'
        // posticipata (Stalon, 12/10/2026 — il contratto diceva le due cose
        // opposte a due righe di distanza).
        if (filled($noleggio->prezzo_battuta)) {
            $periodicita = trim(str_replace('anticipata', '', $periodicita));
        }
        $modalita = \App\Models\Noleggio::modalitaPagamentoLabels()[$noleggio->modalita_pagamento] ?? 'bonifico bancario';
        $termini = \App\Models\Noleggio::terminiPagamentoLabels()[$noleggio->termini_pagamento] ?? '30 giorni data fattura';
        // Nel contratto vanno le QUANTITA', non i prezzi: il cliente deve
        // sapere cosa gli spetta, non come e' composto il nostro margine. Il
        // dettaglio economico resta nel CRM.
        // Le quantita' si scrivono intere, mai in frazioni: il calcolo interno
        // e' mensile e produce numeri come "4,33 pz" o "0,77 × 250 g", che su
        // un contratto non vogliono dire niente -- nessuno consegna un terzo
        // di spruzzino. In unita' vere — 52 spruzzini, 18 flaconi — il Cliente
        // legge un impegno che si puo' davvero onorare (Laura, 06/10/2026).
        //
        // Quando l'unita' e' una confezione con una pezzatura ("500 g",
        // "250 g") ci vuole il "per"; quando e' una misura o un pezzo, no.
        // Su un contratto piu' corto dell'anno -- un noleggio di stagione --
        // promettere "365 pastiglie all'anno" e' falso: il cliente la macchina
        // ce l'ha sei mesi. Le quantita' si riportano alla durata vera
        // (Laura, 09/10/2026).
        //
        // Quella salvata e' la quantita' di TUTTO IL NOLO (Laura, 01/12/2026).
        // Su un contratto fino a un anno si stampa com'e': e' esattamente
        // quello che il Cliente riceve, e non c'e' niente da arrotondare. Piu'
        // lungo si riporta ai dodici mesi, perche' "480 kg in cinque anni" si
        // legge peggio di "96 kg annui" e dice la stessa cosa.
        $mesiContratto = max(1, $mesi);
        $mesiFornitura = min(12, $mesiContratto);
        // Composta qui e non con un @if in mezzo alla frase: Blade non
        // compila una direttiva attaccata a una lettera ("contratto@else"),
        // e finisce stampata com'e'. Ci sono gia' cascato due volte.
        $periodoQuantita = $mesiFornitura < 12
            ? "complessivi per i {$mesiFornitura} mesi di contratto"
            : 'annui';

        $quantita = function ($r) use ($mesiContratto, $mesiFornitura) {
            // Entro l'anno il rapporto vale uno e la quantita' esce intatta:
            // i 2 kg di cioccolato scritti sul noleggio di due mesi di Musella
            // si stampano 2, non 1 come quando questo conto partiva da una
            // quota annua (Laura, 01/12/2026).
            $perIlPeriodo = (float) $r->quantita / $mesiContratto * $mesiFornitura;

            // Mai zero: una fornitura prevista ma minima si arrotonda per
            // eccesso all'unita', altrimenti il contratto la nega.
            $n = $perIlPeriodo > 0 ? max(1, (int) round($perIlPeriodo)) : 0;

            $unita = trim((string) $r->unita);
            $confezione = (bool) preg_match('/\d/', $unita);

            // "900 × 1 kg" si scrive "900 kg": il moltiplicatore serve solo
            // dove la confezione ha una pezzatura propria.
            if (preg_match('/^1\s+(.+)$/u', $unita, $m)) {
                $unita = $m[1];
                $confezione = false;
            }

            // "3 confezione" sul contratto di Musella: l'unita' si scrive al
            // singolare sull'articolo, e finche' la quantita' stampata era
            // quasi sempre uno non si notava (Laura, 01/12/2026). Solo le
            // parole conosciute: "kg", "pz" e le pezzature non si toccano, e
            // un plurale inventato su un'unita' scritta a mano sarebbe peggio
            // del singolare.
            $plurali = [
                'confezione' => 'confezioni',
                'flacone' => 'flaconi',
                'bottiglia' => 'bottiglie',
                'scatola' => 'scatole',
                'busta' => 'buste',
                'pacco' => 'pacchi',
                'cartone' => 'cartoni',
                'pastiglia' => 'pastiglie',
                'pezzo' => 'pezzi',
            ];

            if ($n > 1 && ! $confezione) {
                $unita = $plurali[mb_strtolower($unita)] ?? $unita;
            }

            return $r->voce.' '.number_format($n, 0, ',', '.').($confezione ? ' × ' : ' ').$unita;
        };

        // In un contratto A BATTUTA non si scrivono quantita', di niente: il
        // Cliente paga quello che eroga, e ogni chilo o flacone messo nero su
        // bianco diventa un impegno che il consumo smentisce -- in eccesso o
        // in difetto, e in tutti e due i casi si discute. Si dice QUALI
        // prodotti riceve, e basta (Laura, 10/11/2026).
        //
        // A canone le quantita' restano, perche' li' sono il presupposto del
        // prezzo: gli art. 3 e 6 ci costruiscono sopra il conguaglio delle
        // eccedenze, e senza non avrebbero piu' un riferimento. E' la stessa
        // ragione per cui quelle due clausole gia' si spengono a battuta.
        $soloNome = filled($noleggio->prezzo_battuta);

        // La frase si compone qui e non con un @if in mezzo alla riga: vedi
        // sopra, Blade non compila una direttiva attaccata a una lettera.
        $vociDelGruppo = function (string $gruppo, $righe) use ($quantita, $soloNome, $periodoQuantita): array {
            $etichetta = mb_strtolower(\App\Models\NoleggioFornitura::gruppiLabels()[$gruppo] ?? $gruppo);

            $coda = $soloNome
                ? ': '.$righe->pluck('voce')->filter()->implode('; ')
                : ', nei quantitativi '.$periodoQuantita.' di '.$righe->map($quantita)->implode('; ');

            return [$etichetta, $coda];
        };
    @endphp

    {{-- Il numero sul documento: e' cosi' che il contratto si richiama in
         una mail o al telefono, e lo stesso numero si cerca nel gestionale. --}}
    {{-- Il numero si compone nel PHP e non con un @if attaccato al titolo:
         Blade non compila una direttiva appiccicata a una lettera
         ("OPERATIVO@if"), compila solo l'@endif, e la vista va in errore di
         sintassi. Ci sono gia' cascato stamattina. --}}
    @php
        $titolo = 'CONTRATTO DI NOLEGGIO OPERATIVO'
            .(filled($noleggio->number) ? ' <span style="font-size:14px;">N. '.e($noleggio->number).'</span>' : '');
    @endphp
    <h1 class="titolo">{!! $titolo !!}</h1>
    <h2 class="sottotitolo">Fornitura in uso di attrezzatura professionale per la somministrazione di caffè,
        con assistenza tecnica e forniture di consumo comprese nel
        {{ filled($noleggio->prezzo_battuta) ? 'corrispettivo a erogazione' : 'canone' }}</h2>

    <p style="margin-top:14px;"><strong>Tra</strong></p>
    <div class="dati">
        {{ $azienda }}@if($tenant?->pdfAddressLine()), {{ $tenant->pdfAddressLine() }}@endif — di seguito «il Fornitore»<br><br>
    </div>
    <p><strong>e</strong></p>
    <div class="dati">
        {{ $noleggio->customer?->company_name ?: trim($noleggio->customer?->first_name.' '.$noleggio->customer?->last_name) }}@if($noleggio->customer?->street), {{ $noleggio->customer->street }}@endif@if($noleggio->customer?->postal_code), {{ $noleggio->customer->postal_code }} {{ $noleggio->customer->city }}@if(filled($noleggio->customer?->province)) ({{ $noleggio->customer->province }})@endif
        @endif@if($noleggio->customer?->vat_number)<br>P. IVA {{ $noleggio->customer->vat_number }}@endif — di seguito «il Cliente»
    </div>

    <h3 class="art">Art. 1 – Oggetto</h3>
    <p>Il Fornitore concede al Cliente, in noleggio operativo, l'attrezzatura di seguito indicata, unitamente
        all'assistenza tecnica e alle forniture di consumo previste dall'art. 5.</p>
    <div class="dati"><strong>{{ $noleggio->descrizione }}</strong>@if($noleggio->machineUnit)<br>Matricola {{ $noleggio->machineUnit->serial_number }}@endif</div>

    <h3 class="art">Art. 2 – Durata e decorrenza</h3>
    {{-- Con una data di fine il contratto la scrive, e la durata in mesi
         resta solo un conto interno: "4 mesi dal 01/12/2026" scadrebbe il
         31/03, due settimane dopo la chiusura dell'hotel (Stalon,
         12/10/2026). --}}
    @if($noleggio->data_fine)
        <p>Il contratto decorre dal <strong>{{ $noleggio->data_inizio?->format('d/m/Y') }}</strong>
            e scade il <strong>{{ $noleggio->data_fine->format('d/m/Y') }}</strong>, periodo di apertura
            dell'attività. Alla scadenza si intende concluso, salvo rinnovo concordato per iscritto
            fra le parti.</p>
    @else
        <p>Il contratto ha durata di <strong>{{ $mesi }} mesi</strong>
            @if($noleggio->data_inizio) con decorrenza dal {{ $noleggio->data_inizio->format('d/m/Y') }}@endif.
            Alla scadenza si intende concluso, salvo rinnovo concordato per iscritto fra le parti.</p>
    @endif
    @if($noleggio->consegna_dal && $noleggio->consegna_al)
        <p>L'installazione dell'attrezzatura è concordata <strong>tra il
            {{ $noleggio->consegna_dal->format('d/m/Y') }} e il {{ $noleggio->consegna_al->format('d/m/Y') }}</strong>,
            e lo smontaggio alla chiusura dell'attività.</p>
    @endif

    {{-- Due forme di corrispettivo: canone fisso, oppure prezzo a
         erogazione. La seconda serve alle attivita' stagionali, dove un
         canone fisso nei mesi vuoti e' il punto su cui si litiga
         (Laura, 09/10/2026). --}}
    @if (filled($noleggio->prezzo_battuta))
        <h3 class="art">Art. 3 – Corrispettivo a consumo</h3>
        <p>Il corrispettivo è stabilito in <strong>{{ $eur($noleggio->prezzo_battuta) }} per ogni erogazione</strong>,
            IVA esclusa, ed è comprensivo di quanto previsto dall'art. 5.</p>
        <p>Le erogazioni sono rilevate dal <strong>contatore dell'attrezzatura</strong>. La fatturazione è
            posticipata, con la periodicità indicata all'art. 4, sulle erogazioni effettive del periodo.</p>
        @if (filled($noleggio->minimo_mensile))
            <p>È convenuto un <strong>minimo di {{ $eur($noleggio->minimo_mensile) }} per ogni periodo di
                fatturazione</strong>: se le erogazioni del periodo valgono meno, è dovuto il minimo.</p>
        @endif
    @else
        <h3 class="art">Art. 3 – Canone</h3>
        <p>Il canone è stabilito in <strong>{{ $eur($noleggio->canone) }} al mese, IVA esclusa</strong>.</p>
        {{-- Niente totale su tutta la durata: il canone mensile e' il numero
             che il cliente deve valutare, la somma dei cinque anni spaventa e
             non aggiunge nulla a cio' che il contratto stabilisce. --}}
        <p>Il canone è comprensivo di quanto previsto dall'art. 5 e si intende dovuto per l'intera durata del
            contratto.</p>
        {{-- Il presupposto del canone sta qui, nell'articolo del canone, e non
             in fondo alle quantita': e' il punto in cui il cliente valuta la
             cifra, ed e' cio' che permette di rivederla se il servizio cambia
             davvero, invece di discuterne a memoria (Laura, 07/10/2026). --}}
        @if (filled($noleggio->base_consumo))
            <p>Il canone è determinato su un <strong>utilizzo stimato di {{ $noleggio->base_consumo }}</strong>.
                Alla fine di ogni anno di contratto il Fornitore rileva i consumi effettivi e procede al
                <strong>conguaglio</strong>: le quantità eccedenti quelle indicate all'art. 5 sono fatturate
                a consumo, e il canone dell'anno successivo è adeguato ai consumi rilevati.</p>
        @endif
    @endif

    {{-- Queste tre clausole parlavano di canone anche nei contratti a
         battuta, dove un canone non esiste: su un contratto stagionale
         "nessun altro costo o canone" e' esattamente il punto dell'accordo,
         e trovarsi scritto il contrario lo fa rimandare indietro (Stalon,
         12/10/2026). L'adeguamento ISTAT e il conguaglio annuale valgono
         inoltre solo dove c'e' un anno da adeguare: sotto i dodici mesi il
         contratto scade prima del primo anniversario. --}}
    @if ($mesi >= 12)
        {{-- Due rischi diversi, due clausole. L'ISTAT copre l'inflazione
             generale, che e' quella dei costi di struttura; il caffe' verde si
             muove su un mercato suo e un anno di FOI al 2% non basta se la
             materia prima fa +30%. Simmetrica in aumento e in diminuzione: una
             clausola che prevede solo aumenti si contesta piu' facilmente
             (Laura, 07/10/2026). --}}
        <p>A partire dal secondo anno, a ogni anniversario della decorrenza il corrispettivo è
            <strong>adeguato alla variazione dell'indice ISTAT</strong> dei prezzi al consumo per le famiglie di
            operai e impiegati (FOI, al netto dei tabacchi) rilevata nei dodici mesi precedenti.</p>
        <p>Indipendentemente dall'indice di cui sopra, la parte di corrispettivo relativa alle forniture di consumo
            indicate all'art. 5 è adeguata alle <strong>variazioni dei prezzi di listino</strong> dei prodotti
            compresi, <strong>in aumento e in diminuzione</strong>, comunicate con almeno trenta giorni di
            preavviso.</p>
    @endif

    <h3 class="art">Art. 4 – Fatturazione e pagamento</h3>
    <p>Il corrispettivo è fatturato con periodicità <strong>{{ $periodicita }}</strong> e pagato a mezzo
        <strong>{{ $modalita }}</strong> a <strong>{{ $termini }}</strong>, sulle coordinate indicate in fattura,
        e decorre dalla data indicata all'art. 2.</p>
    {{-- Gli interessi di mora valgono per legge anche senza scriverli: messi
         nero su bianco servono a non doverli spiegare la prima volta che si
         sollecita. --}}
    <p>In caso di ritardato pagamento decorrono gli interessi di mora nella misura prevista dal
        D.Lgs. 231/2002, fatto salvo il diritto del Fornitore di sospendere le forniture di consumo di cui
        all'art. 5 fino al saldo.</p>

    <h3 class="art">Art. 5 – Cosa è compreso nel {{ filled($noleggio->prezzo_battuta) ? 'corrispettivo' : 'canone' }}</h3>
    <ul>
        <li>La <strong>disponibilità dell'attrezzatura</strong> indicata all'art. 1 per tutta la durata del contratto.</li>
        @if (blank($noleggio->installazione_costo))
            <li>La <strong>consegna, l'installazione e l'allacciamento</strong> dell'attrezzatura.</li>
        @endif
        <li>L'<strong>assistenza tecnica full-service</strong>: manutenzioni programmate, interventi su chiamata,
            fornitura e sostituzione dei ricambi, manodopera e trasferte del personale tecnico, supporto telefonico.</li>
        @foreach ($perGruppo as $gruppo => $righe)
            @php([$etichettaGruppo, $codaGruppo] = $vociDelGruppo($gruppo, $righe))
            <li>La fornitura di <strong>{{ $etichettaGruppo }}</strong>{{ $codaGruppo }}.</li>
        @endforeach
        @if ($forniture->isEmpty())
            <li>Le forniture di consumo nei quantitativi concordati fra le parti.</li>
        @endif
    </ul>

    {{-- Il rimando all'art. 3 vale solo dove l'art. 3 l'utilizzo stimato lo
         scrive, cioe' nel contratto a canone: in quello a battuta si paga
         sulle erogazioni vere e il rimando resterebbe appeso. --}}
    @if (filled($noleggio->base_consumo) && blank($noleggio->prezzo_battuta))
        <p>I quantitativi sopra indicati sono determinati sull'utilizzo stimato indicato all'art. 3.</p>
    @endif

    <h3 class="art">Art. 6 – Cosa non è compreso</h3>
    <ul>
        {{-- Su un noleggio di stagione la macchina arriva e rientra: due
             viaggi col tecnico non si ammortizzano in cinque mesi di canone,
             e il contratto deve dire che si pagano a parte (Laura,
             09/10/2026). --}}
        @if (filled($noleggio->installazione_costo))
            <li>La <strong>consegna, l'installazione e il ritiro</strong> dell'attrezzatura, fatturati a parte
                in <strong>{{ $eur($noleggio->installazione_costo) }}</strong> una tantum, oltre IVA.</li>
        @endif
        @if (filled($noleggio->spostamento_costo))
            <li>Lo <strong>spostamento dell'attrezzatura da un locale all'altro della stessa sede</strong>,
                eseguito dal Fornitore e fatturato in
                <strong>{{ $eur($noleggio->spostamento_costo) }} per ogni spostamento</strong>, oltre IVA.</li>
        @endif
        {{-- Il piano d'appoggio e la pompa, detti per nome (Laura, 01/12/2026).
             "Predisposizioni" per chi fa il mestiere comprende il banco su cui
             la macchina va posata, ma il Cliente lo legge come i tre
             allacciamenti elencati: il tecnico arriva, non trova un appoggio e
             il viaggio e' buttato. La pompa e' il caso opposto -- un
             allacciamento che manca, a cui possiamo rimediare noi: va scritto
             che la mettiamo, e che si paga a parte, altrimenti davanti a un
             punto acqua senza pressione il Cliente la da' per compresa. --}}
        <li>Le <strong>predisposizioni</strong> necessarie all'installazione — punto acqua, scarico, alimentazione
            elettrica e il <strong>piano o supporto</strong> su cui collocare l'attrezzatura — che restano a
            carico del Cliente e devono essere realizzate prima dell'intervento.</li>
        <li>Il <strong>sistema di pompaggio</strong>, nel caso in cui il punto acqua non consenta l'allacciamento
            diretto dell'attrezzatura: il Fornitore può provvedere alla fornitura e all'installazione, che sono
            oggetto di <strong>preventivo a parte</strong> e non sono comprese nel
            {{ filled($noleggio->prezzo_battuta) ? 'corrispettivo' : 'canone' }}.</li>
        {{-- Solo a canone: pagando a erogazione le forniture crescono con le
             erogazioni per costruzione, e fatturare anche l'eccedenza
             contraddirebbe "0,50 comprensivo di tutto". --}}
        @if (blank($noleggio->prezzo_battuta))
            <li>I <strong>quantitativi di fornitura eccedenti</strong> quelli indicati all'art. 5, che sono
                fatturati a consumo con il conguaglio annuale di cui all'art. 3.</li>
        @endif
        <li>Il <strong>latte</strong> e gli altri ingredienti non espressamente elencati all'art. 5.</li>
        {{-- Detto per nome: "ingredienti" non copre un bicchiere, e dare per
             scontato che i consumabili siano compresi e' esattamente il
             genere di equivoco che si scopre alla prima consegna. --}}
        @if (! $perGruppo->has(\App\Models\NoleggioFornitura::GRUPPO_CONSUMABILI))
            <li>I <strong>consumabili</strong> — bicchieri, palette, zucchero e simili — che restano a carico
                del Cliente.</li>
        @endif
        {{-- I danneggiamenti stanno nell'elenco accanto alla negligenza: senza,
             una macchina rotta per una botta o un allagamento cadeva fuori da
             tutte le voci e il full-service se la prendeva in carico come se
             fosse un guasto (Laura, 10/11/2026). --}}
        <li>Le riparazioni rese necessarie da <strong>uso improprio, negligenza, danneggiamenti anche
            accidentali, manomissioni</strong> o interventi eseguiti da personale non autorizzato dal
            Fornitore.</li>
        <li>I <strong>consumi di energia elettrica e acqua</strong> e gli oneri di legge.</li>
    </ul>

    <h3 class="art">Art. 7 – Proprietà e restituzione</h3>
    <p>L'attrezzatura resta di <strong>esclusiva proprietà del Fornitore</strong> per tutta la durata del contratto.
        Il Cliente non può cederla, darla in uso a terzi, spostarla in altra sede né sottoporla a modifiche senza
        autorizzazione scritta.@if (filled($noleggio->spostamento_costo)) Fanno eccezione gli
        spostamenti all'interno della sede del Cliente, da un locale all'altro, che sono eseguiti dal
        Fornitore e fatturati come previsto all'art. 6.@endif Alla scadenza l'attrezzatura va restituita nello stato in cui è stata consegnata,
        salvo il normale deperimento d'uso.</p>

    <h3 class="art">Art. 8 – Obblighi del Cliente</h3>
    <p>Il Cliente si impegna a utilizzare l'attrezzatura secondo le istruzioni ricevute, a eseguire le operazioni
        quotidiane di pulizia previste dal costruttore, a segnalare tempestivamente malfunzionamenti e a consentire
        l'accesso al personale tecnico per gli interventi previsti.</p>

    <h3 class="art">Art. 9 – Recesso anticipato</h3>
    @if (filled($noleggio->prezzo_battuta))
        {{-- A erogazione non ci sono canoni residui da pretendere: si paga
             quello che il contatore ha contato fino al ritiro. --}}
        <p>In caso di recesso del Cliente prima della scadenza restano dovute le erogazioni rilevate fino alla
            restituzione dell'attrezzatura, oltre al corrispettivo di consegna e ritiro di cui all'art. 6, salvo
            diverso accordo scritto fra le parti.</p>
    @else
        <p>In caso di recesso del Cliente prima della scadenza restano dovuti i canoni residui, salvo diverso accordo
            scritto fra le parti.</p>
    @endif

    <h3 class="art">Art. 10 – Legge applicabile e foro competente</h3>
    {{-- Foro indicato per nome e non "quello della sede del Fornitore": una
         clausola che si legge senza dover sapere dove ha sede chi la scrive. --}}
    <p>Il presente contratto è regolato dalla legge italiana. Per ogni controversia che dovesse insorgere in
        relazione al presente contratto è competente in via esclusiva il <strong>Foro di Venezia</strong>.</p>

    {{-- Le note del noleggio NON si stampano: sono appunti interni — costo
         d'acquisto, sconto fornitore ipotizzato, "bozza di studio" — e sul
         contratto del cliente non ci devono finire. Si leggono nella scheda
         del CRM. --}}

    <table class="firme" style="width:100%;">
        <tr>
            <td style="padding-top:22px;"><div class="riga-firma">Il Fornitore — {{ $azienda }}</div></td>
            <td style="width:8%;"></td>
            <td style="padding-top:22px;"><div class="riga-firma">Il Cliente, per accettazione</div></td>
        </tr>
    </table>


</body>
</html>
