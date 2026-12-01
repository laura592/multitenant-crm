<?php

namespace App\Support\Lavori;

use App\Models\LavoroNotturnoFallito;
use Carbon\Carbon as CarbonBase;
use Illuminate\Console\Events\ScheduledTaskFailed;
use Illuminate\Console\Events\ScheduledTaskFinished;
use Illuminate\Console\Events\ScheduledTaskStarting;
// Le date arrivano dai cast del model, che Larastan tipizza come Carbon di
// base e non come la sottoclasse di Illuminate: l'alias tiene la firma di
// guasti() onesta invece di dichiarare un tipo piu' stretto del vero.
use Illuminate\Console\Scheduling\Event as LavoroSchedulato;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Quando un lavoro automatico fallisce, qui resta scritto cosa, quando e
 * perche' (30/11/2026).
 *
 * Il 15 e il 16 novembre tredici giri notturni sono caduti uno dietro
 * l'altro — Eureka rispondeva 502 a tutto — e nessuno l'ha saputo per
 * giorni. Le tre ragioni, tutte e tre vere insieme:
 *
 *   1. non c'era nessun avviso: l'unica traccia era una riga ERROR nel log
 *      di giornata, e il cron scrive su /dev/null (vedi il crontab di
 *      deploy, "schedule:run >> /dev/null 2>&1");
 *   2. la striscia "Ultimi aggiornamenti da Eureka" guarda SOLO l'ultimo
 *      giro di ogni lavoro, quindi la notte dopo, andata bene, ha
 *      cancellato dalla pagina tutta la storia dei due giorni prima;
 *   3. gestionale:sync non poteva nemmeno risultare fallito (vedi
 *      SyncGestionaleData): usciva con 0 anche quando tutte e novemila le
 *      chiamate a Eureka erano fallite.
 *
 * Questa classe risolve la prima: si aggancia agli eventi dello scheduler,
 * quindi vede OGNI comando schedulato — non solo i nove di
 * Gestionale\DiarioEsecuzioni — e lo vede anche quando muore prima di
 * partire. E' il caso di un'opzione sbagliata ("The \"--dry-run\" option
 * does not exist"): Symfony rifiuta la riga durante il parsing, il comando
 * non arriva mai a CommandStarting e il diario di DiarioEsecuzioni non apre
 * nessuna riga da chiudere. Questo e' esattamente il modo in cui l'import
 * notturno dei rapportini e' morto ogni notte per otto giorni ad agosto.
 *
 * Il "perche'" si cattura dall'output del processo figlio, che altrimenti
 * finisce nel nulla: lo scheduler riporta solo "failed with exit code [1]",
 * che non si puo' mandare a nessuno.
 */
final class SorveglianzaLavoriNotturni
{
    /**
     * Come si chiama, per una persona, ogni lavoro schedulato: l'avviso deve
     * dire "i consensi marketing verso Brevo", non
     * "brevo:sincronizza-consensi --tenant='alex'".
     *
     * Un comando che non e' in elenco viene comunque registrato (il nome
     * artisan fa da etichetta): meglio un avviso brutto che nessun avviso,
     * ed e' quello che succede a un lavoro aggiunto allo scheduler e
     * dimenticato qui.
     *
     * @var array<string, string>
     */
    public const ETICHETTE = [
        'gestionale:sync' => 'Sync clienti, macchine e spostamenti',
        'eureka:apply-machine-billing-payer' => 'Chi paga le macchine',
        'eureka:import-service-reports' => 'Import rapportini da Eureka',
        'eureka:refresh-material-prices' => 'Prezzi dei materiali',
        'eureka:import-partite-aperte' => 'Partite aperte (scaduto clienti)',
        'eureka:import-fatture' => 'Import fatture',
        'eureka:import-kpi-contabili' => 'Fatturato e cash flow',
        'eureka:allinea-fatture-rapportini' => 'Fatture dei rapportini',
        'eureka:importi-fatturati' => 'Importi davvero fatturati',
        'eureka:sweep-materials-catalog' => 'Scansione catalogo materiali',
        'rapportini:allinea-schede' => 'Correzioni fatte su Eureka',
        'brevo:sincronizza-consensi' => 'Consensi marketing verso Brevo',
        'preventivi:scadi' => 'Preventivi scaduti',
        'deadlines:send-reminders' => 'Promemoria scadenze',
        'lavaggi:send-reminders' => 'Promemoria lavaggi',
        'queue:work' => 'Coda dei job (invii a Eureka, geocodifiche)',
    ];

    /**
     * I lavori che NON toccano quello che si legge a schermo: mandano roba
     * fuori — mail, contatti verso Brevo — e basta.
     *
     * Serve per non spaventare chi guarda la dashboard. L'avviso diceva
     * sempre "i dati che leggi qui sotto sono quelli dell'ultimo giro
     * riuscito", che per il sync di Brevo non vuol dire niente: non alimenta
     * nessun numero di quella pagina, e far dubitare dei dati buoni e' il
     * modo piu' veloce per far smettere di fidarsi dell'avviso (Laura,
     * 01/12/2026).
     *
     * Chi non e' in elenco si considera un lavoro che i dati li porta
     * dentro: un comando nuovo e dimenticato qui dara' l'avviso prudente,
     * non quello rassicurante.
     *
     * @var array<int, string>
     */
    public const SOLO_IN_USCITA = [
        'brevo:sincronizza-consensi',
        'deadlines:send-reminders',
        'lavaggi:send-reminders',
    ];

    /**
     * Quanto di un fallimento vale la pena tenere. Tre righe di messaggio
     * stanno in una mail; un import che stampa una tabella da quaranta righe
     * no, e quello che serve e' sempre in fondo.
     */
    private const MOTIVO_MAX = 600;

    /**
     * Dov'era arrivato il file di output quando il lavoro e' partito, per
     * mutexName del lavoro.
     *
     * Serve solo per i lavori che scrivono in append su un log condiviso
     * (eureka-import.log, brevo-sync.log): li' file_get_contents porterebbe
     * indietro mesi di storia invece dell'ultimo giro. Vive dentro il
     * processo di schedule:run, che dura il tempo di un minuto.
     *
     * @var array<string, int>
     */
    private static array $offset = [];

    public static function registra(): void
    {
        Event::listen(ScheduledTaskStarting::class, function (ScheduledTaskStarting $e) {
            $lavoro = $e->task;

            // Senza output catturato, di un fallimento resta solo il codice
            // di uscita. I lavori che hanno gia' un appendOutputTo (import
            // Eureka, Brevo, preventivi scaduti) lo tengono: si segna da dove
            // ricominciare a leggere. Gli altri scrivono su /dev/null, e qui
            // li si dirotta sul file temporaneo che Laravel usa per
            // storeOutput() — uno per lavoro, riscritto a ogni giro, quindi
            // non cresce.
            if ($lavoro->output === $lavoro->getDefaultOutput()) {
                $lavoro->storeOutput();

                return;
            }

            self::$offset[$lavoro->mutexName()] = is_file($lavoro->output)
                ? (int) filesize($lavoro->output)
                : 0;
        });

        Event::listen(ScheduledTaskFailed::class, function (ScheduledTaskFailed $e) {
            if (! self::tabellaPronta()) {
                return;
            }

            $comando = self::nomeComando($e->task);

            LavoroNotturnoFallito::create([
                'comando' => $comando,
                'riga' => Str::limit((string) $e->task->command, 1000, ''),
                'avvenuto_il' => now(),
                'exit_code' => $e->task->exitCode,
                'motivo' => self::motivo($e->task) ?? self::dallEccezione($e),
            ]);
        });

        // Il rientro: un lavoro che e' tornato a girare bene chiude i suoi
        // fallimenti aperti. E' quello che distingue "e' rotto" da "ha fatto
        // un buco": queue:work muore una volta al minuto del rilascio e
        // riparte subito, e per quello non si sveglia nessuno.
        Event::listen(ScheduledTaskFinished::class, function (ScheduledTaskFinished $e) {
            if ($e->task->exitCode !== 0 || ! self::tabellaPronta()) {
                return;
            }

            LavoroNotturnoFallito::where('comando', self::nomeComando($e->task))
                ->whereNull('rientrato_il')
                ->update(['rientrato_il' => now()]);
        });
    }

    /**
     * I lavori rotti adesso: hanno almeno un fallimento che nessun giro
     * riuscito ha ancora chiuso.
     *
     * E' quello che la dashboard mostra e l'avviso racconta. Un lavoro
     * rientrato da solo non compare: lo si legge nello storico della pagina
     * "Sync Eureka", non in cima alla giornata di qualcuno.
     *
     * @return array<int, array{comando: string, etichetta: string, da: CarbonBase, ultimo: CarbonBase, quanti: int, motivo: ?string, segnalato: ?CarbonBase}>
     */
    public static function guasti(): array
    {
        if (! self::tabellaPronta()) {
            return [];
        }

        $giri = LavoroNotturnoFallito::query()
            ->whereNull('rientrato_il')
            ->orderBy('avvenuto_il')
            ->get();

        $guasti = [];

        foreach ($giri as $giro) {
            $comando = $giro->comando;
            $precedente = $guasti[$comando] ?? null;

            $guasti[$comando] = [
                'comando' => $comando,
                'etichetta' => self::ETICHETTE[$comando] ?? $comando,
                'da' => $precedente['da'] ?? $giro->avvenuto_il,
                'ultimo' => $giro->avvenuto_il,
                'quanti' => ($precedente['quanti'] ?? 0) + 1,
                // Il motivo dell'ultimo giro, non del primo: se la causa e'
                // cambiata per strada (prima un 502, poi credenziali
                // rifiutate) quella attuale e' l'unica su cui si agisce.
                'motivo' => $giro->motivo ?? $precedente['motivo'] ?? null,
                'segnalato' => $giro->segnalato_il ?? $precedente['segnalato'] ?? null,
            ];
        }

        // Il guasto piu' vecchio in cima: "fallisce da due mesi" viene prima
        // di "e' caduto stanotte", perche' e' quello che e' stato ignorato.
        usort($guasti, fn (array $a, array $b) => $a['da'] <=> $b['da']);

        return $guasti;
    }

    /**
     * La frase sotto il titolo del riquadro, che cambia in base a che cosa
     * si e' rotto.
     *
     * Basta UN lavoro che porta dentro i dati perche' torni l'avviso
     * prudente: a quel punto qualcosa di quello che si legge e' vecchio
     * davvero, e dirlo conta piu' del rassicurare sul resto.
     *
     * @param  array<int, array<string, mixed>>  $guasti  da guasti()
     */
    public static function avvertenza(array $guasti): string
    {
        $tuttiInUscita = $guasti !== [] && collect($guasti)
            ->every(fn (array $g) => in_array($g['comando'] ?? '', self::SOLO_IN_USCITA, true));

        return $tuttiInUscita
            ? 'Mandano roba fuori dal programma — mail e contatti. Quello che leggi qui sotto è aggiornato: il guasto non tocca i dati.'
            : 'Finché sono rossi, i dati che leggi qui sotto sono quelli dell\'ultimo giro riuscito.';
    }

    /**
     * Il nome artisan nudo, che e' la chiave con cui un guasto si segue nel
     * tempo: la riga vera e' "'/usr/bin/php8.5' 'artisan'
     * brevo:sincronizza-consensi --tenant='alex'".
     */
    public static function nomeComando(LavoroSchedulato $lavoro): string
    {
        $riga = (string) $lavoro->command;

        if (preg_match("/'artisan'\s+(\S+)/", $riga, $trovato) === 1) {
            return trim($trovato[1], "'\"");
        }

        // Un CallbackEvent (Schedule::call()) non ha nessuna riga di comando:
        // resta la sua descrizione, o la firma che Laravel mostra a video.
        return Str::limit($lavoro->description ?? $lavoro->getSummaryForDisplay(), 110, '');
    }

    /** Le ultime righe utili di quello che il lavoro ha stampato prima di morire. */
    private static function motivo(LavoroSchedulato $lavoro): ?string
    {
        $file = $lavoro->output;

        if ($file === '' || ! is_file($file)) {
            return null;
        }

        $da = self::$offset[$lavoro->mutexName()] ?? 0;
        $testo = (string) file_get_contents($file, false, null, $da);

        // Via i colori ANSI e le barre di avanzamento: un import stampa
        // "1/1 [▓▓▓...] 100%" e righe di tabella, che in una mail occupano
        // tutto lo spazio senza dire niente.
        $righe = collect(preg_split('/\R/', $testo) ?: [])
            ->map(fn (string $riga) => trim(preg_replace('/\e\[[0-9;]*m/', '', $riga) ?? ''))
            ->reject(fn (string $riga) => $riga === ''
                || str_contains($riga, '▓')
                || str_contains($riga, '░')
                || (bool) preg_match('/^[+|\-\s=]+$/', $riga));

        if ($righe->isEmpty()) {
            return null;
        }

        // Le ultime, non le prime: l'errore che ha fermato il comando e' in
        // fondo, e sopra ci sono le righe del lavoro andato a buon fine.
        $coda = $righe->reverse()->take(6)->reverse()->implode("\n");

        return Str::limit($coda, self::MOTIVO_MAX);
    }

    /**
     * Il fallimento non viene dal comando ma dallo scheduler stesso (il
     * processo non e' nemmeno partito). Il messaggio di Laravel ("Scheduled
     * command [...] failed with exit code [1]") non aggiunge niente a quello
     * che sappiamo gia', quindi lo si tiene solo quando e' altro.
     */
    private static function dallEccezione(ScheduledTaskFailed $e): ?string
    {
        $messaggio = $e->exception->getMessage();

        return str_contains($messaggio, 'failed with exit code')
            ? null
            : Str::limit($messaggio, self::MOTIVO_MAX);
    }

    /** Prima della migrazione (il primo update.sh) lo scheduler non deve rompersi. */
    private static function tabellaPronta(): bool
    {
        return Schema::hasTable('lavori_notturni_falliti');
    }
}
