<?php

namespace App\Support\Scaduto;

use App\Models\EurekaPartitaAperta;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Quanto deve davvero un'anagrafica, e di che cosa e' fatto.
 *
 * Le regole dello scaduto vivono QUI perche' fino al 30/11/2026 erano
 * riscritte in ogni schermata che le usa — l'elenco (ScadutoClienti), il
 * dettaglio cliente (DettaglioScaduto), il riquadro in testa
 * (ScadutoOverviewWidget) e il sollecito (SollecitiPagamento::partite) — e
 * avevano cominciato a dire cose diverse sullo stesso cliente:
 *
 *  - il dettaglio chiedeva data_scadenza NON NULL, quindi i riporti di
 *    apertura (che scadenza non hanno) uscivano dal conto: GLASWERKE SRL
 *    ha una sola partita aperta, il riporto del 01/01/2023 da 8.671,87, e
 *    la pagina scriveva in testa "Scaduto 0,00" con 8.671,87 nella tabella
 *    due centimetri sotto. Undici clienti cosi', per 27.187,43 nascosti;
 *  - sempre nel dettaglio, lo scaduto NON sottraeva le note di credito,
 *    mentre l'elenco si: TIZIANA SRL risultava da chiamare per 11.456,28
 *    quando ne doveva 1.923,20, con 9.533,08 di note di credito gia'
 *    emesse. Tre clienti cosi', per 11.455,42 chiesti di troppo.
 *
 * E' la pagina che si tiene aperta MENTRE SI TELEFONA: chi chiama e legge
 * un numero che la sua stessa schermata smentisce smette di chiedere, o
 * chiede la cifra sbagliata. Per questo la definizione sta in un posto
 * solo, in due forme che devono restare la stessa cosa:
 *
 *  - in SQL (le costanti e soloDaChiedere()) per l'elenco, che aggrega per
 *    anagrafica e deve ordinare e paginare lato database;
 *  - in PHP (per() e i metodi d'istanza) per il dettaglio e il riquadro,
 *    che hanno in mano le partite di una posizione sola.
 */
class PosizioneAperta
{
    /**
     * Partite senza numero di fattura: i riporti di apertura del vecchio
     * gestionale (a dare) e gli incassi che Eureka non ha abbinato a una
     * fattura precisa (ad avere). Sono due cose diverse e si distinguono
     * per il SEGNO, non per il numero che manca a entrambe.
     */
    public const SENZA_NUMERO = "(numero_fattura IS NULL OR numero_fattura = '')";

    /**
     * La data entro cui la partita andava pagata. Un riporto di apertura
     * non ha scadenza: vale la sua data, che e' il giorno in cui il saldo
     * e' stato riportato (01/01/2023), ed e' abbondantemente passata.
     *
     * Il COALESCE e' il cuore di tutto il meccanismo: toglierlo non fa
     * sparire un dato mancante, fa sparire un credito vero.
     */
    public const SCADENZA_EFFETTIVA = 'COALESCE(data_scadenza, data_fattura)';

    /** @param  Collection<int, EurekaPartitaAperta>  $partite */
    private function __construct(
        private readonly Collection $partite,
        private readonly Carbon $oggi,
    ) {}

    /**
     * Le partite di una posizione: tutte quelle di quell'anagrafica, senza
     * filtri a monte. Chi chiama deve vedere il partitario intero, e i
     * tagli li decidono i metodi qui sotto.
     *
     * @param  Collection<int, EurekaPartitaAperta>  $partite
     */
    public static function per(Collection $partite, ?Carbon $oggi = null): self
    {
        return new self($partite, $oggi ?: Carbon::today());
    }

    /**
     * La scadenza effettiva di una singola partita, in PHP: la gemella di
     * SCADENZA_EFFETTIVA. Se una delle due cambia va cambiata l'altra, ed
     * e' il motivo per cui stanno a due righe di distanza.
     */
    public static function scadenzaEffettiva(EurekaPartitaAperta $partita): ?CarbonInterface
    {
        return $partita->data_scadenza ?? $partita->data_fattura;
    }

    /**
     * Solo quello che si puo' chiedere al telefono: del DARE cio' che e'
     * gia' scaduto, dell'AVERE tutto.
     *
     * L'asimmetria e' voluta: una nota di credito abbassa quello che il
     * cliente deve a prescindere dalla sua data, mentre una fattura che
     * scade fra due settimane non si sollecita.
     */
    public static function soloDaChiedere(Builder $query, ?Carbon $oggi = null): Builder
    {
        $giorno = ($oggi ?: Carbon::today())->toDateString();

        return $query->where(fn (Builder $q) => $q
            ->where(fn (Builder $q) => $q
                ->where('saldo', '>', 0)
                ->whereRaw(self::SCADENZA_EFFETTIVA.' < ?', [$giorno]))
            ->orWhere('saldo', '<', 0));
    }

    /**
     * Il numero che si chiede al telefono: le fatture gia' scadute meno
     * tutto quello che e' ad avere. E' la stessa somma che l'elenco mostra
     * nella colonna "Scaduto", perche' e' letteralmente la stessa regola.
     */
    public function scaduto(): float
    {
        return $this->fattureScadute() + $this->noteDiCredito() + $this->incassiNonImputati();
    }

    /** Il lordo di cio' che e' scaduto, prima di togliere l'avere. */
    public function fattureScadute(): float
    {
        return $this->scadutoOltre(0);
    }

    /**
     * Il dare scaduto da piu' di N giorni, al lordo. Serve al riquadro in
     * testa, che tiene lordo e crediti separati di proposito: li' e' un
     * totale di cassa, nel dettaglio e' una telefonata.
     */
    public function scadutoOltre(int $giorni): float
    {
        $limite = $this->oggi->copy()->subDays($giorni);

        return $this->somma(fn (EurekaPartitaAperta $p) => (float) $p->saldo > 0
            && ($scadenza = self::scadenzaEffettiva($p)) !== null
            && $scadenza->lt($limite));
    }

    /** Fatture a debito che devono ancora scadere: non si sollecitano. */
    public function nonAncoraScaduto(): float
    {
        return $this->daIncassare() - $this->fattureScadute();
    }

    /** Tutto il dare, scaduto o no: quante partite aperte ci sono addosso. */
    public function daIncassare(): float
    {
        return $this->somma(fn (EurekaPartitaAperta $p) => (float) $p->saldo > 0);
    }

    /**
     * Le note di credito, negative. Si CHIUDONO compensandole con una
     * fattura: per questo non si sommano agli incassi non imputati, che si
     * chiudono in un altro modo — vedi incassiNonImputati().
     */
    public function noteDiCredito(): float
    {
        return $this->somma(fn (EurekaPartitaAperta $p) => (float) $p->saldo < 0 && filled($p->numero_fattura));
    }

    /**
     * Gli incassi che Eureka non ha abbinato a nessuna fattura, negativi.
     * Sono soldi GIA' ARRIVATI: si chiudono andando in Eureka ad abbinarli
     * alla loro fattura, non chiedendo niente al cliente. Chiamarli "note
     * di credito" — come faceva il sottotitolo del dettaglio fino al
     * 30/11/2026 — manda a cercare un documento che non esiste.
     */
    public function incassiNonImputati(): float
    {
        return $this->somma(fn (EurekaPartitaAperta $p) => (float) $p->saldo < 0 && blank($p->numero_fattura));
    }

    /** I riporti di apertura a debito: credito vero, senza un numero da citare. */
    public function riportiDiApertura(): float
    {
        return $this->somma(fn (EurekaPartitaAperta $p) => (float) $p->saldo > 0 && blank($p->numero_fattura));
    }

    /**
     * Il saldo del gestionale: TUTTE le partite aperte, riporti compresi e
     * avere gia' sottratto. E' il totale che la tabella del dettaglio
     * somma in fondo, quindi il sottotitolo deve poterlo nominare: due
     * numeri sulla stessa pagina che non si riconducono l'uno all'altro
     * sembrano un errore anche quando non lo sono.
     */
    public function saldo(): float
    {
        return $this->somma(fn () => true);
    }

    public function contaDaIncassare(): int
    {
        return $this->conta(fn (EurekaPartitaAperta $p) => (float) $p->saldo > 0);
    }

    public function contaNoteDiCredito(): int
    {
        return $this->conta(fn (EurekaPartitaAperta $p) => (float) $p->saldo < 0 && filled($p->numero_fattura));
    }

    public function contaIncassiNonImputati(): int
    {
        return $this->conta(fn (EurekaPartitaAperta $p) => (float) $p->saldo < 0 && blank($p->numero_fattura));
    }

    /** L'anno della fattura a debito piu' vecchia, per dire "dal 2023". */
    public function primoAnnoADebito(): ?int
    {
        $anno = $this->partite
            ->filter(fn (EurekaPartitaAperta $p) => (float) $p->saldo > 0)
            ->min('anno');

        return $anno ? (int) $anno : null;
    }

    /**
     * Se un importo c'e' davvero. Gli euro si confrontano al centesimo e
     * non con un === 0.0: i saldi arrivano dal database come decimal e
     * passano da piu' somme in virgola mobile, e una voce "€ 0,00" in
     * mezzo al sottotitolo e' esattamente il genere di dettaglio che fa
     * dubitare di tutti gli altri numeri della pagina.
     */
    public static function trascurabile(float $importo): bool
    {
        return abs($importo) < 0.005;
    }

    /** @param  callable(EurekaPartitaAperta): bool  $condizione */
    private function somma(callable $condizione): float
    {
        return (float) $this->partite->filter($condizione)->sum('saldo');
    }

    /** @param  callable(EurekaPartitaAperta): bool  $condizione */
    private function conta(callable $condizione): int
    {
        return $this->partite->filter($condizione)->count();
    }
}
