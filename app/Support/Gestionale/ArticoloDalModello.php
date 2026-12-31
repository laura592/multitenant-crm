<?php

namespace App\Support\Gestionale;

use App\Models\Material;
use Illuminate\Support\Collection;

/**
 * Propone l'articolo Eureka a partire dal modello scritto a mano su una
 * macchina.
 *
 * Nasce il 31/12/2026 da Garni Erica: la macchina era stata inserita a mano
 * come "Franke A 300 w4 FM 2G 2L" senza articolo, e il rapportino non partiva
 * perche' Eureka pretende l'articolo per aprire la scheda lavoro. Il codice
 * giusto (A300, 19356) era a catalogo da sempre — mancava solo chi lo
 * collegasse. Al 31/12/2026 le macchine senza articolo ne' prodotto sono 88.
 *
 * PROPONE, non decide: il risultato finisce in un campo che si puo' sempre
 * cambiare, e una proposta sbagliata si vede perche' accanto c'e' la
 * descrizione dell'articolo. Per questo la soglia e' prudente: meglio nessuna
 * proposta che una da correggere, perche' un articolo sbagliato su Eureka
 * fattura la cosa sbagliata al cliente.
 */
class ArticoloDalModello
{
    /**
     * Parole che indicano una PRESTAZIONE, non un bene installato. Senza
     * questo filtro "Impianto Spina" pesca "1° RATA CONTRATTO ANNUO
     * MANUTENZIONE IMPIANTO" e "ISTALLAZIONE IMPIANTO ALLA SPINA", che su
     * Eureka sono righe di fattura, non macchine.
     */
    private const PAROLE_DI_SERVIZIO = [
        'RATA', 'CONTRATTO', 'SANIFICAZIONE', 'ISTALLAZIONE', 'INSTALLAZIONE',
        'MANUTENZIONE', 'NOLEGGIO', 'RIPARAZIONE', 'TRASPORTO', 'SOPRALLUOGO',
    ];

    /** Sotto questo punteggio non si propone niente. */
    private const SOGLIA = 50;

    /**
     * L'articolo piu' probabile per un modello scritto a mano, o null.
     */
    public static function per(?string $modello): ?Material
    {
        return static::conPunteggio($modello)['articolo'] ?? null;
    }

    /**
     * Come per(), ma restituisce anche quanto e' sicura la proposta: serve al
     * form per spiegare perche' sta proponendo quell'articolo.
     *
     * @return array{articolo: ?Material, punteggio: int, motivo: ?string}
     */
    public static function conPunteggio(?string $modello): array
    {
        $vuoto = ['articolo' => null, 'punteggio' => 0, 'motivo' => null];

        $modello = trim((string) $modello);

        if (mb_strlen($modello) < 3) {
            return $vuoto;
        }

        $sequenze = static::sequenze($modello);
        $parole = static::parole($modello);

        $migliore = $vuoto;
        $secondo = 0;
        $secondoArticolo = null;

        foreach (static::candidati() as $articolo) {
            $esito = static::valuta($articolo, $sequenze, $parole);

            if ($esito['punteggio'] > $migliore['punteggio']) {
                $secondo = $migliore['punteggio'];
                $secondoArticolo = $migliore['articolo'] ?? null;
                $migliore = $esito + ['articolo' => $articolo];
            } elseif ($esito['punteggio'] > $secondo) {
                $secondo = $esito['punteggio'];
                $secondoArticolo = $articolo;
            }
        }

        $articolo = $migliore['articolo'] ?? null;

        if (! $articolo instanceof Material || $migliore['punteggio'] < self::SOGLIA) {
            return $vuoto;
        }

        /*
         | Se il secondo classificato e' li' a un soffio, la proposta non e'
         | una risposta: e' un sorteggio. "MACCHINA CAFFE' DALLA CORTE DC-ONE"
         | somiglia quasi allo stesso modo a tutte le Dalla Corte a catalogo,
         | e la prima della lista era una EVO A/2 — marchio giusto, macchina
         | sbagliata. Meglio lasciare il campo vuoto e far scegliere.
         |
         | Non vale pero' quando uno dei due e' solo la versione generica
         | dell'altro: "IMPIANTO" e "IMPIANTO SPINA" arrivano a pari merito,
         | ma non sono due strade diverse — sono lo stesso ramo, e si prende
         | il piu' preciso.
         */
        if ($migliore['punteggio'] < 100
            && $secondo >= $migliore['punteggio'] * 0.9
            && ! static::unoContieneLaltro($articolo, $secondoArticolo)) {
            return $vuoto;
        }

        /*
         | Un modello di una parola sola ("Macchina") non basta a scegliere un
         | articolo che di parole ne ha due: diventava "MACCHINA LIOFILIZZATI".
         | Se il modello dice una cosa sola, l'articolo deve dire esattamente
         | quella: FORNO -> FORNO, LAVASTOVIGLIE -> LAVASTOVIGLIE.
         */
        $paroleArticolo = static::parole((string) $articolo->type);

        if (\count($parole) === 1 && array_diff($paroleArticolo, $parole) !== []) {
            return $vuoto;
        }

        return $migliore;
    }

