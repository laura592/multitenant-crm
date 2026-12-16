<?php

namespace App\Support\Calendario;

use App\Models\Customer;
use App\Models\Deadline;
use App\Models\InformationRequest;
use App\Models\InformationRequestAppointment;
use App\Models\InterventoProgrammato;
use App\Models\MaintenanceSchedule;
use App\Models\Tenant;
use App\Support\DisplayName;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;

/**
 * Il calendario del CRM in formato iCalendar, da sottoscrivere in Outlook.
 *
 * E' di sola lettura, e la cosa va detta invece che scoperta: quello che si
 * sposta in Outlook il CRM non lo sa. Serviva poter vedere l'agenda senza
 * entrare nel pannello (Laura, 24/11/2026); il bidirezionale e' un'altra
 * cosa e vuole la registrazione app su Entra ID.
 *
 * FINESTRA: due mesi indietro e un anno avanti. Indietro perche' Outlook
 * mostra anche i giorni passati del mese aperto e un calendario che li
 * lascia vuoti sembra rotto; avanti un anno perche' le scadenze dei mezzi
 * stanno a quella distanza (la revisione del Vito e' al 2030, e nessuno ha
 * bisogno di vederla adesso).
 *
 * Le voci senza ora — piani, scadenze, lavori senza orario — sono eventi di
 * GIORNATA INTERA, non appuntamenti a mezzanotte. E' la stessa ragione per
 * cui nell'Agenda finiscono in fondo al giorno con 'zz': mezzanotte non e'
 * un orario vero, e mostrarlo come tale mette una revisione in cima alla
 * giornata davanti agli appuntamenti veri.
 */
class FeedIcs
{
    private const GIORNI_INDIETRO = 60;

    private const GIORNI_AVANTI = 365;

    public static function genera(Tenant $tenant): string
    {
        $da = Carbon::today()->subDays(self::GIORNI_INDIETRO);
        $a = Carbon::today()->addDays(self::GIORNI_AVANTI);

        $righe = [
            'BEGIN:VCALENDAR',
            'VERSION:2.0',
            'PRODID:-//Alex//CRM//IT',
            'CALSCALE:GREGORIAN',
            'METHOD:PUBLISH',
            'X-WR-CALNAME:'.self::esc($tenant->name.' — CRM'),
            'X-WR-TIMEZONE:Europe/Rome',
            // Ogni quanto il client puo' ricontrollare. Outlook ci fa
            // quello che vuole, ma chiederlo costa una riga.
            'X-PUBLISHED-TTL:PT1H',
            'REFRESH-INTERVAL;VALUE=DURATION:PT1H',
        ];

        foreach (VociCalendario::appuntamenti($da, $a) as $app) {
            $righe = array_merge($righe, self::daAppuntamento($app));
        }

        foreach (VociCalendario::interventi($da, $a) as $int) {
            $righe = array_merge($righe, self::daIntervento($int));
        }

        foreach (VociCalendario::piani($da, $a) as $piano) {
            $righe = array_merge($righe, self::daPiano($piano));
        }

        foreach (VociCalendario::scadenze($da, $a) as $scadenza) {
            $righe = array_merge($righe, self::daScadenza($scadenza));
        }

        $righe[] = 'END:VCALENDAR';

        return implode("\r\n", array_map(self::piega(...), $righe))."\r\n";
    }

    /** @return array<int, string> */
    private static function daAppuntamento(InformationRequestAppointment $a): array
    {
        /** @var InformationRequest|null $richiesta */
        $richiesta = $a->informationRequest;
        /** @var Customer|null $cliente */
        $cliente = $richiesta?->customer;

        $chi = DisplayName::titleCase($cliente?->company_name)
            ?: trim(($cliente->first_name ?? '').' '.($cliente->last_name ?? ''))
            ?: ($richiesta->number ?? 'Richiesta');

        // Mezzanotte vuol dire "ora non ancora fissata" (vedi Agenda):
        // diventa un evento di giornata, non un appuntamento alle 00:00.
        $senzaOra = $a->scheduled_at->format('H:i') === '00:00';

        return self::evento(
            uid: 'app-'.$a->getKey(),
            titolo: 'Appuntamento — '.$chi,
            inizio: $a->scheduled_at,
            tuttoIlGiorno: $senzaOra,
            durataMinuti: 60,
            descrizione: trim(($richiesta?->number ? $richiesta->number."\n" : '').(string) $a->notes),
            luogo: (string) ($cliente?->city),
        );
    }

    /** @return array<int, string> */
    private static function daIntervento(InterventoProgrammato $i): array
    {
        /** @var Customer|null $cliente */
        $cliente = $i->customer;

        $ora = $i->ora ? substr((string) $i->ora, 0, 5) : null;
        $inizio = $ora
            ? Carbon::parse($i->data->toDateString().' '.$ora)
            : $i->data->copy();

        return self::evento(
            uid: 'int-'.$i->getKey(),
            titolo: (InterventoProgrammato::tipi()[$i->tipo] ?? $i->tipo).' — '.$i->etichetta(),
            inizio: $inizio,
            tuttoIlGiorno: $ora === null,
            durataMinuti: 60,
            descrizione: (string) $i->note,
            luogo: (string) ($cliente?->city),
        );
    }

