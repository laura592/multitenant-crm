<?php

use App\Http\Controllers\LeadIntakeController;
use App\Http\Controllers\NewsletterIntakeController;
use App\Http\Middleware\VerifyLeadSignature;
use Illuminate\Support\Facades\Route;

/*
| L'unica superficie API del CRM: l'intake dei lead da alexcaffe.com.
|
| Nessun Sanctum e nessun token utente — c'e' un solo chiamante, conosciuto,
| e una firma HMAC con segreto condiviso e' sufficiente. Il throttle e' un
| freno di sicurezza: un form pubblico e' pur sempre un form pubblico.
*/
Route::middleware([VerifyLeadSignature::class, 'throttle:30,1'])
    ->prefix('v1')
    ->group(function () {
        Route::post('lead', [LeadIntakeController::class, 'store'])->name('api.lead.store');
        // L'iscrizione alla newsletter dal footer: registra un consenso, non
        // crea una richiesta da lavorare (NewsletterIntakeController).
        Route::post('newsletter', [NewsletterIntakeController::class, 'store'])->name('api.newsletter.store');
    });

/*
| Il clic nella mail di conferma della newsletter (01/12/2026).
|
| Fuori dal gruppo firmato HMAC: qui non chiama il sito, chiama una persona
| dal suo programma di posta, e il segreto condiviso non ce l'ha. La
| protezione e' la firma di Laravel sull'URL (`signed`), che copre l'id
| dell'iscrizione e la scadenza: un indirizzo costruito a mano non passa.
|
| Sta in routes/api.php e non in web.php solo per non mischiarsi a lavori in
| corso in quel file: l'indirizzo diventa /api/newsletter/conferma/..., che
| in una mail si legge lo stesso.
*/
Route::get('newsletter/conferma/{iscrizione}', [NewsletterIntakeController::class, 'conferma'])
    ->middleware(['signed', 'throttle:60,1'])
    ->name('api.newsletter.conferma');
