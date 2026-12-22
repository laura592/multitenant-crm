<?php

namespace App\Support;

use App\Models\Customer;
use App\Models\MachineUnit;
use App\Models\Material;

/**
 * Il nome della macchina del caffe' come lo si scrive a un cliente.
 *
 * Nel gestionale i modelli stanno in maiuscolo, con il prefisso del catalogo
 * e la configurazione attaccata: "MACCHINA PER CAFFE' FRANKE A600FM",
 * "MACCHINA PER CAFFE' SUPERAUTOMATICA FRANKE A800FM 2G". In un elenco di
 * magazzino serve tutto; in una frase come "da quando abbiamo installato la
 * vostra ..." serve marca e modello, e basta.
 *
 * La regola e' stretta di proposito: si nomina la macchina solo quando si e'
 * sicuri di che cosa sia, cioe' quando nella descrizione compare una marca
 * di macchine da caffe'. Alex installa anche macinadosatori, addolcitori,
 * frigo latte, impianti di spina e casette dell'acqua: "la vostra Impianto
 * Spina" non e' una frase che si manda a un cliente. Nel dubbio non si
 * nomina niente e chi chiama torna a scrivere "la macchina".
 */
class NomeMacchina
{
    /**
     * Le marche di macchine da caffe' che Alex installa. Chi non e' in
     * elenco non viene nominato: meglio una frase generica che una sbagliata
     * (aggiungere una marca qui e' il modo di farla comparire).
     *
     * @var array<int, string>
     */
    private const MARCHE = [
        'FRANKE', 'FAEMA', 'CIMBALI', 'RANCILIO', 'ASTORIA', 'SIMONELLI',
        'VICTORIA ARDUINO', 'SAN MARCO', 'WEGA', 'GAGGIA', 'SPAZIALE',
        'CARIMALI', 'SCHAERER', 'EVERSYS', 'BEZZERA', 'ELEKTRA', 'PAVONI',
        'DALLA CORTE', 'SANREMO', 'CONTI', 'EXPOBAR', 'JURA', 'WMF',
    ];

    /**
     * Quello che sta accanto alla macchina ma non e' la macchina. Il frigo
     * latte e il macinadosatore portano il nome della stessa marca, quindi
     * il filtro va fatto prima di guardare le marche.
     *
     * @var array<int, string>
     */
    private const ACCESSORI = [
        'FRIGO', 'RAFFREDDAMENTO', 'MACINADOSATORE', 'MACINACAFFE', 'MACINO',
        'ADDOLCITORE', 'DEPURATORE', 'OSMOSI', 'IMPIANTO', 'FILTRO', 'BOILER',
        'GHIACCIO', 'FABBRICATORE', 'TRITARIFIUTI', 'LAVASTOVIGLIE', 'CIALDE',
        'SCALDATAZZE', 'CASETTA', 'DISTRIBUTORE', 'CARBONATORE', 'SPINA',
    ];

    /**
     * Parole che stanno fra il catalogo e la marca e che al cliente non
     * dicono niente: "MACCHINA PER CAFFE' SUPERAUTOMATICA FRANKE A800" e'
     * una Franke A800.
     *
     * @var array<int, string>
     */
    private const GENERICHE = [
        'MACCHINA', 'MACCHINE', 'PER', 'DA', 'CAFFE', "CAFFE'", 'ESPRESSO',
        'SUPERAUTOMATICA', 'AUTOMATICA', 'SEMIAUTOMATICA', 'TRADIZIONALE',
        'PROFESSIONALE', 'SUPER', 'AUTOMATICO',
    ];

    /**
     * Sigle di configurazione: FM e CM sono i due tipi di macinacaffe', EC
     * l'elettronica, H1 e W4 gli allacci. Dove comincia la configurazione il
     * nome e' finito.
     *
     * @var array<int, string>
     */
    private const CONFIGURAZIONE = ['FM', 'CM', 'EC', 'ECS', 'CS', 'UP', 'H1', 'H2', 'W4', 'W5', 'NEW'];

