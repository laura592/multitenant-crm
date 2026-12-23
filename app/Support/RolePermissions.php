<?php

namespace App\Support;

/**
 * Unica fonte dei permessi per i 5 ruoli applicativi (dipendente,
 * amministrazione, partner, admin, amministratore). Usata sia dal seeder di
 * produzione che dai test, cosi i due non rischiano di divergere
 * silenziosamente. Gestione Tenant e Ruoli resta riservata allo staff master
 * (is_super_admin), nessuno dei 5 ruoli le include (docs/architecture.md
 * §5.3).
 *
 * "amministrazione" (es. Cristina) e' un profilo ufficio/HR: vede e corregge
 * ore/ferie di tutti i dipendenti (deve compilarle per il commercialista) ma
 * non ha l'autorita' di approvazione ferie (resta solo a "admin"/staff
 * master) e non crea rapportini, solo li integra. Vedi
 * App\Filament\Concerns\ScopesToOwnUserUnlessResponsabile, che allarga la
 * visibilita' di time_entry/leave_request a questo ruolo senza equipararlo a
 * "responsabile" per le azioni di approvazione.
 *
 * "amministratore" (es. Alessandro Signorato) e' un admin pieno ma senza
 * poteri distruttivi: stesso perimetro di risorse di "admin" (vedi sotto),
 * ma senza delete/delete_any/force_delete/force_delete_any su nessuna -
 * puo' vedere/creare/modificare/ripristinare tutto ma mai eliminare
 * definitivamente ne' cestinare. Mantiene pero' l'autorita' di approvazione
 * ferie di "admin" (vedi LeaveRequestPolicy::approve()/updateAfterDecision(),
 * che riconoscono esplicitamente entrambi i ruoli - non e' automatico dai
 * permessi granulari). Nome scelto deliberatamente vicino a
 * "amministrazione" ma sono due ruoli distinti con perimetri molto diversi:
 * non confonderli in fase di assegnazione.
 */
class RolePermissions
{
    private const VIEW = ['view_any', 'view'];

    private const MANAGE = ['view_any', 'view', 'create', 'update', 'delete', 'delete_any', 'restore', 'restore_any'];

    // Solo per le risorse con soft delete dove "admin" deve poter anche
    // eliminare definitivamente (customer, quote, quote::group,
    // service::report, machine::unit) - la cancellazione permanente resta
    // riservata a questo ruolo e allo staff master, mai a dipendente/
    // amministrazione/partner.
    //
    // view_prices_service::report non nasce da Shield (non e' un'azione su
    // una Resource) ma da una regola dell'ufficio: i dipendenti non devono
    // MAI far uscire un rapportino con i prezzi, l'amministrazione sceglie
    // se stamparlo con o senza. Il PDF allegato alla mail non ha prezzi per
    // nessuno. Applicato da ServiceReportPolicy::viewPrices().
    //
    // send_email_service::report: il pulsante "Invia", che manda il rapportino
    // al cliente. Ce l'hanno tutti, tecnici compresi.
    //
    // send_email_completo_service::report e' quello che fa la differenza
    // (indicazione dell'ufficio, 04/09/2026). Chi NON ce l'ha manda una cosa
    // sola: la copia SENZA articoli, al cliente del luogo di intervento. Chi
    // ce l'ha sceglie fra tre copie — senza articoli, con articoli, con
    // articoli e prezzi — e puo' scrivere anche al pagante.
    //
    // Il tecnico fa firmare l'intervento, non l'elenco dei ricambi; e se paga
    // un altro (Dersut, Martellozzo...) al pagante ci parla l'ufficio.
    // Applicato da ServiceReportPolicy::sendEmail() e copieEmailConsentite().
    //
    // send_to_gestionale_service::report, stessa natura: non e' un'azione su
    // una Resource ma il pulsante "Invia a gestionale", che crea su Eureka un
    // documento non piu' cancellabile. Ai dipendenti e' tolto (indicazione
    // dell'ufficio, 04/09/2026): il tecnico compila il rapportino, a mandarlo
    // al gestionale ci pensa chi fattura. Applicato da
    // ServiceReportPolicy::sendToGestionale().
    //
    // Solo "amministrazione", piu' lo staff master che con is_super_admin
    // scavalca comunque ogni permesso (indicazione dell'ufficio, 03/09/2026;
    // il 02/09 l'aveva anche "admin", tolto perche' la scelta della copia
    // col listino e' di chi fattura, non di chiunque amministri il
    // pannello). "amministratore" e' il profilo titolare: vede i numeri
    // dalle pagine contabili e non ha bisogno di stampare listini sui
    // rapportini.
    private const FULL_MANAGE = [...self::MANAGE, 'force_delete', 'force_delete_any'];

