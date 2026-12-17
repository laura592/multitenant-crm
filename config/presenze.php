<?php

return [

    /*
    | Ore di straordinario comprese nell'indennita' di trasferta.
    |
    | Dal 01/10/2026 e' zero: la trasferta non tocca lo straordinario. Chi va
    | in trasferta e sfora il contratto prende l'indennita' E lo straordinario,
    | dalla prima ora (Laura, 02/10/2026).
    |
    | Fino al 30/09/2026 valeva un'ora: la prima oltre il contratto la pagava
    | gia' la trasferta. I mesi chiusi vanno lasciati come sono stati pagati —
    | settembre 2026 era gia' in busta paga — e il conto non e' storicizzato,
    | si rifa' ogni volta dai cartellini. Senza la data di stacco, ristampare
    | settembre lo avrebbe ricalcolato con la regola nuova: 10 ore invece di 5.
    |
    | Per cambiare di nuovo la regola si sposta la data e si rinominano i due
    | valori, senza toccare il calcolo.
    */
    'trasferta_ore_incluse' => (float) env('PRESENZE_TRASFERTA_ORE_INCLUSE', 0),

    'trasferta_ore_incluse_prima' => (float) env('PRESENZE_TRASFERTA_ORE_INCLUSE_PRIMA', 1),

    'trasferta_regola_nuova_dal' => env('PRESENZE_TRASFERTA_REGOLA_NUOVA_DAL', '2026-10-01'),

    /*
    | Durata massima accettata per un singolo turno, in ore.
    |
    | Serve a intercettare l'errore di battitura piu' comune sull'inserimento
    | manuale: il campo data dell'uscita si compila da solo e basta non
    | accorgersi che e' rimasto il giorno dopo. E' successo due volte a
    | dicembre 2026 (02/12 e 15/12) e ha gonfiato il riepilogo di 48 ore di
    | straordinario mai lavorate, senza che niente lo segnalasse.
    |
    | Sopra questa soglia il form rifiuta il salvataggio. Non tocca le
    | timbrature chiuse dal widget, dove l'uscita la mette il sistema: li'
    | un turno lunghissimo e' una timbratura dimenticata aperta, e bloccarne
    | la chiusura peggiorerebbe le cose.
    */
    'ore_massime_turno' => (float) env('PRESENZE_ORE_MASSIME_TURNO', 14),

];
