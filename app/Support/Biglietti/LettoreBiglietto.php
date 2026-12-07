<?php

namespace App\Support\Biglietti;

use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Process;

/**
 * Legge un biglietto da visita fotografato e ne tira fuori i recapiti.
 *
 * Due strade, nell'ordine (Laura, 07/12/2026: "userei dei metodi gratis"):
 *
 *   1. Il QR, se c'e'. Molti biglietti ne portano uno con dentro una vCard:
 *      li' non si riconosce niente, si legge, e il dato e' esatto. Provarlo
 *      per primo costa un decimo di secondo e salta tutto il resto.
 *   2. Altrimenti tesseract, l'OCR libero installato sul server.
 *
 * NON si prova a indovinare quale riga sia l'azienda e quale la persona.
 * L'OCR da' righe di testo, non significato: email, telefoni, sito e partita
 * IVA si pescano per forma e vengono bene anche da un testo letto male --
 * una chiocciola e' una chiocciola -- ma "Pasticceria Bellavista" e
 * "Chiara Venturini" sono due righe indistinguibili per una macchina che non
 * capisce cosa legge. Quelle si restituiscono in `righe` e le sceglie chi
 * guarda il biglietto, con un tocco.
 *
 * Tutto gira sul nostro server: un biglietto da visita e' un dato personale
 * e non ha motivo di uscire di casa.
 */
class LettoreBiglietto
{
    /**
     * Oltre questa, l'immagine si rimpicciolisce. 1400 non e' un numero a
     * caso: la binarizzazione gira in PHP pixel per pixel e costa in
     * proporzione all'area, e sul biglietto di prova a 1400 legge quanto a
     * 1800 impiegando un terzo del tempo.
     */
    private const LATO_MASSIMO = 1400;

    /**
     * Le soglie di bianco e nero da provare, piu' il grigio senza soglia.
     *
     * Non ce n'e' una giusta per tutti i biglietti: su una scritta dorata
     * lucida su fondo crema la soglia che funziona e' 105, su un biglietto
     * stampato in nero su bianco basta il grigio. Si provano tutte e vince
     * quella che tira fuori piu' recapiti -- che e' una cosa che si puo'
     * contare, a differenza di "si legge meglio".
     */
    private const SOGLIE = [null, 95, 105, 115];

    /** Un OCR che non finisce in questo tempo non finira' comunque. */
    private const SECONDI_MASSIMI = 25;

    /**
     * @return array{
     *     fonte: string,
     *     emails: array<int, string>,
     *     telefoni: array<int, string>,
     *     sito: ?string,
     *     partita_iva: ?string,
     *     cap: ?string,
     *     citta: ?string,
     *     provincia: ?string,
     *     righe: array<int, string>,
     *     azienda: ?string,
     *     referente: ?string,
     *     ruolo: ?string,
     *     testo: string
     * }
     */
    public function leggi(string $percorso): array
    {
        if ($qr = $this->daQr($percorso)) {
            return $qr;
        }

        $testo = $this->ocr($percorso);

        return $this->daTesto($testo, 'ocr');
    }

    /**
     * Gli stessi recapiti, ma da un testo gia' riconosciuto da qualcun altro.
     *
     * Serve per il testo incollato dal telefono: iPhone e Mac leggono i
     * biglietti molto meglio di tesseract -- su quello della Pasticceria
     * Milady, oro lucido su crema, prendono tutte e tre le email e il
     * cellulare giusto, dove tesseract sbagliava una cifra. Se il
     * riconoscimento l'ha gia' fatto il telefono, qui resta solo da
     * riconoscere la FORMA dei recapiti, che e' la parte che viene bene.
     *
     * @return array<string, mixed>
     */
    public function leggiTesto(string $testo): array
    {
        return $this->daTesto($testo, 'testo');
    }

    /**
     * Il QR del biglietto, se contiene una vCard.
     *
     * @return array<string, mixed>|null
     */
    private function daQr(string $percorso): ?array
    {
        $uscita = $this->esegui(['zbarimg', '--quiet', '--raw', $percorso]);

        if (blank($uscita) || ! Str::contains($uscita, 'BEGIN:VCARD')) {
            return null;
        }

        $dati = $this->daTesto($uscita, 'qr');
        $dati['righe'] = $this->righeVCard($uscita);

        // Nella vCard non c'e' niente da indovinare: ORG e' l'azienda, FN la
        // persona, TITLE il ruolo. Sono campi, non righe di testo.
        foreach (['azienda' => 'ORG', 'referente' => 'FN', 'ruolo' => 'TITLE'] as $campo => $etichetta) {
            $dati[$campo] = $this->campoVCard($uscita, $etichetta) ?? $dati[$campo];
        }

        // L'indirizzo della vCard e' gia' spezzato nei suoi pezzi: prenderlo
        // da li' e' esatto, mentre cercarlo nel testo lo indovina. Vale solo
        // quando il campo c'e' davvero.
        foreach ($this->indirizzoVCard($uscita) as $campo => $valore) {
            if (filled($valore)) {
                $dati[$campo] = $valore;
            }
        }

        return $dati;
    }

