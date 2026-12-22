<?php

namespace App\Support;

/**
 * Riconoscere un indirizzo di posta certificata guardando il dominio.
 *
 * Serve perche' la PEC in anagrafica finiva per caso in cima alla lista
 * degli indirizzi, e da li' nel campo "destinatario" di ogni invio. Il
 * 22/12/2026 due solleciti di pagamento da 4.108,18 e 3.500,37 euro sono
 * partiti verso tofelisrl@pec.it e ilfilaresrl@pec.it, caselle che nessuno
 * dei due clienti apre per leggere la posta commerciale.
 *
 * La regola NON e' "il dominio contiene pec": fra i clienti c'e'
 * hotelprincipecaorle.it, dove quel "pec" sta in mezzo a "principe". Si
 * guardano invece i domini certificati noti, le etichette che cominciano o
 * finiscono per "pec" e i domini di Legalmail, che insieme coprono tutti i
 * 73 casi presenti (pec.it, legalmail.it, mypec.eu, hotel-pec.it,
 * pec.hausbrandt.it, pechotelserenacaorle.it, ascopec.it...).
 */
class IndirizziPec
{
    /**
     * Domini di gestori di posta certificata che non si riconoscono dal
     * nome: non contengono ne' "pec" ne' "legalmail".
     *
     * @var array<int, string>
     */
    private const GESTORI = [
        'postecert.it',
        'postacerta.net',
        'sicurezzapostale.it',
        'certifiedemail.it',
        'cert.legalmail.it',
        'telecompost.it',
        'pa.postacertificata.gov.it',
    ];

    /** E' un indirizzo di posta certificata? */
    public static function e(?string $email): bool
    {
        $dominio = self::dominio($email);

        if ($dominio === null) {
            return false;
        }

        if (in_array($dominio, self::GESTORI, true)) {
            return true;
        }

        // Legalmail: sia legalmail.it sia i domini dei consorzi che ci si
        // appoggiano (cia.legalmail.it, confcommerciolegalmail.it).
        if (str_contains($dominio, 'legalmail')) {
            return true;
        }

        // "pec" come parola sua dentro il dominio: pec.it, pec.hausbrandt.it,
        // hotel-pec.it, pec_cert.it, pro-pec.it, oppure in fondo a
        // un'etichetta: ascopec.it, mypec.eu, lamiapec.it. Le etichette si
        // spezzano anche su trattino e underscore.
        //
        // NON basta che l'etichetta cominci per "pec": in Italia si
        // chiamano cosi' anche i Pecorari e i Pecoraro, e un cognome non e'
        // una casella certificata. Il prezzo e' qualche PEC non riconosciuta
        // dal nome (pecimprese.it, peclapet.it); quelle le prende
        // Customer::primaryEmail() confrontandole con il campo `pec`, che e'
        // un'informazione certa invece che un indizio.
        foreach (preg_split('/[.\-_]/', $dominio) ?: [] as $pezzo) {
            if ($pezzo === 'pec' || str_ends_with($pezzo, 'pec')) {
                return true;
            }
        }

        return false;
    }

    /** Il contrario, per i filter() che leggono meglio al positivo. */
    public static function non(?string $email): bool
    {
        return ! self::e($email);
    }

    /** Il dominio in minuscolo, o null se non e' un indirizzo. */
    private static function dominio(?string $email): ?string
    {
        $email = strtolower(trim((string) $email));
        $chiocciola = strrpos($email, '@');

        if ($chiocciola === false) {
            return null;
        }

        $dominio = trim(substr($email, $chiocciola + 1));

        return $dominio === '' ? null : $dominio;
    }
}