    /**
     * @param  list<string>  $sequenze  parole consecutive del modello, unite
     * @param  list<string>  $parole
     * @return array{punteggio: int, motivo: ?string}
     */
    private static function valuta(Material $articolo, array $sequenze, array $parole): array
    {
        $codice = static::compatta((string) $articolo->code);
        $descrizione = (string) ($articolo->type ?? '');

        /*
         | 1. Il codice dell'articolo e' scritto nel modello.
         |
         | Si confronta per UGUAGLIANZA con le sequenze di parole del modello,
         | non per sottostringa: "A 300" vale A300 perche' sono due parole
         | consecutive, mentre il codice MAC non vale "MACCHINA", che e' una
         | parola sola piu' lunga. Il 31/12/2026, cercando per sottostringa,
         | "MACCHINA PER ESPRESSO" diventava un MACINADOSATORE.
         |
         | E vale solo per i codici che contengono una cifra, cioe' quelli che
         | identificano un modello preciso (A300, SPINA8VIE, E98UP2GR). I
         | codici di sole lettere sono etichette di famiglia (FRIGO, IMPIANTO,
         | MACIN): un "FRIGO LATTE" non e' il "FRIGO VETRINA" solo perche'
         | comincia per frigo, quindi quelli passano dal confronto 2.
         */
        $preciso = $codice !== '' && mb_strlen($codice) >= 4 && preg_match('/\d/', $codice);

        if ($preciso && in_array($codice, $sequenze, true)) {
            return [
                'punteggio' => 100 + mb_strlen($codice),
                'motivo' => "il modello contiene il codice {$articolo->code}",
            ];
        }

        /*
         | 2. Quanto si somigliano le due descrizioni.
         |
         | Conta sia quanto del modello si ritrova nell'articolo sia quanto
         | dell'articolo si ritrova nel modello: senza il secondo verso
         | "Impianto Vino" finiva sull'articolo "IMPIANTO" (che e' contenuto
         | per intero, ma dice meno) invece che su "IMPIANTO VINO".
         */
        $paroleArticolo = static::parole($descrizione);

        if ($paroleArticolo === []) {
            return ['punteggio' => 0, 'motivo' => null];
        }

        $comuni = array_intersect($parole, $paroleArticolo);

        if ($comuni === []) {
            return ['punteggio' => 0, 'motivo' => null];
        }

        $punteggio = (int) round(
            200 * \count($comuni) / (\count($parole) + \count($paroleArticolo))
        );

        return [
            'punteggio' => $punteggio,
            'motivo' => 'descrizione simile a: '.$descrizione,
        ];
    }