    /** Un campo della vCard, per nome. */
    private function campoVCard(string $vcard, string $etichetta): ?string
    {
        foreach (preg_split('/\R/', $vcard) ?: [] as $riga) {
            if (preg_match('/^'.$etichetta.'[^:]*:(.+)$/i', trim($riga), $m)) {
                return trim(str_replace(';', ' ', $m[1])) ?: null;
            }
        }

        return null;
    }

    /**
     * L'indirizzo scritto in una vCard.
     *
     * ADR ha sette pezzi separati da punto e virgola, sempre nello stesso
     * ordine: casella postale, secondo indirizzo, via, citta', provincia,
     * CAP, nazione. Si leggono per posizione, non si cercano.
     *
     * @return array{cap: ?string, citta: ?string, provincia: ?string}
     */
    private function indirizzoVCard(string $vcard): array
    {
        foreach (preg_split('/\R/', $vcard) ?: [] as $riga) {
            if (! preg_match('/^ADR[^:]*:(.*)$/i', trim($riga), $m)) {
                continue;
            }

            $pezzi = explode(';', $m[1]);

            return [
                'citta' => trim($pezzi[3] ?? '') ?: null,
                'provincia' => mb_strtoupper(trim($pezzi[4] ?? '')) ?: null,
                'cap' => trim($pezzi[5] ?? '') ?: null,
            ];
        }

        return ['cap' => null, 'citta' => null, 'provincia' => null];
    }

    /**
     * I nomi scritti in una vCard, da proporre per azienda e persona.
     *
     * @return array<int, string>
     */
    private function righeVCard(string $vcard): array
    {
        $righe = [];

        foreach (preg_split('/\R/', $vcard) ?: [] as $riga) {
            // FN e' il nome per esteso, ORG l'organizzazione, TITLE il ruolo:
            // sono gia' i tre campi che l'OCR non sa distinguere.
            if (preg_match('/^(FN|ORG|TITLE)[^:]*:(.+)$/i', trim($riga), $m)) {
                $valore = trim(str_replace(';', ' ', $m[2]));
                if (filled($valore)) {
                    $righe[] = $valore;
                }
            }
        }

        return array_values(array_unique($righe));
    }

    /**
     * Il testo del biglietto, scegliendo da solo come prepararlo.
     *
     * Una foto di biglietto puo' essere qualunque cosa: nero su bianco,
     * oro lucido su crema, chiaro su fondo scuro. Non esiste una
     * preparazione che vada bene per tutte, quindi se ne provano alcune e
     * si tiene quella che produce piu' recapiti riconoscibili.
     *
     * Il primo biglietto vero -- oro in rilievo su fondo crema -- con la
     * sola conversione in grigio dava zero: nessuna email, nessun numero.
     * Con la soglia giusta esce tutto (Laura, 07/12/2026: "fa schifo").
     */
    private function ocr(string $percorso): string
    {
        $base = $this->preparaImmagine($percorso);

        if (! $base) {
            return $this->esegui(['tesseract', $percorso, '-', '-l', 'ita+eng']);
        }

        $migliore = '';
        $punteggio = -1;

        foreach (self::SOGLIE as $soglia) {
            $file = $this->scrivi($base, $soglia);

            if ($file === null) {
                continue;
            }

            try {
                // `-` manda il risultato sullo standard output invece che su
                // file. ita+eng perche' sui biglietti convivono "Responsabile
                // acquisti" e "Sales Manager", e con una lingua sola la
                // seconda si storpia.
                $testo = $this->esegui(['tesseract', $file, '-', '-l', 'ita+eng']);
            } finally {
                @unlink($file);
            }

            if (($p = $this->quantiRecapiti($testo)) > $punteggio) {
                $punteggio = $p;
                $migliore = $testo;
            }
        }

        imagedestroy($base);

        return $migliore;
    }