    // Come MANAGE ma senza alcun potere di eliminazione.
    //
    // Lo usano "amministratore" (stesso perimetro di "admin" ma senza
    // delete/delete_any, ne' force_delete che in MANAGE non c'e' mai) e, dal
    // 03/09/2026 su indicazione dell'ufficio, anche "dipendente" e
    // "amministrazione": cancellare non e' una cosa che si fa dal campo o
    // dall'ufficio, si chiede a chi amministra. Chi sbaglia un rapportino lo
    // corregge, non lo fa sparire.
    private const MANAGE_NO_DELETE = ['view_any', 'view', 'create', 'update', 'restore', 'restore_any'];

    // Il perimetro di "amministrazione" sulle risorse operative: legge, crea
    // e corregge, ma non cancella e non ripristina. Distinto da
    // MANAGE_NO_DELETE, che il restore lo concede: rimettere in piedi un
    // record archiviato e' una decisione da admin, non da ufficio.
    private const UFFICIO = ['view_any', 'view', 'create', 'update'];

    public static function for(string $role): array
    {
        return match ($role) {
            'partner' => [
                ...self::expand('brand', self::VIEW),
                ...self::expand('category', self::VIEW),
                ...self::expand('product', self::VIEW),
                ...self::expand('product::family', self::VIEW),
                ...self::expand('customer', ['view_any', 'view', 'create', 'update']),
                ...self::expand('quote', ['view_any', 'view', 'create', 'update']),
                ...self::expand('quote::group', ['view_any', 'view', 'create', 'update']),
                ...self::expand('price::list', self::VIEW),
            ],
            'dipendente' => [
                ...self::expand('brand', self::VIEW),
                ...self::expand('category', self::VIEW),
                ...self::expand('product', self::VIEW),
                ...self::expand('product::family', self::VIEW),
                // Puo' censire un nuovo cliente incontrato sul campo, ma non
                // correggere/cancellare quelli esistenti (solo admin).
                ...self::expand('customer', ['view_any', 'view', 'create']),
                // I preventivi non sono di sua competenza: li vedono/gestiscono
                // solo partner e admin/staff master.
                ...self::expand('information::request', self::MANAGE_NO_DELETE),
                ...self::expand('service::report', self::MANAGE_NO_DELETE),
                // Manda il rapportino al cliente, ma solo la copia senza
                // articoli e solo al luogo di intervento: scegliere quale
                // copia allegare, e scrivere al pagante, sono dell'ufficio
                // (send_email_completo_service::report).
                'send_email_service::report',
                // Il giro programmato: il tecnico lo legge e lo spunta, non
                // lo prepara (a quello ci pensa l'ufficio). Niente create.
                ...self::expand('intervento::programmato', ['view_any', 'view', 'update']),
                ...self::expand('maintenance::schedule', self::MANAGE_NO_DELETE),
                ...self::expand('machine::unit', self::MANAGE_NO_DELETE),
                ...self::expand('lavaggio', self::MANAGE_NO_DELETE),
                // Le letture delle casette dell'acqua le fa lui, sul posto:
                // crea e corregge (un numero battuto male sul telefono si
                // sistema subito), cancellare no.
                ...self::expand('lettura::casetta', self::MANAGE_NO_DELETE),
                ...self::expand('material', self::VIEW),
                ...self::expand('material::order', self::MANAGE_NO_DELETE),
                ...self::expand('supplier', self::VIEW),
                ...self::expand('price::list', self::VIEW),
                // Vede solo le proprie ore/ferie (ScopesToOwnUserUnlessResponsabile).
                // Delete incluso: deve poter correggere da solo una
                // timbratura sbagliata (es. da "Recupera turni passati" su
                // un weekend) senza dover ogni volta passare da un admin -
                // resta comunque scoperto solo le proprie, mai quelle di
                // altri colleghi.
                ...self::expand('time::entry', ['view_any', 'view', 'create', 'update']),
                ...self::expand('leave::request', ['view_any', 'view', 'create', 'update']),
                'widget_TimbraWidget',
                'page_RiepilogoOre',
                'page_ClientiVicini',
                // Chi paga per chi: e' la lettura dei paganti delle
                // macchine, quindi la vede chi vede le macchine.
                'page_PagantiMacchine',
                'page_Agenda',
                'page_RichiesteSullaMappa',
                /*
                 * Dati a mano dal pannello e mai scritti qui (23/12/2026).
                 *
                 * `ruoli:sincronizza` ricostruisce i ruoli da questo file:
                 * quello che qui non c'e', il comando lo toglie. Il
                 * biglietto da visita, le partite fornitori e la lettura
                 * delle offerte caffe' erano stati concessi dal pannello e
                 * funzionavano da mesi — il primo giro di sincronizzazione
                 * li avrebbe spenti a Igor e ad Alessandro senza che
                 * nessuno avesse chiesto di toglierli. Scritti qui, il file
                 * dice la verita' e il comando non sorprende piu'.
                 */
                'page_BigliettoDaVisita',
                ...self::expand('offerta::caffe', ['view_any', 'view']),
            ],
            'amministrazione' => [
                // Profilo ufficio: la gestione amministrativa del personale,
                // l'integrazione dei rapportini e il lavoro quotidiano su
                // catalogo e macchine. Niente cancellazioni, mai.
                ...self::expand('customer', self::VIEW),
                // I preventivi li legge e basta (richiesta dell'ufficio,
                // 03/09/2026): servono a rispondere al telefono e a
                // controllare cosa e' stato promesso, non a rifarli — quelli
                // restano di chi li scrive.
                ...self::expand('quote', self::VIEW),
                // I contratti di assistenza li registra e li aggiorna
                // l'ufficio: la copia firmata arriva in amministrazione, ed
                // e' sempre l'ufficio che segna il canone come fatturato.
                // Niente cancellazioni, come per tutto il resto del profilo.
                ...self::expand('contratto::assistenza', self::UFFICIO),
                // Il listino in sola lettura basta per fare e mandare le
                // offerte caffe': i prezzi li cambia chi gestisce il catalogo.
                ...self::expand('prodotto::caffe', self::VIEW),
                ...self::expand('quote::group', self::VIEW),
                ...self::expand('service::report', self::UFFICIO),
                // Invio a Eureka: crea un documento che non si puo' piu'
                // cancellare, nemmeno in ambiente di test. Non e' un gesto
                // da campo (vedi la nota su send_to_gestionale piu' sotto).
                'send_to_gestionale_service::report',
                // L'invio al cliente e' un gesto verso l'esterno: parte a
                // nome dell'azienda e non si richiama indietro.
                'send_email_service::report',
                // Sceglie quale delle tre copie allegare (senza articoli,
                // con articoli, con articoli e prezzi) e puo' spedire anche
                // al pagante, non solo al luogo di intervento.
                'send_email_completo_service::report',
                // Stampa la copia con i prezzi quando serve: vedi la nota su
                // view_prices_service::report piu' sotto.
                'view_prices_service::report',
                // Vede/corregge ore e ferie di tutto il personale per passarle al
                // commercialista, ma niente azione di approvazione (resta a chi e'
                // "responsabile": admin/staff master).
                ...self::expand('time::entry', ['view_any', 'view', 'create', 'update']),
                ...self::expand('leave::request', ['view_any', 'view', 'create', 'update']),
                // Scadenzario e parco veicoli: gestione completa, non riguardano
                // gli interventi sul campo ma l'amministrazione (assicurazioni,
                // revisioni, rinnovi contratto).
                ...self::expand('deadline', self::MANAGE_NO_DELETE),
                ...self::expand('vehicle', self::MANAGE_NO_DELETE),
                // Catalogo, macchine installate e piani manutenzione: li
                // usa davvero (confermato dall'ufficio il 03/09/2026, dopo
                // che il diff di ruoli:sincronizza stava per toglierglieli —
                // un materiale nuovo era stato inserito il giorno prima).
                // Niente ordini materiali: quelli restano di chi compra.
                // Prepara il giro dei tecnici: e' il suo lavoro.
                ...self::expand('intervento::programmato', self::UFFICIO),
                // Il rendiconto delle casette lo manda al Comune l'ufficio:
                // deve poter correggere una lettura prima di stamparla.
                ...self::expand('lettura::casetta', self::UFFICIO),
                ...self::expand('machine::unit', self::UFFICIO),
                ...self::expand('maintenance::schedule', self::UFFICIO),
                ...self::expand('material', self::UFFICIO),
                'widget_TimbraWidget',
                'page_RiepilogoOre',
                // Chi paga per chi: e' la lettura dei paganti delle
                // macchine, quindi la vede chi vede le macchine.
                'page_PagantiMacchine',
                'page_Agenda',
                'page_RichiesteSullaMappa',
                // Chiedere una recensione e' tenere i rapporti con i
                // clienti: lo fa l'ufficio, non i tecnici.
                'page_Recensioni',
            ],
            'admin' => [
                ...self::expand('brand', self::MANAGE),
                ...self::expand('category', self::MANAGE),
                ...self::expand('product', self::MANAGE),
                ...self::expand('product::family', self::MANAGE),
                ...self::expand('customer', self::FULL_MANAGE),
                ...self::expand('quote', self::FULL_MANAGE),
                ...self::expand('contratto::assistenza', self::FULL_MANAGE),
                // Stampa la copia con i prezzi: vedi la nota su
                // view_prices_service::report in testa alla classe. La riga
                // era andata persa in una riscrittura del file, e
                // ruoli:sincronizza — che allinea al codice — l'ha
                // correttamente tolta anche dal database (04/09/2026).
                'view_prices_service::report',
                ...self::expand('quote::group', self::FULL_MANAGE),
                ...self::expand('information::request', self::MANAGE),
                ...self::expand('service::report', self::FULL_MANAGE),
                // Invio a Eureka: crea un documento che non si puo' piu'
                // cancellare, nemmeno in ambiente di test. Non e' un gesto
                // da campo (vedi la nota su send_to_gestionale piu' sotto).
                'send_to_gestionale_service::report',
                // L'invio al cliente e' un gesto verso l'esterno: parte a
                // nome dell'azienda e non si richiama indietro.
                'send_email_service::report',
                // Sceglie quale delle tre copie allegare (senza articoli,
                // con articoli, con articoli e prezzi) e puo' spedire anche
                // al pagante, non solo al luogo di intervento.
                'send_email_completo_service::report',
                ...self::expand('intervento::programmato', self::MANAGE),
                ...self::expand('maintenance::schedule', self::MANAGE),
                ...self::expand('deadline', self::MANAGE),
                ...self::expand('vehicle', self::MANAGE),
                ...self::expand('material', self::MANAGE),
                ...self::expand('material::order', self::MANAGE),
                ...self::expand('supplier', self::MANAGE),
                ...self::expand('price::list', self::MANAGE),
                ...self::expand('time::entry', self::MANAGE),
                ...self::expand('leave::request', self::MANAGE),
                ...self::expand('payment::method', self::MANAGE),
                // Listino caffe': chi lo legge fa anche le offerte caffe'
                // (OffertaCaffePolicy usa questo stesso permesso).
                ...self::expand('prodotto::caffe', self::MANAGE),
                ...self::expand('machine::unit', self::FULL_MANAGE),
                ...self::expand('lavaggio', self::MANAGE),
                ...self::expand('lettura::casetta', self::MANAGE),
                // Unico ruolo (oltre allo staff master is_super_admin) che puo'
                // creare/gestire utenti.
                ...self::expand('user', self::MANAGE),
                // Audit log (Epic 6): sola consultazione, nessun ruolo lo puo'
                // creare/modificare/cancellare dal pannello (e' generato in
                // automatico da spatie/laravel-activitylog). Riservato ad
                // admin + staff master, come da ticket 6.3.
                ...self::expand('audit::log', self::VIEW),
                'widget_TimbraWidget',
                'widget_CreaPreventivoWidget',
                'page_RiepilogoOre',
                'page_ClientiVicini',
                // Chi paga per chi: e' la lettura dei paganti delle
                // macchine, quindi la vede chi vede le macchine.
                'page_PagantiMacchine',
                'page_Agenda',
                'page_RichiesteSullaMappa',
                'page_NotificationSettings',
                'page_GestionaleSyncReview',
                // Le tre pagine contabili. Fino al 03/09/2026 non erano
                // permessi ma un cancello is_super_admin nel codice; dal
                // 04/09/2026 sono caselle come le altre, e l'ufficio le ha
                // volute su "admin" e su nessun altro ruolo. Chi ha
                // is_super_admin le vede comunque, per il Gate::before in
                // AppServiceProvider.
                'page_ScadutoClienti',
                'page_AnalisiContabili',
                'page_CashFlow',
                // I preventivi mandati e mai risposti. Non e' una pagina
                // contabile: e' l'elenco delle telefonate commerciali, e
                // percio' la vede anche "amministratore" (il titolare, che
                // quei preventivi li ha firmati lui).
                'page_PreventiviDaSollecitare',
                'page_Recensioni',
                // Vedi la nota sul ruolo "dipendente": concessi dal
                // pannello, mai scritti qui.
                'page_BigliettoDaVisita',
                'page_PartiteFornitori',
            ],
            // Specchio di "admin" sopra, risorsa per risorsa: stesso
            // perimetro, solo MANAGE_NO_DELETE al posto di MANAGE/FULL_MANAGE.
            'amministratore' => [
                ...self::expand('brand', self::MANAGE_NO_DELETE),
                ...self::expand('category', self::MANAGE_NO_DELETE),
                ...self::expand('product', self::MANAGE_NO_DELETE),
                ...self::expand('product::family', self::MANAGE_NO_DELETE),
                ...self::expand('customer', self::MANAGE_NO_DELETE),
                ...self::expand('quote', self::MANAGE_NO_DELETE),
                ...self::expand('contratto::assistenza', self::MANAGE_NO_DELETE),
                ...self::expand('quote::group', self::MANAGE_NO_DELETE),
                ...self::expand('information::request', self::MANAGE_NO_DELETE),
                ...self::expand('service::report', self::MANAGE_NO_DELETE),
                // Invio a Eureka: crea un documento che non si puo' piu'
                // cancellare, nemmeno in ambiente di test. Non e' un gesto
                // da campo (vedi la nota su send_to_gestionale piu' sotto).
                'send_to_gestionale_service::report',
                // L'invio al cliente e' un gesto verso l'esterno: parte a
                // nome dell'azienda e non si richiama indietro.
                'send_email_service::report',
                ...self::expand('intervento::programmato', self::MANAGE_NO_DELETE),
                ...self::expand('maintenance::schedule', self::MANAGE_NO_DELETE),
                ...self::expand('deadline', self::MANAGE_NO_DELETE),
                ...self::expand('vehicle', self::MANAGE_NO_DELETE),
                ...self::expand('material', self::MANAGE_NO_DELETE),
                ...self::expand('material::order', self::MANAGE_NO_DELETE),
                ...self::expand('supplier', self::MANAGE_NO_DELETE),
                ...self::expand('price::list', self::MANAGE_NO_DELETE),
                ...self::expand('time::entry', self::MANAGE_NO_DELETE),
                ...self::expand('leave::request', self::MANAGE_NO_DELETE),
                ...self::expand('payment::method', self::MANAGE_NO_DELETE),
                ...self::expand('prodotto::caffe', self::MANAGE_NO_DELETE),
                ...self::expand('machine::unit', self::MANAGE_NO_DELETE),
                ...self::expand('lavaggio', self::MANAGE_NO_DELETE),
                ...self::expand('lettura::casetta', self::MANAGE_NO_DELETE),
                ...self::expand('user', self::MANAGE_NO_DELETE),
                ...self::expand('audit::log', self::VIEW),
                'widget_TimbraWidget',
                'widget_CreaPreventivoWidget',
                'page_RiepilogoOre',
                'page_ClientiVicini',
                // Chi paga per chi: e' la lettura dei paganti delle
                // macchine, quindi la vede chi vede le macchine.
                'page_PagantiMacchine',
                'page_Agenda',
                'page_RichiesteSullaMappa',
                'page_NotificationSettings',
                'page_GestionaleSyncReview',
                'page_PreventiviDaSollecitare',
                'page_Recensioni',
                // Vedi la nota sul ruolo "dipendente".
                'page_BigliettoDaVisita',
            ],
            default => throw new \InvalidArgumentException("Ruolo sconosciuto: {$role}"),
        };
    }

