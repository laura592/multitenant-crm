<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Il link per lasciare la recensione su Google
    |--------------------------------------------------------------------------
    |
    | Si prende dal profilo dell'attivita' su Google, pulsante "Chiedi
    | recensioni": apre direttamente la finestra delle stelle, senza far
    | cercare la scheda. Se un domani cambia, si sovrascrive dal .env con
    | RECENSIONI_URL= e basta, senza toccare il codice.
    |
    */

    'url' => env('RECENSIONI_URL', 'https://g.page/r/CUSjMN4wiwndEBM/review'),

];