    /**
     * Quanto vale un testo: quante cose riconoscibili contiene.
     *
     * L'email pesa piu' del telefono perche' e' la piu' difficile da
     * sbagliare per caso -- una chiocciola fra due parole non capita.
     */
    private function quantiRecapiti(string $testo): int
    {
        return 3 * preg_match_all('/[A-Za-z0-9._%+\-]+@[A-Za-z0-9.\-]+\.[A-Za-z]{2,}/', $testo)
            + 2 * preg_match_all('/(?:\+39[\s.\-]?)?(?:0\d{1,3}|3\d{2})[\s.\-]?\d{3}[\s.\-]?\d{3,5}/', $testo)
            + 2 * preg_match('#(?:https?://)?www\.[A-Za-z0-9.\-]+\.[A-Za-z]{2,}#', $testo);
    }

    /**
     * Scrive su file una copia dell'immagine, eventualmente in bianco e nero.
     *
     * @param  \GdImage  $base
     */
    private function scrivi($base, ?int $soglia): ?string
    {
        $copia = imagecreatetruecolor(imagesx($base), imagesy($base));

        if (! $copia) {
            return null;
        }

        imagecopy($copia, $base, 0, 0, 0, 0, imagesx($base), imagesy($base));

        if ($soglia !== null) {
            for ($y = 0; $y < imagesy($copia); $y++) {
                for ($x = 0; $x < imagesx($copia); $x++) {
                    $luce = imagecolorat($copia, $x, $y) & 0xFF;
                    imagesetpixel($copia, $x, $y, $luce < $soglia ? 0 : 0xFFFFFF);
                }
            }
        }

        $file = tempnam(sys_get_temp_dir(), 'biglietto_').'.png';
        imagepng($copia, $file);
        imagedestroy($copia);

        return $file;
    }

    /**
     * Raddrizza, rimpicciolisce e scolora la foto prima dell'OCR.
     *
     * Il raddrizzamento non e' un vezzo: una foto scattata col telefono in
     * verticale arriva ruotata di 90 gradi, e su un testo coricato tesseract
     * non legge niente. L'orientamento vero sta nell'EXIF -- il biglietto di
     * prova aveva Orientation 6.
     *
     * Qui non si tocca il contrasto: il bianco e nero lo decide ocr(),
     * provando piu' soglie. Un filtro di contrasto applicato qui le
     * falserebbe tutte allo stesso modo.
     *
     * @return \GdImage|null
     */
    private function preparaImmagine(string $percorso)
    {
        if (! function_exists('imagecreatefromstring')) {
            return null;
        }

        $contenuto = @file_get_contents($percorso);
        $img = $contenuto ? @imagecreatefromstring($contenuto) : false;

        if (! $img) {
            return null;
        }

        $img = $this->raddrizza($img, $percorso);

        $l = imagesx($img);
        $a = imagesy($img);
        $lato = max($l, $a);

        if ($lato > self::LATO_MASSIMO) {
            $scala = self::LATO_MASSIMO / $lato;
            $ridotta = imagescale($img, (int) round($l * $scala), (int) round($a * $scala));

            if ($ridotta) {
                imagedestroy($img);
                $img = $ridotta;
            }
        }

        imagefilter($img, IMG_FILTER_GRAYSCALE);

        return $img;
    }

    /** @param \GdImage $img */
    private function raddrizza($img, string $percorso)
    {
        if (! function_exists('exif_read_data')) {
            return $img;
        }

        $exif = @exif_read_data($percorso);
        $gradi = match ((int) ($exif['Orientation'] ?? 0)) {
            3 => 180,
            6 => -90,
            8 => 90,
            default => 0,
        };

        if ($gradi === 0) {
            return $img;
        }

        $ruotata = imagerotate($img, $gradi, 0);

        if ($ruotata) {
            imagedestroy($img);

            return $ruotata;
        }

        return $img;
    }

    /**
     * I recapiti dentro un testo qualunque, cercati per forma.
     *
     * @return array<string, mixed>
     */
    private function daTesto(string $testo, string $fonte): array
    {
        // La partita IVA si cerca per prima perche' serve ai telefoni: undici
        // cifre che cominciano per zero hanno la stessa forma di un fisso, e
        // sul biglietto stanno a due righe di distanza.
        $partitaIva = $this->partitaIva($testo);

        return [
            'fonte' => $fonte,
            'emails' => $this->emails($testo),
            'telefoni' => $this->telefoni($testo, $partitaIva),
            'sito' => $this->sito($testo),
            'partita_iva' => $partitaIva,
            ...$this->luogo($testo),
            'righe' => $righe = $this->righe($testo),
            // La prima riga di un biglietto e' quasi sempre l'azienda: e' la
            // scritta piu' grande, in alto. Il referente invece NON si
            // indovina: sulla prova, prendere la seconda riga dava "Caffetteria
            // e laboratorio artigianale" al posto della persona. Meglio vuoto
            // che sbagliato, perche' un campo gia' pieno non lo si ricontrolla.
            'azienda' => $righe[0] ?? null,
            'referente' => $this->personaFraLeRighe($righe),
            'ruolo' => null,
            'testo' => $testo,
        ];
    }

