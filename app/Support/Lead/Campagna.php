<?php

namespace App\Support\Lead;

/**
 * Da dove arriva davvero un lead del sito.
 *
 * I parametri di campagna ci sono sempre arrivati, ma finivano sepolti nella
 * query string di `information_requests.origin_url`, che e' un TEXT: nessuno
 * poteva contarli, filtrarli o metterli in colonna. Al 15/12/2026 erano 7
 * richieste su 24 con un `gclid` dentro, cioe' sette lead pagati di cui il
 * CRM non sapeva niente (RI-2026-0140, 0141, 0232, 0233, 0234, 0248, 0254).
 *
 * Qui dentro l'URL si legge una volta sola e diventa campi.
 *
 * Nota su Google: le campagne di alexcaffe.com oggi girano in solo
 * auto-tagging, quindi arriva `gclid`/`gbraid` e NON arrivano le utm_*. Il
 * click id dice "questo lead viene da Google Ads" ma non quale campagna:
 * per quello serve il suffisso URL finale impostato in Google Ads (vedi
 * docs/tracciamento-campagne.md). Finche' non c'e', `sorgente` vale
 * comunque "google" e `mezzo` "cpc", perche' un gclid non lo rilascia
 * nessun altro.
 */
class Campagna
{
    /** I parametri che identificano il click, per piattaforma. */
    private const CLICK_ID = [
        'gclid' => ['google', 'cpc'],
        'gbraid' => ['google', 'cpc'],
        'wbraid' => ['google', 'cpc'],
        'fbclid' => ['facebook', 'social'],
        'msclkid' => ['bing', 'cpc'],
        'ttclid' => ['tiktok', 'social'],
    ];

    public function __construct(
        public readonly ?string $sorgente = null,
        public readonly ?string $mezzo = null,
        public readonly ?string $campagna = null,
        public readonly ?string $contenuto = null,
        public readonly ?string $chiave = null,
        public readonly ?string $clickId = null,
    ) {}

    /**
     * Legge i parametri dal payload del sito e, per quello che manca,
     * dall'URL di provenienza.
     *
     * L'ordine non e' arbitrario: se il form manda i campi espliciti sono
     * piu' affidabili dell'URL, perche' il sito puo' conservarli per tutta
     * la sessione mentre l'`origin_url` e' solo l'ultima pagina vista — chi
     * arriva da un annuncio e poi naviga due pagine prima di compilare
     * perderebbe la campagna.
     *
     * @param  array<string, mixed>  $dati
     */
    public static function daPayload(array $dati, ?string $originUrl = null): self
    {
        $url = self::parametri($originUrl);

        $prendi = function (string $campo) use ($dati, $url): ?string {
            $valore = $dati[$campo] ?? $url[$campo] ?? null;

            return filled($valore) ? mb_substr(trim((string) $valore), 0, 255) : null;
        };

        $clickId = null;
        $sorgente = $prendi('utm_source');
        $mezzo = $prendi('utm_medium');

        foreach (self::CLICK_ID as $parametro => [$piattaforma, $canale]) {
            $valore = $dati[$parametro] ?? $url[$parametro] ?? null;

            if (blank($valore)) {
                continue;
            }

            $clickId = $parametro.':'.mb_substr(trim((string) $valore), 0, 240);
            $sorgente ??= $piattaforma;
            $mezzo ??= $canale;

            break;
        }

        return new self(
            sorgente: $sorgente,
            mezzo: $mezzo,
            campagna: $prendi('utm_campaign'),
            contenuto: $prendi('utm_content'),
            chiave: $prendi('utm_term'),
            clickId: $clickId,
        );
    }

    /**
     * @return array<string, string>
     */
    private static function parametri(?string $url): array
    {
        if (blank($url)) {
            return [];
        }

        parse_str((string) parse_url((string) $url, PHP_URL_QUERY), $parametri);

        return array_filter($parametri, 'is_string');
    }

    /** Vuota = il lead e' arrivato senza nessuna traccia di campagna. */
    public function vuota(): bool
    {
        return blank($this->sorgente) && blank($this->mezzo) && blank($this->campagna)
            && blank($this->contenuto) && blank($this->chiave) && blank($this->clickId);
    }

    /**
     * Le colonne di `information_requests`, pronte per il create/update.
     *
     * @return array<string, string|null>
     */
    public function colonne(): array
    {
        return [
            'utm_source' => $this->sorgente,
            'utm_medium' => $this->mezzo,
            'utm_campaign' => $this->campagna,
            'utm_content' => $this->contenuto,
            'utm_term' => $this->chiave,
            'click_id' => $this->clickId,
        ];
    }

    /**
     * Una riga sola da mettere in tabella: "Google Ads", "Google Ads —
     * marchio", "newsletter dicembre". Senza campagna si ferma al canale,
     * che e' l'unica cosa che sappiamo davvero.
     */
    public function etichetta(): ?string
    {
        if ($this->vuota()) {
            return null;
        }

        $canale = match (true) {
            $this->sorgente === 'google' && $this->mezzo === 'cpc' => 'Google Ads',
            $this->sorgente === 'google' => 'Google',
            $this->mezzo === 'cpc' => ucfirst((string) $this->sorgente).' Ads',
            $this->mezzo === 'email' => 'Email',
            $this->mezzo === 'social' => ucfirst((string) ($this->sorgente ?? 'social')),
            filled($this->sorgente) => ucfirst((string) $this->sorgente),
            default => ucfirst((string) $this->mezzo),
        };

        return filled($this->campagna) ? $canale.' — '.$this->campagna : $canale;
    }
}