    public static function roles(): array
    {
        return ['dipendente', 'amministrazione', 'partner', 'admin', 'amministratore'];
    }

    /**
     * Le sole risorse col soft delete: solo su queste "ripristina" ed
     * "elimina definitivamente" vogliono dire qualcosa. Sulle altre la
     * riga sparisce e basta, e concedere restore_brand accendeva un
     * permesso che nessuna azione del pannello legge mai.
     *
     * Tenuta in fase con MODELLI_COL_CESTINO in RoleResource, che nasconde
     * le stesse caselle nella schermata dei privilegi: se le due liste
     * divergono, ruoli:sincronizza riproporrebbe a ogni giro i permessi che
     * la schermata toglie.
     */
    private const COL_CESTINO = [
        'contratto::assistenza',
        'customer',
        'machine::unit',
        'quote',
        'quote::group',
        'service::report',
        'tenant',
    ];

    private const SOLO_COL_CESTINO = ['restore', 'restore_any', 'force_delete', 'force_delete_any'];

    private static function expand(string $resource, array $prefixes): array
    {
        if (! in_array($resource, self::COL_CESTINO, true)) {
            $prefixes = array_diff($prefixes, self::SOLO_COL_CESTINO);
        }

        return array_map(fn (string $prefix) => "{$prefix}_{$resource}", $prefixes);
    }
}