    /** @return array<int, string> */
    private static function daPiano(MaintenanceSchedule $s): array
    {
        /** @var Customer|null $cliente */
        $cliente = $s->customer;

        $chi = DisplayName::titleCase($cliente?->company_name)
            ?: trim(($cliente->first_name ?? '').' '.($cliente->last_name ?? ''))
            ?: 'Piano';

        $che = $s->type === MaintenanceSchedule::TYPE_LAVAGGIO ? 'Lavaggio' : 'Manutenzione';

        return self::evento(
            uid: 'piano-'.$s->getKey(),
            titolo: $che.' — '.$chi,
            inizio: $s->next_due_date->copy(),
            tuttoIlGiorno: true,
            durataMinuti: 0,
            descrizione: (string) $s->notes,
            luogo: (string) ($cliente?->city),
        );
    }

    /** @return array<int, string> */
    private static function daScadenza(Deadline $d): array
    {
        return self::evento(
            uid: 'scad-'.$d->getKey(),
            titolo: 'Scadenza '.mb_strtolower(Deadline::typeLabels()[$d->type] ?? 'altro').' — '.$d->relatedLabel(),
            inizio: $d->due_date->copy(),
            tuttoIlGiorno: true,
            durataMinuti: 0,
            descrizione: $d->policy_number ? 'Polizza '.$d->policy_number : '',
            luogo: '',
        );
    }

    /** @return array<int, string> */
    private static function evento(
        string $uid,
        string $titolo,
        CarbonInterface $inizio,
        bool $tuttoIlGiorno,
        int $durataMinuti,
        string $descrizione,
        string $luogo,
    ): array {
        $righe = [
            'BEGIN:VEVENT',
            // Stabile nel tempo: se cambiasse a ogni generazione Outlook
            // cancellerebbe e ricreerebbe ogni voce a ogni aggiornamento,
            // perdendo promemoria e colori messi a mano.
            'UID:'.$uid.'@crm.alexcaffe.com',
            'DTSTAMP:'.Carbon::now('UTC')->format('Ymd\THis\Z'),
        ];

        if ($tuttoIlGiorno) {
            $righe[] = 'DTSTART;VALUE=DATE:'.$inizio->format('Ymd');
            // DTEND di un evento di giornata e' il giorno DOPO: e' esclusivo.
            // Senza, alcuni client lo disegnano lungo due giorni.
            $righe[] = 'DTEND;VALUE=DATE:'.$inizio->copy()->addDay()->format('Ymd');
        } else {
            $righe[] = 'DTSTART;TZID=Europe/Rome:'.$inizio->format('Ymd\THis');
            $righe[] = 'DTEND;TZID=Europe/Rome:'.$inizio->copy()->addMinutes($durataMinuti)->format('Ymd\THis');
        }

        $righe[] = 'SUMMARY:'.self::esc($titolo);

        if ($descrizione !== '') {
            $righe[] = 'DESCRIPTION:'.self::esc($descrizione);
        }

        if ($luogo !== '') {
            $righe[] = 'LOCATION:'.self::esc($luogo);
        }

        $righe[] = 'END:VEVENT';

        return $righe;
    }

    /**
     * L'escape che vuole l'RFC 5545: la virgola e il punto e virgola
     * separano i valori, quindi dentro un testo vanno protetti, e un a capo
     * vero spezzerebbe il file.
     */
    private static function esc(string $testo): string
    {
        return str_replace(
            ['\\', "\r\n", "\n", "\r", ';', ','],
            ['\\\\', '\\n', '\\n', '\\n', '\\;', '\\,'],
            trim($testo),
        );
    }

    /**
     * Le righe oltre i 75 ottetti vanno spezzate, e la riga seguente deve
     * cominciare con uno spazio. Si conta in BYTE e non in caratteri: con
     * gli accenti (UTF-8, due byte) un taglio a 75 caratteri sforerebbe, e
     * spezzare in mezzo a un carattere multibyte lo rompe.
     */
    private static function piega(string $riga): string
    {
        if (strlen($riga) <= 75) {
            return $riga;
        }

        $pezzi = [];
        $corrente = '';

        foreach (mb_str_split($riga) as $carattere) {
            // 74 e non 75: la riga di continuazione porta uno spazio davanti.
            if (strlen($corrente) + strlen($carattere) > 74) {
                $pezzi[] = $corrente;
                $corrente = '';
            }
            $corrente .= $carattere;
        }

        $pezzi[] = $corrente;

        return implode("\r\n ", $pezzi);
    }
}