    /**
     * True se la descrizione di uno dei due articoli e' fatta delle stesse
     * parole dell'altro piu' eventualmente altre: "IMPIANTO" dentro
     * "IMPIANTO SPINA". Serve a non scambiare una gerarchia per un pareggio.
     */
    private static function unoContieneLaltro(?Material $a, ?Material $b): bool
    {
        if (! $a || ! $b) {
            return false;
        }

        $pa = static::parole((string) $a->type);
        $pb = static::parole((string) $b->type);

        return array_diff($pa, $pb) === [] || array_diff($pb, $pa) === [];
    }

    /**
     * Le parole del modello e ogni sequenza di parole consecutive, compattate:
     * "A 300 W4" da' A, 300, W4, A300, 300W4, A300W4. Serve a riconoscere un
     * codice scritto spaziato.
     *
     * @return list<string>
     */
    private static function sequenze(string $testo): array
    {
        $pezzi = preg_split('/[^A-Z0-9]+/', mb_strtoupper($testo), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $out = [];

        foreach (array_keys($pezzi) as $i) {
            $corrente = '';
            foreach (array_slice($pezzi, $i) as $pezzo) {
                $corrente .= $pezzo;
                $out[] = $corrente;
            }
        }

        return array_values(array_unique($out));
    }

    /**
     * Gli articoli che possono essere un bene installato: le macchine (quelle
     * con un codice di manutenzione) piu' impianti e casette, meno tutto cio'
     * che e' una prestazione.
     *
     * @return Collection<int, Material>
     */
    private static function candidati(): Collection
    {
        return once(fn () => Material::query()
            ->where('source', 'eureka')
            // I LIKE sono ancorati all'INIZIO della descrizione, non liberi:
            // "CASA DELL'ACQUA COMPLETA" e' una casetta, "GETTONIERA CASA
            // DELL'ACQUA" e' un pezzo di ricambio che le somiglia nel nome.
            // Cercando '%CASA DELL%' competevano alla pari, e la casetta
            // perdeva per ambiguita' contro la sua stessa gettoniera.
            ->where(fn ($q) => $q
                ->whereNotNull('maintenance_code')
                ->orWhere('type', 'like', 'IMPIANTO%')
                ->orWhere('type', 'like', 'CASETTA%')
                ->orWhere('type', 'like', 'CASA DELL%')
                ->orWhere('type', 'like', 'MACCHINA%')
                ->orWhere('type', 'like', 'MACINADOSATORE%')
                ->orWhere('type', 'like', 'ADDOLCITORE%')
                ->orWhere('type', 'like', 'LAVASTOVIGLIE%')
                ->orWhere('type', 'like', 'LAVABICCHIERI%')
                ->orWhere('type', 'like', 'FRIGO%')
                ->orWhere('type', 'like', 'FORNO%'))
            ->get()
            ->reject(fn (Material $m) => static::eUnaPrestazione((string) $m->type))
            ->values());
    }

    private static function eUnaPrestazione(string $descrizione): bool
    {
        $parole = static::parole($descrizione);

        foreach (self::PAROLE_DI_SERVIZIO as $vietata) {
            if (in_array($vietata, $parole, true)) {
                return true;
            }
        }

        return false;
    }

    /** Solo lettere e cifre, maiuscole, senza spazi: "A 300 w4" -> "A300W4". */
    private static function compatta(string $testo): string
    {
        return (string) preg_replace('/[^A-Z0-9]/', '', mb_strtoupper($testo));
    }

    /**
     * Le parole significative, maiuscole e senza punteggiatura. Scarta solo
     * quelle di una lettera: "24" e "2G" vanno tenute, perche' su un impianto
     * il numero di vie e' meta' dell'informazione.
     *
     * @return list<string>
     */
    private static function parole(string $testo): array
    {
        $pezzi = preg_split('/[^A-Z0-9]+/', mb_strtoupper($testo), -1, PREG_SPLIT_NO_EMPTY) ?: [];

        return array_values(array_unique(array_filter(
            $pezzi,
            fn (string $p) => mb_strlen($p) >= 2,
        )));
    }
}