    /**
     * Marca e modello come si scrivono in una mail ("Franke A600", "Faema
     * E98"), o null se non si capisce o non e' una macchina da caffe'.
     */
    public static function leggibile(?string $nome): ?string
    {
        $testo = mb_strtoupper(trim((string) preg_replace('/\s+/u', ' ', (string) $nome)));

        if ($testo === '') {
            return null;
        }

        foreach (self::ACCESSORI as $accessorio) {
            if (str_contains($testo, $accessorio)) {
                return null;
            }
        }

        $marca = null;

        foreach (self::MARCHE as $candidata) {
            if (str_contains($testo, $candidata)) {
                $marca = $candidata;

                break;
            }
        }

        if ($marca === null) {
            return null;
        }

        // Via quello che viene dopo un trattino o una parentesi: e' sempre
        // una precisazione da magazzino. E "A 600" diventa "A600", che e' la
        // stessa macchina scritta meglio.
        $testo = trim((string) preg_split('/[-(]/u', $testo)[0]);
        $testo = (string) preg_replace('/\b([A-Z])\s+(\d)/u', '$1$2', $testo);

        // Il modello e' la prima parola utile dopo la marca.
        $dopo = trim((string) mb_substr($testo, (int) mb_strpos($testo, $marca) + mb_strlen($marca)));
        $modello = null;

        foreach (explode(' ', $dopo) as $parola) {
            $parola = trim($parola, ' .,;:');

            if ($parola === '' || in_array($parola, self::GENERICHE, true)) {
                continue;
            }

            // Arrivati alla configurazione o al numero di gruppi il modello
            // non e' stato scritto: "FAEMA A 2 GRUPPI" resta "Faema".
            if (in_array($parola, self::CONFIGURAZIONE, true) || preg_match('/^\d+[GP]?$/u', $parola) === 1) {
                break;
            }

            $modello = self::sigla($parola);

            break;
        }

        $nomeMarca = mb_convert_case(mb_strtolower($marca), MB_CASE_TITLE);

        if ($modello === null) {
            return $nomeMarca;
        }

        // Una parola con dentro una cifra e' una sigla (A600, E98) e resta
        // maiuscola: "A600fm" si vede che l'ha scritto un computer.
        return $nomeMarca.' '.(preg_match('/\d/u', $modello) === 1
            ? $modello
            : mb_convert_case(mb_strtolower($modello), MB_CASE_TITLE));
    }

    /**
     * Una sigla con dentro un numero perde la configurazione attaccata:
     * "A600FM" -> "A600", "A600NEW" -> "A600".
     */
    private static function sigla(string $parola): string
    {
        foreach (self::CONFIGURAZIONE as $coda) {
            if (mb_strlen($parola) <= mb_strlen($coda) || ! str_ends_with($parola, $coda)) {
                continue;
            }

            $senza = mb_substr($parola, 0, -mb_strlen($coda));

            // Si taglia solo se quel che resta finisce con una cifra:
            // "A600FM" si', "EC" da sola no.
            if (preg_match('/\d$/u', $senza) === 1) {
                return $senza;
            }
        }

        return $parola;
    }

    /**
     * Come nominare le macchine di questo cliente dentro una frase.
     *
     * Una: "la vostra Franke A600". Due: "le vostre Franke A800 e A600" (la
     * marca non si ripete). Tre o piu': "le vostre macchine", perche'
     * elencarne cinque in mezzo a una frase non si legge. Nessuna
     * riconoscibile: null.
     */
    public static function perIlCliente(Customer $cliente): ?string
    {
        $nomi = MachineUnit::query()
            ->where('current_customer_id', $cliente->id)
            ->where('status', MachineUnit::STATUS_INSTALLATA)
            ->with('material')
            ->get()
            ->map(function (MachineUnit $m): ?string {
                // La descrizione dell'articolo Eureka e' la fonte buona: dice
                // sempre la marca ("MACCHINA PER CAFFE' FRANKE A600FM"),
                // mentre il nome scritto a mano sulla macchina a volte e'
                // solo la sigla ("A 600 FM CM"). instanceof e non ?->: la
                // relazione non porta il tipo e l'analisi statica non saprebbe
                // che un Material ha una descrizione.
                $materiale = $m->material;
                $descrizione = $materiale instanceof Material ? (string) $materiale->type : '';

                return self::leggibile($descrizione) ?? self::leggibile($m->model_name);
            })
            ->filter()
            ->unique()
            ->values()
            ->all();

        if (count($nomi) === 2) {
            $prima = explode(' ', (string) $nomi[0]);
            $seconda = explode(' ', (string) $nomi[1]);

            if (count($prima) > 1 && count($seconda) > 1 && $prima[0] === $seconda[0]) {
                $nomi[1] = implode(' ', array_slice($seconda, 1));
            }
        }

        return match (count($nomi)) {
            0 => null,
            1 => 'la vostra '.$nomi[0],
            2 => 'le vostre '.$nomi[0].' e '.$nomi[1],
            default => 'le vostre macchine',
        };
    }
}