    /** @return array<int, string> */
    private function emails(string $testo): array
    {
        preg_match_all('/[A-Za-z0-9._%+\-]+@[A-Za-z0-9.\-]+\.[A-Za-z]{2,}/', $testo, $m);

        $trovate = array_values(array_unique(array_map('mb_strtolower', $m[0])));

        // In ordine di affidabilita', non di apparizione. Sul primo biglietto
        // vero l'OCR ne tirava fuori due dallo stesso indirizzario:
        // "info@pasticceriamilady.it", giusta, e "segreteria@pasticcer.an",
        // troncata a meta'. La prima della lista finisce nel campo, quindi
        // l'ordine decide quale finisce in anagrafica.
        usort($trovate, fn (string $a, string $b) => $this->fiducia($b) <=> $this->fiducia($a));

        return $trovate;
    }

    /**
     * Quanto fidarsi di un indirizzo letto da una foto.
     *
     * Un dominio finito in .it o .com e' quasi sempre vero; uno che finisce
     * con due lettere qualunque e' spesso una parola tagliata dall'OCR. Fra
     * due domini plausibili vince il piu' lungo: troncare accorcia, non
     * allunga.
     */
    private function fiducia(string $email): int
    {
        $dominio = Str::after($email, '@');
        $tld = Str::afterLast($dominio, '.');

        $punti = in_array($tld, ['it', 'com', 'net', 'org', 'eu', 'info', 'biz'], true) ? 100 : 0;

        return $punti + mb_strlen($dominio);
    }

    /**
     * I numeri italiani, fissi e cellulari.
     *
     * Si accettano le spaziature che la gente stampa davvero -- "0422 541892",
     * "+39 348 7712345", "0422.541892" -- e si normalizzano. Il filtro sulla
     * lunghezza serve a non raccogliere la partita IVA, che di cifre ne ha
     * undici di fila ed e' proprio li' accanto sul biglietto.
     *
     * @return array<int, string>
     */
    private function telefoni(string $testo, ?string $partitaIva = null): array
    {
        preg_match_all('/(?:\+39[\s.\-]?)?(?:0\d{1,3}|3\d{2})[\s.\-]?\d{3}[\s.\-]?\d{3,5}/', $testo, $m);

        $numeri = [];

        foreach ($m[0] as $grezzo) {
            $cifre = preg_replace('/\D/', '', $grezzo) ?? '';
            $cifre = str_starts_with($cifre, '39') && \strlen($cifre) > 11
                ? substr($cifre, 2)
                : $cifre;

            // Un fisso italiano sta fra 9 e 11 cifre, un cellulare 10.
            // Sotto non e' un numero, sopra e' un'altra cosa attaccata.
            if (\strlen($cifre) < 9 || \strlen($cifre) > 11) {
                continue;
            }

            // La partita IVA non e' un numero di telefono, per quanto gli
            // somigli: undici cifre che cominciano per zero. Senza questo
            // scarto finiva in rubrica e qualcuno prima o poi la chiamava.
            if ($partitaIva !== null && $cifre === $partitaIva) {
                continue;
            }

            $numeri[$cifre] = str_starts_with($cifre, '3')
                ? '+39 '.$cifre
                : $cifre;
        }

        return array_values($numeri);
    }

    private function sito(string $testo): ?string
    {
        if (preg_match('#(?:https?://)?(?:www\.)[A-Za-z0-9.\-]+\.[A-Za-z]{2,}#', $testo, $m)) {
            return 'https://'.ltrim(preg_replace('#^https?://#', '', $m[0]) ?? '', '/');
        }

        return null;
    }

    /**
     * La partita IVA: undici cifre, ma solo se il biglietto dice che lo sono.
     *
     * Senza l'etichetta davanti si rischia di prendere un numero di telefono
     * scritto tutto attaccato, che di cifre ne ha quasi altrettante.
     */
    private function partitaIva(string $testo): ?string
    {
        if (preg_match('/(?:P\.?\s?IVA|PARTITA\s+IVA|VAT|C\.?F\.?)[^0-9]{0,12}(\d{11})/i', $testo, $m)) {
            return $m[1];
        }

        return null;
    }

    /** @return array{cap: ?string, citta: ?string, provincia: ?string} */
    private function luogo(string $testo): array
    {
        // "31100 Treviso (TV)": il CAP davanti e la sigla fra parentesi sono
        // le due ancore che rendono riconoscibile una riga di indirizzo.
        if (preg_match('/\b(\d{5})\s+([A-ZÀ-Ùa-zà-ù\'\s.\-]{2,40}?)\s*\(([A-Za-z]{2})\)/u', $testo, $m)) {
            return [
                'cap' => $m[1],
                'citta' => trim($m[2]),
                'provincia' => mb_strtoupper($m[3]),
            ];
        }

        if (preg_match('/\b(\d{5})\s+([A-ZÀ-Ùa-zà-ù\'\s.\-]{2,40})/u', $testo, $m)) {
            return ['cap' => $m[1], 'citta' => trim($m[2]), 'provincia' => null];
        }

        // Senza CAP resta la sigla fra parentesi: "Marghera (Ve)". Sul
        // biglietto della Pasticceria Milady il CAP non c'e' proprio, e
        // senza questo la citta' andava persa.
        if (preg_match('/([A-ZÀ-Ù][A-ZÀ-Ùa-zà-ù\'.\-]{2,24}(?:\s[A-ZÀ-Ù][A-ZÀ-Ùa-zà-ù\'.\-]{2,24})?)\s*\(([A-Za-z]{2})\)/u', $testo, $m)) {
            return ['cap' => null, 'citta' => trim($m[1]), 'provincia' => mb_strtoupper($m[2])];
        }

        return ['cap' => null, 'citta' => null, 'provincia' => null];
    }

    /**
     * Le righe da proporre per azienda, persona e ruolo.
     *
     * Si scartano quelle che sono gia' state riconosciute come recapito: una
     * riga fatta solo di cifre o con una chiocciola dentro non e' il nome di
     * nessuno, e proporla sarebbe rumore su uno schermo di telefono.
     *
     * @return array<int, string>
     */
    private function righe(string $testo): array
    {
        $righe = [];

        foreach (preg_split('/\R/', $testo) ?: [] as $riga) {
            $riga = trim(preg_replace('/\s+/u', ' ', $riga) ?? '');

            if (mb_strlen($riga) < 3 || mb_strlen($riga) > 60) {
                continue;
            }

            if (Str::contains($riga, '@') || preg_match('/www\.|https?:/i', $riga)) {
                continue;
            }

            // Piu' cifre che lettere: e' un recapito, non un nome.
            $cifre = preg_match_all('/\d/', $riga);
            $lettere = preg_match_all('/\p{L}/u', $riga);

            if ($cifre > 0 && $cifre >= $lettere) {
                continue;
            }

            if (preg_match('/^(tel|cell|fax|p\.?\s?iva|c\.?f\.?|mob)/i', $riga)) {
                continue;
            }

            $righe[] = $riga;
        }

        return array_values(array_unique($righe));
    }

    /**
     * La riga che e' sicuramente una persona, se c'e'.
     *
     * Si riconosce solo dal titolo davanti -- Dott., Ing., Geom. -- che e'
     * l'unico indizio che non sbaglia. Senza titolo si lascia vuoto: azienda
     * e persona, su un biglietto, sono due righe che si somigliano, e chi
     * guarda la foto le distingue in un colpo d'occhio.
     *
     * @param  array<int, string>  $righe
     */
    private function personaFraLeRighe(array $righe): ?string
    {
        foreach ($righe as $riga) {
            if (preg_match('/^(dott\.?ssa|dott\.?|dr\.?|ing\.?|sig\.?ra|sig\.?|avv\.?|geom\.?|arch\.?|rag\.?)\s+\p{Lu}/iu', $riga)) {
                return $riga;
            }
        }

        return null;
    }

    /** @param array<int, string> $comando */
    private function esegui(array $comando): string
    {
        $processo = new Process($comando, timeout: self::SECONDI_MASSIMI);

        try {
            $processo->run();
        } catch (ProcessTimedOutException $e) {
            Log::warning('Biglietto: comando troppo lento', ['comando' => $comando[0]]);

            return '';
        }

        // zbarimg esce con 4 quando semplicemente non trova nessun codice:
        // non e' un errore, e' un biglietto senza QR.
        if (! $processo->isSuccessful() && $processo->getExitCode() !== 4) {
            Log::warning('Biglietto: comando fallito', [
                'comando' => $comando[0],
                'uscita' => $processo->getExitCode(),
                'errore' => mb_substr($processo->getErrorOutput(), 0, 300),
            ]);
        }

        return trim($processo->getOutput());
    }
}
